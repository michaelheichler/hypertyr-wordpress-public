<?php

declare(strict_types=1);

namespace Hypertyr\Support;

use Hypertyr\Brand\StagingWriter;

// Because a site with FTP credentials fails background jobs through the global $wp_filesystem, local files use the direct transport.
final class LocalFiles {

	public const JOURNAL = 'hypertyr_swap_journal';

	private static ?\WP_Filesystem_Direct $direct = null;

	public static function read( string $path ): string|false {
		return self::direct()->get_contents( $path );
	}

	public static function write( string $path, string $bytes ): bool {
		// Match WordPress's default permissions without defining site-wide constants.
		if ( defined( 'FS_CHMOD_FILE' ) ) {
			$mode = FS_CHMOD_FILE;
		} else {
			$index = ABSPATH . 'index.php';
			$mode  = ( is_file( $index ) ? fileperms( $index ) & 0777 : 0 ) | 0644;
		}
		return self::direct()->put_contents( $path, $bytes, $mode );
	}

	public static function replace( string $source, string $target ): bool {
		$aside = self::aside_of( $target );
		if ( '' === $aside || is_link( $target ) || is_link( $source ) || is_link( $aside ) || $source === $target ) {
			return false;
		}
		if ( is_file( $aside ) ) {
			self::recover( $target );
			if ( is_file( $aside ) ) {
				return false;
			}
		}
		if ( ! is_file( $source ) || ! is_readable( $source ) || ( file_exists( $target ) && ! is_file( $target ) ) ) {
			return false;
		}
		$from = stat( $source );
		$to   = StagingWriter::run_quiet( static fn (): array|false => stat( is_file( $target ) ? $target : dirname( $target ) ) );
		if ( ! $from || ! $to ) {
			return false;
		}
		if ( $from['dev'] === $to['dev'] ) {
			// Rename atomically because WP_Filesystem_Direct::move with overwrite would delete the original first.
			return StagingWriter::run_quiet( static fn (): bool => rename( $source, $target ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		}
		return self::transfer( $source, $target, $aside );
	}

	private static function transfer( string $source, string $target, string $aside ): bool {
		// A recovery operation may have to recreate a missing target even if the existing file is writable.
		if ( ! self::direct()->is_writable( dirname( $target ) ) ) {
			return false;
		}
		$after = hash_file( 'sha256', $source );
		if ( false === $after ) {
			return false;
		}
		if ( ! file_exists( $target ) ) {
			return self::install_new( $source, $target, $after );
		}
		$lock = ImageLocks::journal();
		if ( null === $lock ) {
			return false;
		}
		try {
			return self::replace_with_backup( $source, $target, $aside, $after );
		} finally {
			$lock->flock( LOCK_UN );
		}
	}

	private static function install_new( string $source, string $target, string $after ): bool {
		// Reserve the name exclusively because a failed copy must never remove another writer's output.
		try {
			$file = new \SplFileObject( $target, 'x' );
		} catch ( \RuntimeException ) {
			return false;
		}
		unset( $file );
		if ( self::copy_verified( $source, $target, $after, true ) && self::direct()->delete( $source, false, 'f' ) ) {
			return true;
		}
		self::direct()->delete( $target, false, 'f' );
		return false;
	}

	private static function replace_with_backup( string $source, string $target, string $aside, string $after ): bool {
		$before = hash_file( 'sha256', $target );
		if ( false === $before || file_exists( $aside ) || ! self::journal_open( $target, $before, $after ) ) {
			return false;
		}
		if ( ! self::copy_verified( $target, $aside, $before, false ) || hash_file( 'sha256', $target ) !== $before ) {
			self::drop_aside( $target, $aside );
			return false;
		}
		if ( self::copy_verified( $source, $target, $after, true ) && self::direct()->delete( $source, false, 'f' ) ) {
			self::drop_aside( $target, $aside );
			return true;
		}
		self::restore_aside( $target, $aside, $before );
		return false;
	}

	private static function copy_verified( string $source, string $target, string $digest, bool $overwrite ): bool {
		if ( is_link( $source ) || is_link( $target ) || ! is_file( $source ) ) {
			return false;
		}
		$copied = StagingWriter::run_quiet( static fn (): bool => self::direct()->copy( $source, $target, $overwrite ) );
		clearstatcache( true, $target );
		return $copied && is_file( $target ) && hash_file( 'sha256', $target ) === $digest;
	}

	public static function recover( string $target ): void {
		$lock = ImageLocks::journal();
		if ( null !== $lock ) {
			try {
				self::recover_locked( $target );
			} finally {
				$lock->flock( LOCK_UN );
			}
		}
	}

	// Verify both digests because a cross-device copy can leave a partly written target after interruption.
	private static function recover_locked( string $target ): void {
		$aside = self::aside_of( $target );
		if ( '' === $aside || is_link( $aside ) || is_link( $target ) ) {
			return;
		}
		if ( ! is_file( $aside ) ) {
			self::journal_close( $target );
			return;
		}
		$journal = get_option( self::JOURNAL, array() );
		$entry   = is_array( $journal ) ? ( $journal[ $target ] ?? null ) : null;
		$current = is_file( $target ) ? hash_file( 'sha256', $target ) : false;
		if ( false !== $current && ( ! is_array( $entry ) || in_array( $current, array( $entry['before'] ?? null, $entry['after'] ?? null ), true ) ) ) {
			self::drop_aside( $target, $aside );
			return;
		}
		$before = is_array( $entry ) ? ( $entry['before'] ?? null ) : hash_file( 'sha256', $aside );
		if ( is_string( $before ) ) {
			self::restore_aside( $target, $aside, $before );
		}
	}

	// Because only this plugin's own journal names a swap, files it never recorded stay untouched.
	public static function recover_stale( int $started_before, int $limit ): int {
		$journal = get_option( self::JOURNAL, array() );
		$stale   = array();
		foreach ( is_array( $journal ) ? $journal : array() as $target => $entry ) {
			$started_at = is_array( $entry ) ? ( $entry['started'] ?? null ) : $entry;
			if ( is_int( $started_at ) && $started_at < $started_before ) {
				$stale[ (string) $target ] = $started_at;
			}
		}
		asort( $stale );
		$targets = array_slice( array_keys( $stale ), 0, max( 0, $limit ) );
		foreach ( $targets as $target ) {
			self::recover( $target );
		}
		return count( $targets );
	}

	public static function aside_of( string $target ): string {
		return ImageWorkspace::recovery_path( $target ) ?? '';
	}

	private static function drop_aside( string $target, string $aside ): void {
		if ( ! is_file( $aside ) || self::direct()->delete( $aside, false, 'f' ) ) {
			self::journal_close( $target );
		}
	}

	private static function restore_aside( string $target, string $aside, string $before ): void {
		if ( hash_file( 'sha256', $aside ) === $before && self::copy_verified( $aside, $target, $before, true ) ) {
			self::drop_aside( $target, $aside );
		}
	}

	private static function journal_open( string $target, string $before, string $after ): bool {
		$journal            = get_option( self::JOURNAL, array() );
		$journal            = is_array( $journal ) ? $journal : array();
		$journal[ $target ] = array(
			'started' => time(),
			'before'  => $before,
			'after'   => $after,
		);
		return update_option( self::JOURNAL, $journal, false );
	}

	private static function journal_close( string $target ): void {
		$journal = get_option( self::JOURNAL, array() );
		if ( ! is_array( $journal ) || ! array_key_exists( $target, $journal ) ) {
			return;
		}
		unset( $journal[ $target ] );
		if ( array() === $journal ) {
			delete_option( self::JOURNAL );
			return;
		}
		update_option( self::JOURNAL, $journal, false );
	}

	private static function direct(): \WP_Filesystem_Direct {
		if ( null === self::$direct ) {
			if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			}
			self::$direct = new \WP_Filesystem_Direct( null );
		}
		return self::$direct;
	}
}
