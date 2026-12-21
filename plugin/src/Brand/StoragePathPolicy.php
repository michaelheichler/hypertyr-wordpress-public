<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Support\PluginInfo;

final class StoragePathPolicy {

	public const ENV_VAR           = 'HYPERTYR_DOWNLOAD_STORAGE_DIR';
	public const FILTER            = 'hypertyr_download_storage_dir';
	public const ROOT_OPTION       = 'hypertyr_download_root';
	public const SITE_REGEX        = '/\Ahypertyr-site-[1-9][0-9]*\z/';
	private const WINDOWS_ABS_PATH = '/\A[A-Za-z]:\/.+/';
	private const UNC_ABS_PATH     = '/\A\/\/[^\/]+\/[^\/]+(?:\/.+)?\z/';

	/**
	 * @param list<string> $extra_forbidden_roots
	 */
	public function __construct(
		private readonly array $extra_forbidden_roots = array()
	) {}

	public static function configured_wordpress_base_dir( int $site_id, bool $remember = false ): ?string {
		$configured = '';
		if ( defined( self::ENV_VAR ) && is_string( constant( self::ENV_VAR ) ) ) {
			$configured = trim( (string) constant( self::ENV_VAR ) );
		}
		if ( '' === $configured ) {
			$env = getenv( self::ENV_VAR );
			if ( is_string( $env ) ) {
				$configured = trim( $env );
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( self::FILTER, $configured, $site_id );
			if ( is_string( $filtered ) ) {
				$configured = trim( $filtered );
			}
		}
		if ( '' !== $configured || ! UserLabelFiles::packaged() ) {
			return '' !== $configured ? $configured : null;
		}
		return self::download_base( $remember );
	}

	private static function download_base( bool $remember ): ?string {
		$base    = self::wordpress_upload_basedir();
		$uploads = null !== $base ? realpath( $base ) : false;
		if ( false === $uploads ) {
			return null;
		}
		$root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// Cron can lack DOCUMENT_ROOT, so accept only the mapping verified for these uploads.
		if ( '' === $root ) {
			$saved = get_option( self::ROOT_OPTION );
			$root  = is_array( $saved ) && ( $saved['uploads'] ?? null ) === $uploads ? ( $saved['root'] ?? '' ) : '';
		}
		if ( ! is_string( $root ) || '' === $root || ! self::is_strict_descendant( $uploads, $root ) ) {
			return null;
		}
		$canonical = realpath( $root );
		$private   = false === $canonical ? null : self::private_sibling( $canonical, $root );
		if ( null !== $private && $remember ) {
			update_option(
				self::ROOT_OPTION,
				array(
					'uploads' => $uploads,
					'root'    => $root,
				),
				false
			);
		}
		return $private;
	}

	public static function private_sibling( string $wordpress, string $document_root ): ?string {
		$root = rtrim( $wordpress, '/' );
		if ( '' === $root || rtrim( $document_root, '/' ) !== $root || realpath( $root ) !== $root ) {
			return null;
		}
		$parent = dirname( $root );
		$mode   = StagingWriter::run_quiet( static fn (): int|false => fileperms( $parent ) );
		if ( '/' === $parent || false === $mode || 0 !== ( $mode & 0022 ) || ! wp_is_writable( $parent ) ) {
			return null;
		}
		return $parent . '/.hypertyr-' . substr( hash( 'sha256', $root ), 0, 16 );
	}

	public function site_root_path( string $base_dir, int $site_id ): string {
		if ( $site_id < 1 ) {
			throw new BrandVerificationException( 'invalid_destination', 'Site identifier must be a positive integer.' );
		}
		$normalized_base = $this->validate_base_dir( $base_dir );
		$site_root       = $normalized_base . '/hypertyr-site-' . $site_id;
		$this->assert_no_symlink_in_path( $site_root );
		return $site_root;
	}

	public function validate_base_dir( string $base_dir ): string {
		$normalized = $this->normalize_safe_path( $base_dir );
		$this->assert_no_symlink_in_path( $normalized );
		$this->assert_outside_public_and_executable_locations( $normalized );
		return $normalized;
	}

	public function ensure_private_dir( string $dir, bool $tighten_existing = true ): string {
		$normalized = $this->normalize_safe_path( $dir );
		$this->assert_no_symlink_in_path( $normalized );
		$this->assert_outside_public_and_executable_locations( $normalized );
		$prefixes   = self::path_prefixes( $normalized );
		$last_index = count( $prefixes ) - 1;
		foreach ( $prefixes as $index => $prefix ) {
			$this->ensure_dir_step( $prefix, $tighten_existing && $index === $last_index );
		}
		$real = realpath( $normalized );
		if ( false === $real || is_link( $normalized ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Storage directory could not be resolved safely.' );
		}
		$this->assert_outside_public_and_executable_locations( self::collapse_separators( $real ) );
		return $real;
	}

	public function resolve_existing_subdir( string $parent_real, string $relative_name ): string {
		if ( '' === $relative_name || str_contains( $relative_name, "\0" ) || str_contains( $relative_name, '/' ) || str_contains( $relative_name, '\\' ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Subdirectory name contains invalid path characters.' );
		}
		$candidate = $parent_real . DIRECTORY_SEPARATOR . $relative_name;
		clearstatcache( true, $candidate );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $candidate ) );
		if ( ! is_array( $stat ) || 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Expected directory is absent or is not a regular directory.' );
		}
		$real = realpath( $candidate );
		if ( false === $real || ! self::is_strict_descendant( $real, $parent_real ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Resolved subdirectory escapes the site storage boundary.' );
		}
		return $real;
	}

	public static function is_strict_descendant( string $candidate, string $root ): bool {
		$norm_candidate = self::collapse_separators( $candidate );
		$norm_root      = self::collapse_separators( $root );
		return $norm_candidate !== $norm_root && str_starts_with( $norm_candidate . '/', $norm_root . '/' );
	}

	public static function is_same_or_descendant_path( string $candidate, string $root ): bool {
		$norm_candidate = self::collapse_separators( $candidate );
		$norm_root      = self::collapse_separators( $root );
		return $norm_candidate === $norm_root || str_starts_with( $norm_candidate . '/', $norm_root . '/' );
	}

	private function normalize_safe_path( string $path ): string {
		if ( '' === $path || str_contains( $path, "\0" ) || StagingWriter::has_stream_wrapper( $path ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Storage path is empty, invalid, or uses a stream wrapper.' );
		}
		$normalized = self::collapse_separators( $path );
		if ( '' === $normalized || ! self::is_absolute_path( $normalized ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Storage path must be an absolute path.' );
		}
		if ( 1 === preg_match( '#(?:^|/)\.\.?(?:/|$)#', $normalized ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Storage path contains disallowed dot segments.' );
		}
		return $normalized;
	}

	private static function collapse_separators( string $path ): string {
		$is_unc  = str_starts_with( $path, '\\\\' );
		$slashed = str_replace( '\\', '/', $path );
		if ( $is_unc ) {
			$rest = (string) preg_replace( '#/+#', '/', substr( $slashed, 2 ) );
			return rtrim( '//' . ltrim( $rest, '/' ), '/' );
		}
		$collapsed = (string) preg_replace( '#/+#', '/', $slashed );
		return rtrim( $collapsed, '/' );
	}

	private static function is_absolute_path( string $normalized ): bool {
		if ( str_starts_with( $normalized, '//' ) ) {
			return 1 === preg_match( self::UNC_ABS_PATH, $normalized );
		}
		return ( str_starts_with( $normalized, '/' ) && strlen( $normalized ) > 1 )
			|| 1 === preg_match( self::WINDOWS_ABS_PATH, $normalized );
	}

	private function assert_no_symlink_in_path( string $normalized ): void {
		foreach ( self::path_prefixes( $normalized ) as $prefix ) {
			clearstatcache( true, $prefix );
			$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $prefix ) );
			if ( is_array( $stat ) && 0120000 === ( (int) $stat['mode'] & 0170000 ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Storage path or ancestor is a symbolic link.' );
			}
		}
	}

	private function assert_outside_public_and_executable_locations( string $normalized ): void {
		foreach ( $this->forbidden_roots() as $forbidden ) {
			if ( self::is_same_or_descendant_path( $normalized, $forbidden ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Storage path must stay outside public web and executable directories.' );
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function forbidden_roots(): array {
		$candidates = array_merge(
			array( dirname( PluginInfo::file() ) ),
			$this->wordpress_and_web_roots(),
			$this->extra_forbidden_roots
		);
		$roots      = array();
		foreach ( $candidates as $candidate ) {
			$roots = array_merge( $roots, self::expand_root_variants( $candidate ) );
		}
		return array_values( array_unique( $roots ) );
	}

	/**
	 * @return list<string>
	 */
	private static function expand_root_variants( string $candidate ): array {
		$trimmed = self::collapse_separators( $candidate );
		if ( '' === $trimmed ) {
			return array();
		}
		$variants = array( $trimmed );
		$real     = realpath( $candidate );
		if ( false !== $real ) {
			$variants[] = self::collapse_separators( $real );
		}
		return $variants;
	}

	/**
	 * @return list<string>
	 */
	private function wordpress_and_web_roots(): array {
		$roots = array();
		foreach ( array( 'ABSPATH', 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR', 'HYPERTYR_DIR' ) as $constant ) {
			if ( defined( $constant ) && is_string( constant( $constant ) ) && '' !== constant( $constant ) ) {
				$roots[] = (string) constant( $constant );
			}
		}
		$doc_root = $_SERVER['DOCUMENT_ROOT'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( is_string( $doc_root ) && '' !== trim( $doc_root ) ) {
			$roots[] = $doc_root;
		}
		$upload_base = self::wordpress_upload_basedir();
		if ( null !== $upload_base ) {
			$roots[] = $upload_base;
		}
		return $roots;
	}

	private static function wordpress_upload_basedir(): ?string {
		$dir = null;
		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$dir = wp_get_upload_dir();
		} elseif ( function_exists( 'wp_upload_dir' ) ) {
			$dir = wp_upload_dir();
		}
		if ( ! is_array( $dir ) || ! empty( $dir['error'] ) ) {
			return null;
		}
		$basedir = $dir['basedir'] ?? '';
		return is_string( $basedir ) && '' !== trim( $basedir ) ? $basedir : null;
	}

	// Because existing parent directories may belong to the host, chmod runs only on new dirs or to strip group/other bits on the target dir.
	private function ensure_dir_step( string $dir, bool $is_target ): void {
		clearstatcache( true, $dir );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $dir ) );
		if ( is_array( $stat ) ) {
			if ( 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Storage path component is a symlink or non-directory.' );
			}
			$perms = (int) $stat['mode'] & 0777;
			if ( $is_target && 0 !== ( $perms & 0077 ) ) {
				self::enforce_private_mode( $dir, $perms & 0700 );
			}
			return;
		}
		if ( ! StagingWriter::run_quiet( static fn (): bool => mkdir( $dir, 0700 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			throw new BrandVerificationException( 'write_failed', 'Could not create private brand storage directory.' );
		}
		self::enforce_private_mode( $dir, 0700 );
	}

	private static function enforce_private_mode( string $dir, int $expected_mode ): void {
		$ok = StagingWriter::run_quiet( static fn (): bool => chmod( $dir, $expected_mode ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		clearstatcache( true, $dir );
		$after       = StagingWriter::run_quiet( static fn (): array|false => lstat( $dir ) );
		$actual_mode = is_array( $after ) ? ( (int) $after['mode'] & 0777 ) : -1;
		if ( ! $ok || $actual_mode !== $expected_mode ) {
			throw new BrandVerificationException( 'write_failed', 'Could not enforce private permissions on brand storage directory.' );
		}
	}

	/**
	 * @return list<string>
	 */
	private static function path_prefixes( string $normalized ): array {
		if ( str_starts_with( $normalized, '//' ) ) {
			return self::unc_path_prefixes( $normalized );
		}
		$is_absolute = str_starts_with( $normalized, '/' );
		$parts       = array_values( array_filter( explode( '/', $normalized ), static fn ( string $part ): bool => '' !== $part ) );
		$prefixes    = array();
		$current     = '';
		foreach ( $parts as $index => $part ) {
			$current    = 0 === $index ? ( $is_absolute ? '/' . $part : $part ) : $current . '/' . $part;
			$prefixes[] = $current;
		}
		return $prefixes;
	}

	/**
	 * @return list<string>
	 */
	private static function unc_path_prefixes( string $normalized ): array {
		$parts = array_values( array_filter( explode( '/', substr( $normalized, 2 ) ), static fn ( string $part ): bool => '' !== $part ) );
		if ( count( $parts ) < 2 ) {
			return array();
		}
		$current  = '//' . $parts[0] . '/' . $parts[1];
		$prefixes = array( $current );
		foreach ( array_slice( $parts, 2 ) as $part ) {
			$current   .= '/' . $part;
			$prefixes[] = $current;
		}
		return $prefixes;
	}
}
