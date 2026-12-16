<?php

declare(strict_types=1);

namespace Hypertyr\Support;

// Because a site with FTP credentials fails background jobs through the global $wp_filesystem, local files use the direct transport.
final class LocalFiles {

	public const ASIDE_PREFIX = '.hypertyr-aside-';
	public const JOURNAL      = 'hypertyr_swap_journal';

	private static ?\WP_Filesystem_Direct $direct = null;

	public static function read( string $path ): string|false {
		return self::direct()->get_contents( $path );
	}

	public static function write( string $path, string $bytes ): bool {
		// Use a local mode because file constants affect every plugin.
		if ( defined( 'FS_CHMOD_FILE' ) ) {
			$mode = FS_CHMOD_FILE;
		} else {
			$index = ABSPATH . 'index.php';
			$mode  = ( is_file( $index ) ? fileperms( $index ) & 0777 : 0 ) | 0644;
		}
		return self::direct()->put_contents( $path, $bytes, $mode );
	}

	// Because WP_Filesystem_Direct::move() with overwrite deletes the target before its rename, the target steps aside and returns on failure.
	public static function replace( string $source, string $target ): bool {
		self::recover( $target );
		if ( ! self::direct()->exists( $target ) ) {
			return self::direct()->move( $source, $target );
		}
		self::journal_open( $target );
		if ( ! self::move_aside( $target ) ) {
			self::journal_close( $target );
			return false;
		}
		if ( self::install( $source, $target ) ) {
			self::drop_aside( $target );
			return true;
		}
		self::restore_aside( $target );
		return false;
	}

	// Because a worker can die between move_aside() and drop_aside(), a leftover aside copy wins only while the target is missing.
	public static function recover( string $target ): void {
		if ( self::direct()->exists( self::aside_of( $target ) ) ) {
			if ( self::direct()->exists( $target ) ) {
				self::drop_aside( $target );
			} else {
				self::direct()->move( self::aside_of( $target ), $target );
			}
		}
		self::journal_close( $target );
	}

	// Because only this plugin's own journal names a swap, files it never recorded stay untouched.
	public static function recover_stale( int $started_before, int $limit ): int {
		$journal = get_option( self::JOURNAL, array() );
		$stale   = array();
		foreach ( is_array( $journal ) ? $journal : array() as $target => $started_at ) {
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
		return dirname( $target ) . '/' . self::ASIDE_PREFIX . basename( $target );
	}

	private static function move_aside( string $target ): bool {
		return self::direct()->move( $target, self::aside_of( $target ) );
	}

	private static function install( string $source, string $target ): bool {
		return self::direct()->move( $source, $target );
	}

	private static function drop_aside( string $target ): void {
		self::direct()->delete( self::aside_of( $target ), false, 'f' );
		self::journal_close( $target );
	}

	private static function restore_aside( string $target ): void {
		$aside = self::aside_of( $target );
		if ( self::direct()->exists( $aside ) ) {
			self::direct()->delete( $target, false, 'f' );
			self::direct()->move( $aside, $target );
		}
		self::journal_close( $target );
	}

	private static function journal_open( string $target ): void {
		$journal            = get_option( self::JOURNAL, array() );
		$journal            = is_array( $journal ) ? $journal : array();
		$journal[ $target ] = time();
		update_option( self::JOURNAL, $journal, false );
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
