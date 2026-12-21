<?php

declare(strict_types=1);

namespace Hypertyr\Support;

final class ImageLocks {

	private const SIGNING = array( 'size-sign', 'embed-swap' );

	public static function attachment_path( int $id ): ?string {
		return self::path( 'write', $id & 255 );
	}

	public static function signing_path( string $scope, string $target ): ?string {
		// Separate the pools because size signing nests an embed swap on the same file.
		if ( ! in_array( $scope, self::SIGNING, true ) ) {
			return null;
		}
		$real = realpath( $target );
		return self::path( $scope, ord( hash( 'sha256', false === $real ? $target : $real, true )[0] ) );
	}

	public static function journal(): ?\SplFileObject {
		return self::acquire( self::path( 'journal', 0 ), true );
	}

	private static function path( string $scope, int $slot ): ?string {
		$dir = self::directory( true );
		return null !== $dir ? sprintf( '%s/%s-%02x.lock', $dir, $scope, $slot ) : null;
	}

	private static function directory( bool $create ): ?string {
		$uploads = wp_upload_dir( null, false );
		$base    = $uploads['basedir'] ?? '';
		if ( ! empty( $uploads['error'] ) || ! is_string( $base ) || '' === $base || str_contains( $base, '://' ) ) {
			return null;
		}
		if ( $create && ! is_dir( $base ) && ! wp_mkdir_p( $base ) ) {
			return null;
		}
		$dir = realpath( $base );
		if ( false === $dir || ! is_dir( $dir ) ) {
			return null;
		}
		foreach ( array( 'hypertyr', 'locks' ) as $child ) {
			$dir .= DIRECTORY_SEPARATOR . $child;
			if ( is_link( $dir ) || ( ! is_dir( $dir ) && ( ! $create || ! wp_mkdir_p( $dir ) ) ) || realpath( $dir ) !== $dir ) {
				return null;
			}
		}
		return $dir;
	}

	public static function acquire( ?string $path, bool $exclusive, bool $create = true ): ?\SplFileObject {
		if ( null === $path || is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
			return null;
		}
		try {
			$file = new \SplFileObject( $path, $create ? 'c+' : 'r+' );
		} catch ( \RuntimeException ) {
			return null;
		}
		if ( ! $file->flock( ( $exclusive ? LOCK_EX : LOCK_SH ) | LOCK_NB ) ) {
			return null;
		}
		// Recheck the inode because uninstall can remove a lock between opening and locking it.
		clearstatcache( true, $path );
		$opened = $file->fstat();
		$actual = is_file( $path ) && ! is_link( $path ) ? stat( $path ) : false;
		if ( ! $opened || ! $actual || 0 !== $opened['size'] || 1 !== $opened['nlink'] || $opened['dev'] !== $actual['dev'] || $opened['ino'] !== $actual['ino'] ) {
			return null;
		}
		return $file;
	}

	public static function purge(): void {
		$dir = self::directory( false );
		if ( null === $dir || ! is_readable( $dir ) ) {
			return;
		}
		foreach ( new \FilesystemIterator( $dir ) as $entry ) {
			if ( ! $entry instanceof \SplFileInfo || 1 !== preg_match( '/\A(?:(?:write|size-sign|embed-swap)-[0-9a-f]{2}|journal-00)\.lock\z/', $entry->getFilename() ) ) {
				continue;
			}
			$file = self::acquire( $entry->getPathname(), true, false );
			if ( null !== $file ) {
				wp_delete_file( $entry->getPathname() );
				$file->flock( LOCK_UN );
			}
		}
	}
}
