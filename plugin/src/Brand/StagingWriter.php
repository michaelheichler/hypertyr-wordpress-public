<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class StagingWriter implements StageWriter {

	private const STREAM_SCHEME_PATTERN = '/\A[a-zA-Z][a-zA-Z0-9+.-]+:/';

	/** @var list<string> */
	private array $created_dirs = array();

	/** @var list<string> */
	private array $created_files = array();

	public function write( VerifiedPack $pack, string $staging_dir ): void {
		$normalized          = $this->normalize_staging_path( $staging_dir );
		$this->created_dirs  = array();
		$this->created_files = array();
		try {
			$real_root = $this->prepare_private_root( $normalized );
			foreach ( $pack->files() as $id => $bytes ) {
				$this->created_files[] = $this->write_single_asset( $real_root, $id, $bytes );
			}
		} catch ( \Throwable $error ) {
			$this->cleanup_created();
			throw $error;
		}
	}

	public static function has_stream_wrapper( string $path ): bool {
		return str_contains( $path, '://' ) || 1 === preg_match( self::STREAM_SCHEME_PATTERN, $path );
	}

	/**
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	public static function run_quiet( callable $operation ): mixed {
		set_error_handler( static fn (): bool => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
		try {
			return $operation();
		} finally {
			restore_error_handler();
		}
	}

	private function normalize_staging_path( string $staging_dir ): string {
		if ( '' === $staging_dir || str_contains( $staging_dir, "\0" ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Staging destination path is empty or contains NUL bytes.' );
		}
		if ( self::has_stream_wrapper( $staging_dir ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Stream wrapper paths are not permitted as staging destinations.' );
		}
		$normalized = rtrim( str_replace( '\\', '/', $staging_dir ), '/' );
		if ( '' === $normalized || 1 === preg_match( '#(?:^|/)\.\.(?:/|$)#', $normalized ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Staging destination path contains disallowed traversal segments.' );
		}
		$this->assert_no_symlink_in_path( $normalized );
		return $normalized;
	}

	private function assert_no_symlink_in_path( string $normalized ): void {
		foreach ( $this->path_prefixes( $normalized ) as $prefix ) {
			clearstatcache( true, $prefix );
			$stat = self::run_quiet( static fn (): array|false => lstat( $prefix ) );
			if ( is_array( $stat ) && 0120000 === ( (int) $stat['mode'] & 0170000 ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Staging destination or ancestor is a symbolic link.' );
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function path_prefixes( string $normalized ): array {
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

	private function prepare_private_root( string $normalized ): string {
		clearstatcache( true, $normalized );
		$existing = self::run_quiet( static fn (): array|false => lstat( $normalized ) );
		if ( is_array( $existing ) ) {
			$this->assert_empty_private_directory( $normalized, (int) $existing['mode'] );
		} else {
			$this->create_directory_chain( $normalized );
		}
		$real_root = realpath( $normalized );
		if ( false === $real_root || is_link( $normalized ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Staging destination directory could not be resolved safely.' );
		}
		return $real_root;
	}

	private function assert_empty_private_directory( string $dir, int $mode ): void {
		if ( 0040000 !== ( $mode & 0170000 ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Staging destination path exists and is not a directory.' );
		}
		$entries = self::run_quiet( static fn (): array|false => scandir( $dir ) );
		if ( ! is_array( $entries ) || array( '.', '..' ) !== $entries ) {
			throw new BrandVerificationException( 'invalid_destination', 'Staging destination directory must be new or empty.' );
		}
		if ( 0700 !== ( $mode & 0777 ) ) {
			$this->enforce_dir_mode( $dir, 'invalid_destination' );
		}
	}

	private function create_directory_chain( string $normalized ): void {
		foreach ( $this->path_prefixes( $normalized ) as $prefix ) {
			$this->ensure_private_directory_step( $prefix );
		}
	}

	private function ensure_private_directory_step( string $dir ): void {
		clearstatcache( true, $dir );
		$stat = self::run_quiet( static fn (): array|false => lstat( $dir ) );
		if ( is_array( $stat ) ) {
			if ( 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Staging path component is a symlink or non-directory.' );
			}
			return;
		}
		$made = self::run_quiet( static fn (): bool => mkdir( $dir, 0700 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! $made ) {
			throw new BrandVerificationException( 'write_failed', 'Could not create private staging directory.' );
		}
		$this->created_dirs[] = $dir;
		$this->enforce_dir_mode( $dir, 'write_failed' );
	}

	private function enforce_dir_mode( string $dir, string $error_code ): void {
		$ok = self::run_quiet( static fn (): bool => chmod( $dir, 0700 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		clearstatcache( true, $dir );
		$stat = self::run_quiet( static fn (): array|false => lstat( $dir ) );
		if ( $ok && is_array( $stat ) && 0700 === ( (int) $stat['mode'] & 0777 ) ) {
			return;
		}
		if ( 'invalid_destination' === $error_code ) {
			throw new BrandVerificationException( 'invalid_destination', 'Existing staging directory must enforce 0700 private permissions.' );
		}
		throw new BrandVerificationException( 'write_failed', 'Could not enforce 0700 permissions on staging directory.' );
	}

	private function write_single_asset( string $real_root, string $id, string $bytes ): string {
		AssetPathRules::assert_valid_id( $id );
		$parts     = explode( '/', $id );
		$file_name = array_pop( $parts );
		$real_dir  = $this->ensure_asset_directory( $real_root, $parts );
		$dest      = $real_dir . DIRECTORY_SEPARATOR . $file_name;
		if ( is_link( $dest ) || file_exists( $dest ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Destination asset path already exists or is a symbolic link.' );
		}
		$temp    = $real_dir . DIRECTORY_SEPARATOR . '.hypertyr-brand-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		$written = self::run_quiet( static fn (): int|false => file_put_contents( $temp, $bytes, LOCK_EX ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$chmod   = false !== $written && strlen( $bytes ) === $written
			&& self::run_quiet( static fn (): bool => chmod( $temp, 0600 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		if ( ! $chmod || ! self::run_quiet( static fn (): bool => rename( $temp, $dest ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			self::run_quiet( static fn (): bool => file_exists( $temp ) && unlink( $temp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			throw new BrandVerificationException( 'write_failed', 'Could not write verified asset bytes to staging destination.' );
		}
		return $dest;
	}

	/**
	 * @param list<string> $parts
	 */
	private function ensure_asset_directory( string $real_root, array $parts ): string {
		$dir = $real_root;
		foreach ( $parts as $segment ) {
			$dir .= DIRECTORY_SEPARATOR . $segment;
			$this->ensure_private_directory_step( $dir );
		}
		$real_dir = realpath( $dir );
		if ( false === $real_dir || ! str_starts_with( $real_dir . DIRECTORY_SEPARATOR, $real_root . DIRECTORY_SEPARATOR ) ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Resolved asset directory escapes staging root.' );
		}
		return $real_dir;
	}

	private function cleanup_created(): void {
		foreach ( array_reverse( $this->created_files ) as $file ) {
			self::run_quiet( static fn (): bool => unlink( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
		foreach ( array_reverse( $this->created_dirs ) as $dir ) {
			self::run_quiet( static fn (): bool => rmdir( $dir ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}
}
