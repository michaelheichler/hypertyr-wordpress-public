<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingStore {

	public const FINGERPRINT_META       = '_hypertyr_matching_fingerprint';
	public const DUPLICATES_META        = '_hypertyr_matching_duplicates';
	public const PENDING_OP_META        = '_hypertyr_matching_pending_op';
	public const OPT_IN_META            = '_hypertyr_matching_opt_in';
	public const SCHEMA_VERSION         = 1;
	public const MAX_CANDIDATES         = 1000;
	public const MAX_FP_LEN             = 131072;
	public const OPT_IN_TTL             = 18000;
	public const MAX_COMPARE_BATCHES    = MatchingOperationStore::MAX_COMPARE_BATCHES;
	public const MAX_ACTIVE_COMPARE_OPS = MatchingOperationStore::MAX_ACTIVE_COMPARE_OPS;
	private const UUID_V4_RE            = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';

	public static function is_valid_uuid_v4( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::UUID_V4_RE, $value );
	}

	public static function generate_uuid_v4(): string {
		if ( function_exists( 'wp_generate_uuid4' ) ) {
			return wp_generate_uuid4();
		}
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0F ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3F ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	public static function is_valid_opaque_fingerprint( mixed $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$trimmed = trim( $value );
		return '' !== $trimmed && strlen( $trimmed ) <= self::MAX_FP_LEN && ! str_contains( $value, "\0" );
	}

	/** @return array{version:int,site_id:string,file_hash:string,fingerprint:string,indexed_at:int}|null */
	public static function read_fingerprint( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::FINGERPRINT_META, true );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$site_id     = $raw['site_id'] ?? null;
		$file_hash   = $raw['file_hash'] ?? null;
		$fingerprint = $raw['fingerprint'] ?? null;
		if ( ! is_string( $site_id ) || '' === $site_id || ! is_string( $file_hash ) || '' === $file_hash || ! is_string( $fingerprint ) || ! self::is_valid_opaque_fingerprint( $fingerprint ) ) {
			return null;
		}
		return array(
			'version'     => self::SCHEMA_VERSION,
			'site_id'     => $site_id,
			'file_hash'   => $file_hash,
			'fingerprint' => $fingerprint,
			'indexed_at'  => is_int( $raw['indexed_at'] ?? null ) ? $raw['indexed_at'] : 0,
		);
	}

	public static function bound_fingerprint( int $attachment_id, string $site_id, string $file_hash ): ?string {
		if ( '' === $site_id || '' === $file_hash ) {
			return null;
		}
		$stored = self::read_fingerprint( $attachment_id );
		if ( null === $stored || $stored['site_id'] !== $site_id || ! hash_equals( $stored['file_hash'], $file_hash ) ) {
			return null;
		}
		return $stored['fingerprint'];
	}

	/** @param array{site_id:string,file_hash:string,fingerprint:string} $record */
	public static function save_fingerprint( int $attachment_id, array $record ): void {
		update_post_meta(
			$attachment_id,
			self::FINGERPRINT_META,
			array(
				'version'     => self::SCHEMA_VERSION,
				'site_id'     => $record['site_id'],
				'file_hash'   => $record['file_hash'],
				'fingerprint' => $record['fingerprint'],
				'indexed_at'  => time(),
			)
		);
	}

	/** @param array<string, mixed> $snapshot */
	public static function save_duplicates( int $attachment_id, array $snapshot ): void {
		$site_id        = is_string( $snapshot['site_id'] ?? null ) ? $snapshot['site_id'] : '';
		$file_hash      = is_string( $snapshot['file_hash'] ?? null ) ? $snapshot['file_hash'] : '';
		$checked_at     = is_int( $snapshot['checked_at'] ?? null ) ? $snapshot['checked_at'] : time();
		$compared_count = is_int( $snapshot['compared_count'] ?? null ) ? $snapshot['compared_count'] : 0;
		update_post_meta(
			$attachment_id,
			self::DUPLICATES_META,
			array(
				'version'        => self::SCHEMA_VERSION,
				'site_id'        => $site_id,
				'file_hash'      => $file_hash,
				'checked_at'     => $checked_at,
				'compared_count' => max( 0, $compared_count ),
				'matches'        => is_array( $snapshot['matches'] ?? null ) ? array_values( $snapshot['matches'] ) : array(),
			)
		);
	}

	/** @return array{version:int,site_id:string,file_hash:string,checked_at:int,compared_count:int,matches:list<mixed>}|null */
	public static function read_duplicates( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::DUPLICATES_META, true );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$site_id   = $raw['site_id'] ?? null;
		$file_hash = $raw['file_hash'] ?? null;
		$matches   = $raw['matches'] ?? null;
		if ( ! is_string( $site_id ) || '' === $site_id || ! is_string( $file_hash ) || '' === $file_hash || ! is_array( $matches ) ) {
			return null;
		}
		return array(
			'version'        => self::SCHEMA_VERSION,
			'site_id'        => $site_id,
			'file_hash'      => $file_hash,
			'checked_at'     => is_int( $raw['checked_at'] ?? null ) ? $raw['checked_at'] : 0,
			'compared_count' => is_int( $raw['compared_count'] ?? null ) ? $raw['compared_count'] : 0,
			'matches'        => array_values( $matches ),
		);
	}

	/** @param array<string, mixed> $expected */
	public static function duplicates_saved( int $attachment_id, array $expected ): bool {
		$saved       = self::read_duplicates( $attachment_id );
		$exp_site_id = is_string( $expected['site_id'] ?? null ) ? $expected['site_id'] : '';
		$exp_hash    = is_string( $expected['file_hash'] ?? null ) ? $expected['file_hash'] : '';
		$exp_checked = is_int( $expected['checked_at'] ?? null ) ? $expected['checked_at'] : -1;
		$exp_count   = is_int( $expected['compared_count'] ?? null ) ? $expected['compared_count'] : -2;
		return null !== $saved
			&& $saved['site_id'] === $exp_site_id
			&& hash_equals( $saved['file_hash'], $exp_hash )
			&& $saved['checked_at'] === $exp_checked
			&& $saved['compared_count'] === $exp_count;
	}

	public static function fingerprint_operation_id( int $attachment_id, string $site_id, string $file_hash ): string {
		return MatchingOperationStore::fingerprint_operation_id( $attachment_id, $site_id, $file_hash );
	}

	public static function clear_fingerprint_operation( int $attachment_id, string $operation_id ): void {
		MatchingOperationStore::clear_fingerprint_operation( $attachment_id, $operation_id );
	}

	public static function compare_operation_id( int $attachment_id, string $site_id, string $request_hash ): string {
		return MatchingOperationStore::compare_operation_id( $attachment_id, $site_id, $request_hash );
	}

	/** @return array<int, array<string, mixed>>|null */
	public static function read_completed_compare( int $attachment_id, string $site_id, string $request_hash ): ?array {
		return MatchingOperationStore::read_completed_compare( $attachment_id, $site_id, $request_hash );
	}

	/** @param array<string, mixed> $record */
	public static function complete_compare_operation( int $attachment_id, string $request_hash, array $record ): void {
		MatchingOperationStore::complete_compare_operation( $attachment_id, $request_hash, $record );
	}

	public static function clear_compare_operation( int $attachment_id, string $request_hash, string $operation_id ): void {
		MatchingOperationStore::clear_compare_operation( $attachment_id, $request_hash, $operation_id );
	}

	/** @param list<array{hash:string,operation_id:string}> $operations */
	public static function clear_compare_operations( int $attachment_id, array $operations ): void {
		MatchingOperationStore::clear_compare_operations( $attachment_id, $operations );
	}

	/** @param array<string, mixed> $grant */
	public static function grant_opt_in( int $attachment_id, array $grant ): string {
		$now      = time();
		$raw_id   = $grant['grant_id'] ?? null;
		$grant_id = is_string( $raw_id ) && self::is_valid_uuid_v4( $raw_id ) ? $raw_id : self::generate_uuid_v4();
		$source   = 'auto' === ( $grant['source'] ?? '' ) ? 'auto' : 'manual';
		update_post_meta(
			$attachment_id,
			self::OPT_IN_META,
			array(
				'version'       => self::SCHEMA_VERSION,
				'grant_id'      => $grant_id,
				'source'        => $source,
				'site_id'       => is_string( $grant['site_id'] ?? null ) ? $grant['site_id'] : '',
				'file_hash'     => is_string( $grant['file_hash'] ?? null ) ? $grant['file_hash'] : '',
				'user_id'       => is_int( $grant['user_id'] ?? null ) ? $grant['user_id'] : 0,
				'force_refresh' => ! empty( $grant['force_refresh'] ),
				'requested_at'  => $now,
				'expires_at'    => $now + self::OPT_IN_TTL,
			)
		);
		return $grant_id;
	}

	/** @return array{version:int,grant_id:string,source:'auto'|'manual',site_id:string,file_hash:string,user_id:int,force_refresh:bool,requested_at:int,expires_at:int}|null */
	public static function read_opt_in( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::OPT_IN_META, true );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$site_id      = $raw['site_id'] ?? null;
		$file_hash    = $raw['file_hash'] ?? null;
		$user_id      = $raw['user_id'] ?? null;
		$requested_at = $raw['requested_at'] ?? null;
		$expires_at   = $raw['expires_at'] ?? null;
		$valid        = is_string( $site_id ) && '' !== $site_id && is_string( $file_hash ) && '' !== $file_hash
			&& is_int( $user_id ) && $user_id > 0 && is_int( $requested_at ) && $requested_at > 0 && is_int( $expires_at );
		if ( ! $valid ) {
			return null;
		}
		$effective_expiry = min( $expires_at, $requested_at + self::OPT_IN_TTL );
		if ( $effective_expiry <= time() ) {
			return null;
		}
		return array(
			'version'       => self::SCHEMA_VERSION,
			'grant_id'      => is_string( $raw['grant_id'] ?? null ) ? $raw['grant_id'] : '',
			'source'        => 'auto' === ( $raw['source'] ?? '' ) ? 'auto' : 'manual',
			'site_id'       => $site_id,
			'file_hash'     => $file_hash,
			'user_id'       => $user_id,
			'force_refresh' => ! empty( $raw['force_refresh'] ),
			'requested_at'  => $requested_at,
			'expires_at'    => $effective_expiry,
		);
	}

	/** @return array{version:int,grant_id:string,source:'auto'|'manual',site_id:string,file_hash:string,user_id:int,force_refresh:bool,requested_at:int,expires_at:int}|null */
	public static function read_opt_in_fresh( int $attachment_id ): ?array {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $attachment_id, 'post_meta' );
		}
		return self::read_opt_in( $attachment_id );
	}

	public static function clear_opt_in( int $attachment_id, ?string $grant_id = null ): void {
		if ( null !== $grant_id && '' !== $grant_id ) {
			$raw    = get_post_meta( $attachment_id, self::OPT_IN_META, true );
			$stored = is_array( $raw ) && is_string( $raw['grant_id'] ?? null ) ? $raw['grant_id'] : '';
			if ( '' !== $stored && $stored !== $grant_id ) {
				return;
			}
		}
		delete_post_meta( $attachment_id, self::OPT_IN_META );
	}

	/** @return list<int> */
	public static function fingerprinted_attachment_ids( int $exclude_id, string $site_id, int $limit = self::MAX_CANDIDATES ): array {
		global $wpdb;
		if ( '' === $site_id || ! $wpdb instanceof \wpdb ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because bounded postmeta lookup avoids loading full post objects.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND post_id != %d ORDER BY post_id ASC LIMIT %d',
				$wpdb->postmeta,
				self::FINGERPRINT_META,
				$exclude_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? self::extract_site_ids( $rows, $site_id ) : array();
	}

	/**
	 * @param array<mixed> $rows
	 * @return list<int>
	 */
	private static function extract_site_ids( array $rows, string $site_id ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$post_id = is_numeric( $row['post_id'] ?? null ) ? (int) $row['post_id'] : 0;
			$raw     = $row['meta_value'] ?? '';
			$meta    = is_string( $raw ) ? maybe_unserialize( $raw ) : $raw;
			if ( $post_id > 0 && is_array( $meta ) && self::SCHEMA_VERSION === ( $meta['version'] ?? 0 ) && ( $meta['site_id'] ?? '' ) === $site_id && self::is_valid_opaque_fingerprint( $meta['fingerprint'] ?? null ) ) {
				$ids[] = $post_id;
			}
		}
		return $ids;
	}
}
