<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Inspection\C2paReader;
use Hypertyr\Inspection\CborDecoder;
use Hypertyr\Support\LocalFiles;

final class C2paStore {

	private const MAX_DEPTH     = 16;
	private const MANIFEST_TAGS = array( 'c2ma', 'c2um' );

	/**
	 * @var array<string, true>
	 */
	private static array $held_locks = array();

	public static function same_file( string $first, string $second ): bool {
		if ( '' === $first || '' === $second ) {
			return false;
		}
		$a = realpath( $first );
		$b = realpath( $second );
		return $first === $second || ( false !== $a && false !== $b && $a === $b );
	}

	public static function temp_path_for( string $path ): string {
		return dirname( $path ) . '/.hypertyr-c2pa-' . bin2hex( random_bytes( 8 ) ) . '-' . basename( $path ) . '.tmp';
	}

	public static function recovery_dir( string $target = '', ?string $base_dir = null ): ?string {
		$raw_base  = $base_dir ?? self::configured_temp_dir();
		$real_base = '' !== trim( $raw_base ) ? realpath( $raw_base ) : false;
		if ( false === $real_base || ! is_dir( $real_base ) ) {
			return null;
		}
		if ( ! self::is_outside_served_roots( $raw_base, $target ) || ! self::is_outside_served_roots( $real_base, $target ) ) {
			return null;
		}
		$suffix = function_exists( 'posix_geteuid' ) ? '-' . (string) posix_geteuid() : '';
		$dir    = rtrim( $real_base, '/\\' ) . '/hypertyr-c2pa-recovery' . $suffix;
		return self::is_outside_served_roots( $dir, $target ) ? $dir : null;
	}

	public static function recovery_path_for( string $target, string $before_hash, ?string $base_dir = null ): ?string {
		$dir = '' !== $target && self::is_sha256_hex( $before_hash ) ? self::recovery_dir( $target, $base_dir ) : null;
		if ( null === $dir ) {
			return null;
		}
		$canonical = realpath( $target );
		$key       = false !== $canonical ? $canonical : $target;
		return $dir . '/' . substr( hash( 'sha256', $key ), 0, 16 ) . '-' . substr( $before_hash, 0, 16 ) . '.recovery';
	}

