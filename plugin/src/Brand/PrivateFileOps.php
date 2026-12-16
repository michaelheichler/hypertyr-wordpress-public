<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PrivateFileOps {

	public static function create_private_file( string $path, string $bytes ): void {
		$handle = StagingWriter::run_quiet( static fn () => fopen( $path, 'xb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! is_resource( $handle ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Could not exclusively claim the private storage directory.' );
		}
		try {
			if ( ! StagingWriter::run_quiet( static fn (): bool => chmod( $path, 0600 ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
				throw new BrandVerificationException( 'write_failed', 'Could not secure the storage owner marker.' );
			}
			self::write_all_and_sync( $handle, $bytes );
		} finally {
			StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	public static function atomic_write_file( string $target_path, string $bytes ): void {
		$dir = dirname( $target_path );
		clearstatcache( true, $target_path );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $target_path ) );
		if ( is_array( $stat ) && ( 0100000 !== ( (int) $stat['mode'] & 0170000 ) || 1 !== (int) $stat['nlink'] ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Target file path is a link or directory.' );
		}
		$temp   = $dir . DIRECTORY_SEPARATOR . '.hypertyr-brand-' . bin2hex( random_bytes( 8 ) ) . '.tmp';
		$handle = StagingWriter::run_quiet( static fn () => fopen( $temp, 'wb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! is_resource( $handle ) ) {
			throw new BrandVerificationException( 'write_failed', 'Could not open temporary file for atomic write.' );
		}
		try {
			self::write_all_and_sync( $handle, $bytes );
		} catch ( \Throwable $error ) {
			StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			StagingWriter::run_quiet( static fn (): bool => file_exists( $temp ) && unlink( $temp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			throw $error;
		}
		$closed = StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$chmod  = $closed && StagingWriter::run_quiet( static fn (): bool => chmod( $temp, 0600 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		if ( ! $chmod || ! StagingWriter::run_quiet( static fn (): bool => rename( $temp, $target_path ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			StagingWriter::run_quiet( static fn (): bool => file_exists( $temp ) && unlink( $temp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			throw new BrandVerificationException( 'write_failed', 'Could not finalize atomic file write.' );
		}
	}

	// Because lstat plus fstat identity and nlink checks reject symlinks, hard links, and path swaps.
	public static function read_bounded_regular_file( string $path, int $max_bytes ): string {
		clearstatcache( true, $path );
		$lstat = StagingWriter::run_quiet( static fn (): array|false => lstat( $path ) );
		if ( ! is_array( $lstat ) || 0100000 !== ( (int) $lstat['mode'] & 0170000 ) || 1 !== (int) $lstat['nlink'] ) {
			throw new BrandVerificationException( 'integrity_failed', 'Expected brand file is missing, linked, or not a regular file.' );
		}
		$handle = StagingWriter::run_quiet( static fn () => fopen( $path, 'rb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! is_resource( $handle ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Expected brand file could not be opened.' );
		}
		try {
			return self::read_verified_stream( $handle, $lstat, $max_bytes );
		} finally {
			StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	public static function remove_tree_within( string $target, string $boundary_root ): void {
		$boundary_real = realpath( $boundary_root );
		if ( false === $boundary_real ) {
			return;
		}
		clearstatcache( true, $target );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $target ) );
		if ( ! is_array( $stat ) ) {
			return;
		}
		if ( 0120000 === ( (int) $stat['mode'] & 0170000 ) ) {
			self::unlink_symlink_within( $target, $boundary_real );
			return;
		}
		$target_real = realpath( $target );
		if ( false === $target_real || ! StoragePathPolicy::is_strict_descendant( $target_real, $boundary_real ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Deletion target escapes the allowed storage boundary.' );
		}
		if ( 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			StagingWriter::run_quiet( static fn (): bool => unlink( $target_real ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			return;
		}
		self::delete_directory_contents( $target_real, $boundary_real );
		StagingWriter::run_quiet( static fn (): bool => rmdir( $target_real ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	public static function remove_dir_if_empty( string $dir, string $boundary_root ): void {
		$boundary_real = realpath( $boundary_root );
		$dir_real      = realpath( $dir );
		if ( false === $boundary_real || false === $dir_real || ! StoragePathPolicy::is_strict_descendant( $dir_real, $boundary_real ) ) {
			return;
		}
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $dir_real ) );
		if ( is_array( $entries ) && array( '.', '..' ) === $entries ) {
			StagingWriter::run_quiet( static fn (): bool => rmdir( $dir_real ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
	}

	/**
	 * @param resource               $handle
	 * @param array<int|string, int> $lstat
	 */
	private static function read_verified_stream( $handle, array $lstat, int $max_bytes ): string {
		$fstat = StagingWriter::run_quiet( static fn (): array|false => fstat( $handle ) );
		if ( ! is_array( $fstat )
			|| 0100000 !== ( (int) $fstat['mode'] & 0170000 )
			|| 1 !== (int) $fstat['nlink']
			|| (int) $fstat['dev'] !== $lstat['dev']
			|| (int) $fstat['ino'] !== $lstat['ino'] ) {
			throw new BrandVerificationException( 'integrity_failed', 'Opened brand file failed identity or link verification.' );
		}
		$size = (int) $fstat['size'];
		if ( $size < 1 || $size > $max_bytes ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored brand file size is outside expected bounds.' );
		}
		$bytes = StagingWriter::run_quiet( static fn (): string|false => stream_get_contents( $handle, $max_bytes + 1 ) );
		if ( ! is_string( $bytes ) || strlen( $bytes ) !== $size ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored brand file could not be read completely.' );
		}
		return $bytes;
	}

	private static function unlink_symlink_within( string $target, string $boundary_real ): void {
		$parent_real = realpath( dirname( $target ) );
		if ( false !== $parent_real && StoragePathPolicy::is_same_or_descendant_path( $parent_real, $boundary_real ) ) {
			StagingWriter::run_quiet( static fn (): bool => unlink( $target ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	private static function delete_directory_contents( string $dir_real, string $boundary_real ): void {
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $dir_real ) );
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $name ) {
			self::remove_tree_within( $dir_real . DIRECTORY_SEPARATOR . $name, $boundary_real );
		}
	}

	/**
	 * @param resource $handle
	 */
	private static function write_all_and_sync( $handle, string $bytes ): void {
		$total   = strlen( $bytes );
		$written = 0;
		while ( $written < $total ) {
			$chunk = StagingWriter::run_quiet( static fn (): int|false => fwrite( $handle, substr( $bytes, $written ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			if ( false === $chunk || 0 === $chunk ) {
				throw new BrandVerificationException( 'write_failed', 'Interrupted write while persisting brand storage file.' );
			}
			$written += $chunk;
		}
		if ( ! StagingWriter::run_quiet( static fn (): bool => fflush( $handle ) ) ) {
			throw new BrandVerificationException( 'write_failed', 'Could not flush temporary brand storage file.' );
		}
		if ( function_exists( 'fsync' ) ) {
			StagingWriter::run_quiet( static fn (): bool => fsync( $handle ) );
		}
	}
}
