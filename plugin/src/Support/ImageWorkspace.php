<?php

declare(strict_types=1);

namespace Hypertyr\Support;

use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\StagingWriter;
use Hypertyr\Brand\StoragePathPolicy;

final class ImageWorkspace {

	private const LEASE      = '/active.lock';
	private const STALE_AGE  = 3600;
	private const EXTENSIONS = array( 'jpg', 'jpeg', 'jpe', 'png', 'webp', 'gif', 'avif', 'heic', 'tmp' );

	/** @var array<string, string> */
	private static array $jobs = array();

	public static function path( string $target ): ?string {
		$dir = self::directory();
		if ( null === $dir ) {
			return null;
		}
		$ext = strtolower( pathinfo( $target, PATHINFO_EXTENSION ) );
		return $dir . '/stage-' . bin2hex( random_bytes( 16 ) ) . '.' . ( in_array( $ext, self::EXTENSIONS, true ) ? $ext : 'tmp' );
	}

	public static function directory(): ?string {
		$root = self::root( true );
		if ( null === $root ) {
			return null;
		}
		$dir = self::$jobs[ $root ] ?? self::start( $root );
		return null !== $dir && self::private_directory( $dir ) ? $dir : null;
	}

	public static function recovery_path( string $target ): ?string {
		$root = self::root( true );
		return null !== $root ? $root . '/swap-' . hash( 'sha256', $target ) . '.recovery' : null;
	}

	private static function root( bool $create ): ?string {
		$temp = realpath( sys_get_temp_dir() );
		if ( false === $temp || ! is_dir( $temp ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$base    = $uploads['basedir'] ?? '';
		if ( ! empty( $uploads['error'] ) || ! is_string( $base ) || '' === $base ) {
			return null;
		}
		$owner = function_exists( 'posix_geteuid' ) ? (string) posix_geteuid() : '';
		$site  = function_exists( 'get_current_blog_id' ) ? (string) get_current_blog_id() : '';
		$root  = $temp . '/hypertyr-work-' . substr( hash( 'sha256', $owner . '|' . $site . '|' . $base ), 0, 32 );
		try {
			$root = ( new StoragePathPolicy() )->validate_base_dir( $root );
		} catch ( BrandVerificationException ) {
			return null;
		}
		if ( $create && ! file_exists( $root ) ) {
			self::create_directory( $root );
		}
		return self::private_directory( $root ) ? $root : null;
	}

	private static function private_directory( string $dir ): bool {
		clearstatcache( true, $dir );
		return ! is_link( $dir ) && is_dir( $dir ) && realpath( $dir ) === $dir
			&& ( ! function_exists( 'posix_geteuid' ) || fileowner( $dir ) === posix_geteuid() )
			&& 0700 === ( fileperms( $dir ) & 0777 );
	}

	private static function create_directory( string $dir ): bool {
		// Create privately because tightening inherited permissions later would expose a window to other system users.
		return StagingWriter::run_quiet( static fn (): bool => mkdir( $dir, 0700 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
	}

	private static function start( string $root ): ?string {
		$dir = $root . '/job-' . bin2hex( random_bytes( 16 ) );
		if ( ! self::create_directory( $dir ) || ! self::private_directory( $dir ) ) {
			return null;
		}
		$lease = ImageLocks::acquire( $dir . self::LEASE, true );
		if ( null === $lease ) {
			return null;
		}
		self::$jobs[ $root ] = $dir;
		register_shutdown_function(
			static function () use ( $root, $dir, $lease ): void {
				unset( self::$jobs[ $root ] );
				self::finish( $dir, $lease );
			}
		);
		return $dir;
	}

	public static function cleanup(): void {
		$root = self::root( false );
		if ( null === $root ) {
			return;
		}
		$cutoff = time() - self::STALE_AGE;
		foreach ( new \FilesystemIterator( $root ) as $entry ) {
			if ( ! $entry instanceof \SplFileInfo ) {
				continue;
			}
			$dir = $entry->getPathname();
			if ( 1 !== preg_match( '/\Ajob-[0-9a-f]{32}\z/', $entry->getFilename() ) || ! self::private_directory( $dir ) ) {
				continue;
			}
			$modified = StagingWriter::run_quiet( static fn (): int|false => filemtime( $dir ) );
			if ( false === $modified || $modified >= $cutoff ) {
				continue;
			}
			$lease = ImageLocks::acquire( $dir . self::LEASE, true, false );
			if ( null !== $lease ) {
				self::finish( $dir, $lease );
			}
		}
	}

	private static function stage( \SplFileInfo $file ): bool {
		if ( $file->isLink() || ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), self::EXTENSIONS, true ) ) {
			return false;
		}
		$name = $file->getBasename( '.' . $file->getExtension() );
		return 1 === preg_match( '/\Astage-[0-9a-f]{32}\z/', $name )
			|| 1 === preg_match( '/-hypertyr-(?:big|small)-[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', $name );
	}

	private static function finish( string $dir, \SplFileObject $lease ): void {
		try {
			if ( ! self::private_directory( $dir ) ) {
				return;
			}
			foreach ( new \FilesystemIterator( $dir ) as $file ) {
				if ( $file instanceof \SplFileInfo && self::stage( $file ) ) {
					wp_delete_file( $file->getPathname() );
				}
			}
			wp_delete_file( $dir . self::LEASE );
			// Remove only empty job directories because another file may require manual recovery.
			StagingWriter::run_quiet( static fn (): bool => rmdir( $dir ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		} finally {
			$lease->flock( LOCK_UN );
		}
	}
}