	public static function prepare_recovery_copy( string $target, string $bytes, ?string $base_dir = null ): ?string {
		$before_hash = hash( 'sha256', $bytes );
		$dest        = self::recovery_path_for( $target, $before_hash, $base_dir );
		if ( null === $dest || ! self::ensure_private_dir( dirname( $dest ), $target ) || is_link( $dest ) || is_dir( $dest ) ) {
			return null;
		}
		$temp = self::temp_path_for( $dest );
		try {
			$written = self::write_verified_temp( $temp, $bytes ) && self::verify_owner_only( $temp, 0600 );
			if ( ! $written || ! rename( $temp, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				return null;
			}
			if ( ! self::verify_recovery_copy( $dest, $before_hash, $target ) ) {
				self::delete_temp( $dest );
				return null;
			}
			return $dest;
		} finally {
			self::delete_temp( $temp );
		}
	}

	/**
	 * @param array{before_hash: string, target_mode: ?int} $spec
	 */
	public static function restore_from_recovery( string $recovery, string $target, array $spec ): bool {
		$before_hash = $spec['before_hash'];
		$bytes       = self::read_verified_recovery( $recovery, $before_hash, $target );
		if ( null === $bytes ) {
			return false;
		}
		$temp = self::temp_path_for( $recovery );
		try {
			$staged = self::write_verified_temp( $temp, $bytes ) && self::verify_owner_only( $temp, 0600 );
			if ( ! $staged || ! LocalFiles::replace( $temp, $target ) ) {
				return false;
			}
			clearstatcache( true, $target );
			if ( ! is_file( $target ) || hash_file( 'sha256', $target ) !== $before_hash ) {
				return false;
			}
			$mode = $spec['target_mode'];
			if ( null !== $mode && $mode > 0 ) {
				chmod( $target, $mode ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			}
			return true;
		} finally {
			self::delete_temp( $temp );
		}
	}

	public static function delete_temp( string $path ): void {
		if ( '' !== $path && is_file( $path ) ) {
			function_exists( 'wp_delete_file' ) ? wp_delete_file( $path ) : unlink( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return array{acquired: bool, value: T|null}
	 */
	public static function with_lock( string $scope, string $path, callable $callback ): array {
		$lock_path = self::lock_path( $scope, $path );
		$file      = ! isset( self::$held_locks[ $lock_path ] ) ? self::open_lock( $lock_path ) : null;
		if ( null === $file ) {
			return array(
				'acquired' => false,
				'value'    => null,
			);
		}
		self::$held_locks[ $lock_path ] = true;
		try {
			return array(
				'acquired' => true,
				'value'    => $callback(),
			);
		} finally {
			unset( self::$held_locks[ $lock_path ] );
			$file->flock( LOCK_UN );
		}
	}

	public static function write_verified_temp( string $temp_path, string $bytes ): bool {
		if ( ! LocalFiles::write( $temp_path, $bytes ) ) {
			self::delete_temp( $temp_path );
			return false;
		}
		clearstatcache( true, $temp_path );
		$ok = is_file( $temp_path ) && filesize( $temp_path ) === strlen( $bytes ) && hash_file( 'sha256', $temp_path ) === hash( 'sha256', $bytes );
		if ( ! $ok ) {
			self::delete_temp( $temp_path );
		}
		return $ok;
	}

	/**
	 * @return array{status: string, extracted: ?array<string, mixed>}
	 */
	public static function inspect_original( string $path, int $max_bytes = C2paManifestExtractor::MAX_STORE_BYTES ): array {
		$info = C2paContainer::inspect_file( $path, $max_bytes );
		if ( C2paContainer::STATUS_VALID !== $info['status'] ) {
			return self::original_result( $info['status'] );
		}
		$extracted = null !== self::parse_store_strict( $info['raw_store'], true )
			? C2paManifestExtractor::extract_from_bytes( $info['raw_store'] )
			: null;
		if ( ! is_array( $extracted ) || ! empty( $extracted['oversized'] ) || '' === $extracted['sanitized_store'] || array() === $extracted['orig_manifests'] ) {
			return self::original_result( C2paContainer::STATUS_MALFORMED );
		}
		return self::original_result( C2paContainer::STATUS_VALID, $extracted );
	}

	public static function is_hypertyr_store( string $raw_store ): bool {
		$parsed = self::parse_store_strict( $raw_store, true );
		if ( null === $parsed || array() === $parsed['children'] ) {
			return false;
		}
		$active      = $parsed['children'][ count( $parsed['children'] ) - 1 ];
		$active_only = C2paManifestExtractor::combine_store( $parsed['jumd'], array(), $active );
		$c2pa        = C2paReader::inspect_blocks( '', $active_only )['c2pa'];
		$gen         = is_string( $c2pa['active_generator'] ?? null ) ? $c2pa['active_generator'] : '';
		$sign        = is_string( $c2pa['signer'] ?? null ) ? $c2pa['signer'] : '';
		return self::is_hypertyr_identity( $gen ) || self::is_hypertyr_identity( $sign ) || self::has_hypertyr_label( $active, 0 );
	}

	private static function is_hypertyr_identity( string $value ): bool {
		return 1 === preg_match( '/\A(?:hul-)?hypertyr(?:\z|[\s\/_-])/', strtolower( trim( $value ) ) );
	}

	private static function configured_temp_dir(): string {
		return function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
	}

	private static function read_verified_recovery( string $recovery, string $before_hash, string $target ): ?string {
		if ( ! self::verify_recovery_copy( $recovery, $before_hash, $target ) || ! self::ensure_private_dir( dirname( $recovery ), $target ) ) {
			return null;
		}
		$bytes = LocalFiles::read( $recovery );
		return is_string( $bytes ) && hash( 'sha256', $bytes ) === $before_hash ? $bytes : null;
	}

	private static function ensure_private_dir( string $dir, string $target ): bool {
		if ( '' === $dir || is_link( $dir ) ) {
			return false;
		}
		if ( ! is_dir( $dir ) ) {
			if ( file_exists( $dir ) || ! is_writable( dirname( $dir ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
				return false;
			}
			if ( ! mkdir( $dir, 0700, false ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
				return false;
			}
		}
		clearstatcache( true, $dir );
		$real = realpath( $dir );
		if ( false === $real || is_link( $dir ) || ! is_dir( $dir ) || ! self::is_outside_served_roots( $real, $target ) ) {
			return false;
		}
		return self::verify_owner_only( $dir, 0700 ) && is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	private static function verify_owner_only( string $path, int $mode ): bool {
		if ( ! file_exists( $path ) || is_link( $path ) ) {
			return false;
		}
		if ( function_exists( 'posix_geteuid' ) ) {
			$owner = fileowner( $path );
			if ( false === $owner || posix_geteuid() !== $owner ) {
				return false;
			}
		}
		if ( ! chmod( $path, $mode ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			return false;
		}
		clearstatcache( true, $path );
		$perms = fileperms( $path );
		return false !== $perms && ( $perms & 0777 ) === $mode;
	}

	private static function verify_recovery_copy( string $path, string $before_hash, string $target ): bool {
		if ( '' === $path || ! self::is_sha256_hex( $before_hash ) ) {
			return false;
		}
		clearstatcache( true, $path );
		if ( ! is_file( $path ) || is_link( $path ) ) {
			return false;
		}
		$real = realpath( $path );
		if ( false === $real || ! self::is_outside_served_roots( $real, $target ) ) {
			return false;
		}
		return self::verify_owner_only( $path, 0600 ) && hash_file( 'sha256', $path ) === $before_hash;
	}

	private static function is_outside_served_roots( string $path, string $target ): bool {
		$norm = self::normalize_path( $path );
		if ( '' === $norm || '/' === $norm ) {
			return false;
		}
		foreach ( self::served_roots( $target ) as $root ) {
			if ( self::is_inside_root( $norm, $root ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @return list<string>
	 */
	private static function served_roots( string $target ): array {
		$candidates = array();
		foreach ( array( 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR' ) as $const ) {
			if ( defined( $const ) && is_string( constant( $const ) ) && '' !== trim( constant( $const ) ) ) {
				$candidates[] = constant( $const );
			}
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir( null, false );
			if ( is_array( $uploads ) && is_string( $uploads['basedir'] ?? null ) && '' !== trim( $uploads['basedir'] ) ) {
				$candidates[] = $uploads['basedir'];
			}
		}
		$doc_root = $_SERVER['DOCUMENT_ROOT'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( is_string( $doc_root ) && '' !== trim( $doc_root ) ) {
			$candidates[] = $doc_root;
		}
		if ( '' !== $target ) {
			$candidates[] = dirname( $target );
		}
		return self::expand_roots( $candidates );
	}

	/**
	 * @param list<string> $candidates
	 * @return list<string>
	 */
	private static function expand_roots( array $candidates ): array {
		$roots = array();
		foreach ( $candidates as $candidate ) {
			$norm = self::normalize_path( $candidate );
			if ( '' !== $norm ) {
				$roots[] = $norm;
			}
			$real = realpath( $candidate );
			if ( false !== $real ) {
				$roots[] = self::normalize_path( $real );
			}
		}
		return array_values( array_unique( $roots ) );
	}

	private static function normalize_path( string $path ): string {
		$clean = str_replace( '\\', '/', trim( $path ) );
		if ( '' === $clean ) {
			return '';
		}
		$trimmed = rtrim( $clean, '/' );
		return '' === $trimmed ? '/' : $trimmed;
	}

	private static function is_inside_root( string $path, string $root ): bool {
		if ( '' === $path || '' === $root ) {
			return false;
		}
		return '/' === $root || $path === $root || str_starts_with( $path, $root . '/' );
	}

	private static function is_sha256_hex( string $hash ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{64}\z/', $hash );
	}

	/**
	 * @param array{prepared: array{asset_sha256: string, mime_type: string, insert_offset: int, extra_exclusions: array<int, array{start: int, length: int}>}, extracted: ?array<string, mixed>, expected_sha256: string, expected_size: int, expected_hyp_box: ?string} $context
	 */
	public static function verify_staged_output( string $stage_path, array $context ): bool {
		if ( ! self::matches_staged_file( $stage_path, $context['expected_size'], $context['expected_sha256'] ) ) {
			return false;
		}
		$prepared = $context['prepared'];
		$info     = C2paContainer::inspect_file( $stage_path );
		$bytes    = LocalFiles::read( $stage_path );
		if ( C2paContainer::STATUS_VALID !== $info['status'] || $info['mime'] !== $prepared['mime_type'] || '' === $info['raw_store'] ) {
			return false;
		}
		if ( ! is_string( $bytes ) || strlen( $bytes ) !== $context['expected_size'] ) {
			return false;
		}
		$stripped = C2paContainer::strip_bytes( $bytes, $prepared['mime_type'] );
		if ( null === $stripped || C2paContainer::asset_hash_of( $stripped, $prepared['mime_type'] ) !== $prepared['asset_sha256'] ) {
			return false;
		}
		return null !== $context['extracted']
			? self::verify_chained_store( $info['raw_store'], $context['extracted'], $context['expected_hyp_box'] )
			: self::verify_standalone_store( $info['raw_store'] );
	}

	private static function matches_staged_file( string $stage_path, int $expected_size, string $expected_sha256 ): bool {
		clearstatcache( true, $stage_path );
		return is_file( $stage_path )
			&& is_readable( $stage_path )
			&& filesize( $stage_path ) === $expected_size
			&& hash_file( 'sha256', $stage_path ) === $expected_sha256;
	}

	/**
	 * @return array{jumd: string, children: list<string>}|null
	 */
	public static function parse_store_strict( string $box, bool $require_manifests = false ): ?array {
		$parsed = self::parse_jumb_strict( $box );
		$jumd   = null !== $parsed && '' !== $parsed['jumd'] ? C2paManifestExtractor::box_payload( $parsed['jumd'] ) : '';
		if ( null === $parsed || array() === $parsed['children'] || strlen( $jumd ) < 16 || 'c2pa' !== substr( $jumd, 0, 4 ) ) {
			return null;
		}
		return ! $require_manifests || self::all_strict_manifests( $parsed['children'] ) ? $parsed : null;
	}

	public static function is_strict_manifest( string $box ): bool {
		$parsed = self::parse_jumb_strict( $box );
		if ( null === $parsed || array() === $parsed['children'] || '' === C2paManifestExtractor::superbox_label( $box ) ) {
			return false;
		}
		if ( ! in_array( self::superbox_tag( $box ), self::MANIFEST_TAGS, true ) ) {
			return false;
		}
		foreach ( $parsed['children'] as $sub ) {
			if ( strlen( $sub ) >= 8 && 'jumb' === substr( $sub, 4, 4 ) && null === self::parse_jumb_strict( $sub ) ) {
				return false;
			}
		}
		return true;
	}

	public static function has_signed_manifest( string $box ): bool {
		$parsed = self::is_strict_manifest( $box ) ? self::parse_jumb_strict( $box ) : null;
		if ( null === $parsed ) {
			return false;
		}
		$has_claim = false;
		$has_sig   = false;
		foreach ( $parsed['children'] as $child ) {
			$tag = self::superbox_tag( $child );
			if ( 'c2cl' === $tag || str_starts_with( C2paManifestExtractor::superbox_label( $child ), 'c2pa.claim' ) ) {
				$has_claim = $has_claim || self::has_decoded_claim( $child );
			} elseif ( 'c2cs' === $tag ) {
				$has_sig = $has_sig || self::has_valid_cose_signature( $child );
			}
		}
		return $has_claim && $has_sig;
	}

	/**
	 * @param array<string, mixed> $extracted
	 */
	private static function verify_chained_store( string $raw_store, array $extracted, ?string $expected_hyp_box ): bool {
		$orig_jumd      = is_string( $extracted['orig_jumd'] ?? null ) ? $extracted['orig_jumd'] : '';
		$orig_manifests = is_array( $extracted['orig_manifests'] ?? null ) ? $extracted['orig_manifests'] : array();
		if ( null === $expected_hyp_box || '' === $expected_hyp_box || '' === $orig_jumd || array() === $orig_manifests ) {
			return false;
		}
		$parsed = self::parse_store_strict( $raw_store, true );
		$count  = count( $orig_manifests );
		if ( null === $parsed || $parsed['jumd'] !== $orig_jumd || count( $parsed['children'] ) !== $count + 1 ) {
			return false;
		}
		if ( ! self::manifests_match( $orig_manifests, $parsed['children'] ) || $parsed['children'][ $count ] !== $expected_hyp_box ) {
			return false;
		}
		return self::has_signed_manifest( $expected_hyp_box )
			&& self::verify_active_hypertyr_reader( $raw_store, $count + 1 );
	}

	/**
	 * @param array<int|string, mixed> $expected
	 * @param list<string>             $actual
	 */
	private static function manifests_match( array $expected, array $actual ): bool {
		foreach ( $expected as $idx => $orig_box ) {
			if ( ! is_string( $orig_box ) || ( $actual[ $idx ] ?? null ) !== $orig_box ) {
				return false;
			}
		}
		return true;
	}

	private static function verify_standalone_store( string $raw_store ): bool {
		$parsed = self::parse_store_strict( $raw_store, true );
		if ( null === $parsed || array() === $parsed['children'] ) {
			return false;
		}
		$active = $parsed['children'][ count( $parsed['children'] ) - 1 ];
		return self::has_signed_manifest( $active ) && self::verify_active_hypertyr_reader( $raw_store, count( $parsed['children'] ) );
	}

	private static function verify_active_hypertyr_reader( string $raw_store, int $min_chain ): bool {
		$c2pa = C2paReader::inspect_blocks( '', $raw_store )['c2pa'];
		return 'invalid' !== ( $c2pa['validation_state'] ?? '' ) && ( $c2pa['chain_length'] ?? 0 ) >= $min_chain && self::is_hypertyr_store( $raw_store );
	}

	private static function has_decoded_claim( string $box ): bool {
		foreach ( self::cbor_payloads( $box ) as $payload ) {
			$decoded = CborDecoder::decode( $payload );
			if ( is_array( $decoded ) && array() !== $decoded ) {
				return true;
			}
		}
		return false;
	}

	private static function has_valid_cose_signature( string $box ): bool {
		foreach ( self::cbor_payloads( $box ) as $payload ) {
			if ( self::is_cose_sign1( CborDecoder::decode( $payload ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_cose_sign1( mixed $cose ): bool {
		if ( ! is_array( $cose ) || ! array_is_list( $cose ) || 4 !== count( $cose ) ) {
			return false;
		}
		$protected_ok = is_string( $cose[0] ) && '' !== $cose[0] && is_array( CborDecoder::decode( $cose[0] ) );
		$payload_ok   = null === $cose[2] || is_string( $cose[2] );
		return $protected_ok && is_array( $cose[1] ) && $payload_ok && is_string( $cose[3] ) && '' !== $cose[3];
	}

	/**
	 * @return list<string>
	 */
	private static function cbor_payloads( string $box ): array {
		$parsed = self::parse_jumb_strict( $box );
		$out    = array();
		foreach ( null !== $parsed ? $parsed['children'] : array() as $child ) {
			if ( strlen( $child ) >= 8 && 'cbor' === substr( $child, 4, 4 ) ) {
				$out[] = C2paManifestExtractor::box_payload( $child );
			}
		}
		return $out;
	}

	private static function superbox_tag( string $box ): string {
		$parsed = self::parse_jumb_strict( $box );
		$jumd   = null !== $parsed && '' !== $parsed['jumd'] ? C2paManifestExtractor::box_payload( $parsed['jumd'] ) : '';
		return strlen( $jumd ) >= 16 ? substr( $jumd, 0, 4 ) : '';
	}

	/**
	 * @return array{jumd: string, children: list<string>}|null
	 */
	private static function parse_jumb_strict( string $box ): ?array {
		$len  = strlen( $box );
		$head = $len >= 16 && 'jumb' === substr( $box, 4, 4 ) ? self::box_header( $box, 0, $len ) : null;
		if ( null === $head || $head[0] !== $len ) {
			return null;
		}
		$pos      = $head[1];
		$jumd     = '';
		$children = array();
		while ( $pos < $len ) {
			$child = self::box_header( $box, $pos, $len );
			if ( null === $child ) {
				return null;
			}
			$chunk = substr( $box, $pos, $child[0] );
			if ( 'jumd' === $child[2] && '' === $jumd && array() === $children ) {
				$jumd = $chunk;
			} else {
				$children[] = $chunk;
			}
			$pos += $child[0];
		}
		return array(
			'jumd'     => $jumd,
			'children' => $children,
		);
	}

	/**
	 * @return array{0: int, 1: int, 2: string}|null
	 */
	private static function box_header( string $data, int $pos, int $end ): ?array {
		if ( $pos + 8 > $end ) {
			return null;
		}
		$size = C2paContainer::unpack_int( 'N', substr( $data, $pos, 4 ) );
		$type = substr( $data, $pos + 4, 4 );
		$hdr  = 8;
		if ( 1 === $size ) {
			$size = $pos + 16 <= $end ? C2paContainer::unpack_int( 'J', substr( $data, $pos + 8, 8 ) ) : null;
			$hdr  = 16;
		} elseif ( 0 === $size ) {
			$size = $end - $pos;
		}
		return null !== $size && $size >= $hdr && $pos + $size <= $end ? array( $size, $hdr, $type ) : null;
	}

	/**
	 * @param list<string> $children
	 */
	private static function all_strict_manifests( array $children ): bool {
		foreach ( $children as $child ) {
			if ( ! self::is_strict_manifest( $child ) ) {
				return false;
			}
		}
		return true;
	}

	private static function has_hypertyr_label( string $box, int $depth ): bool {
		$parsed = $depth <= self::MAX_DEPTH ? self::parse_jumb_strict( $box ) : null;
		if ( null === $parsed ) {
			return false;
		}
		$label = strtolower( C2paManifestExtractor::superbox_label( $box ) );
		if ( str_starts_with( $label, 'de.hypertyr.' ) || str_starts_with( $label, 'org.hypertyr.' ) ) {
			return true;
		}
		foreach ( $parsed['children'] as $child ) {
			if ( strlen( $child ) >= 8 && 'jumb' === substr( $child, 4, 4 ) && self::has_hypertyr_label( $child, $depth + 1 ) ) {
				return true;
			}
		}
		return false;
	}

	private static function open_lock( string $lock_path ): ?\SplFileObject {
		try {
			$file = new \SplFileObject( $lock_path, 'c' );
		} catch ( \RuntimeException ) {
			return null;
		}
		return $file->flock( LOCK_EX | LOCK_NB ) ? $file : null;
	}

	private static function lock_path( string $scope, string $path ): string {
		$canonical = realpath( $path );
		$key       = false !== $canonical ? $canonical : $path;
		$dir       = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
		return rtrim( $dir, '/\\' ) . '/hypertyr-c2pa-' . substr( hash( 'sha256', $scope . '|' . $key ), 0, 24 ) . '.lock';
	}

	/**
	 * @param array<string, mixed>|null $extracted
	 * @return array{status: string, extracted: ?array<string, mixed>}
	 */
	private static function original_result( string $status, ?array $extracted = null ): array {
		return array(
			'status'    => $status,
			'extracted' => $extracted,
		);
	}
}
