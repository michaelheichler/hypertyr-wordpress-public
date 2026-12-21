<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Authorship\Rights;
use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\StoragePathPolicy;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Support\LocalFiles;

// Keep the local download store separate from verified artwork and the public uploads tree.
final class PrivateCopies {

	public const PENDING = 'hypertyr_download_move_pending';

	private const PREFIX = 'hypertyr-private-';

	private static function folder( int $id, bool $create ): ?string {
		$blog = get_current_blog_id();
		$base = StoragePathPolicy::configured_wordpress_base_dir( $blog, $create );
		if ( null === $base || $blog < 1 ) {
			return null;
		}
		$store = DownloadKey::reference( 'directory', '', $create );
		if ( null === $store ) {
			return null;
		}
		$policy = new StoragePathPolicy();
		try {
			$dir = $policy->validate_base_dir( $base . '/hypertyr-downloads-' . substr( $store, 0, 24 ) . ( $id ? '/' . $id : '' ) );
			if ( $create ) {
				return $policy->ensure_private_dir( $dir );
			}
			return is_dir( $dir ) && realpath( $dir ) === $dir ? $dir : null;
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	public static function require_storage( int $id = 0 ): string {
		$dir = self::folder( $id, true );
		if ( null === $dir || ! wp_is_writable( $dir ) ) {
			throw new LabelError( 'download_storage', esc_html__( 'Protected downloads require private storage outside the public web directory.', 'hypertyr' ) );
		}
		return $dir;
	}

	private static function stem( int $id ): ?string {
		// During a credit change, never release an older copy under a new source name.
		$credit = array( Authorship::credit( $id )?->to_array(), Rights::of( $id )['copyright'] );
		$ref    = DownloadKey::reference( 'credit', (string) wp_json_encode( $credit ) );
		return null === $ref ? null : self::PREFIX . substr( $ref, 0, 20 );
	}

	public static function target( int $id, string $attached ): string {
		if ( ProtectionMode::Open === ProtectionMode::current() ) {
			return $attached;
		}
		$dir  = self::require_storage( $id );
		$stem = self::stem( $id );
		if ( null === $stem ) {
			throw new LabelError( 'download_storage', esc_html__( 'Protected downloads require private storage outside the public web directory.', 'hypertyr' ) );
		}
		return $dir . '/' . $stem . '.' . pathinfo( $attached, PATHINFO_EXTENSION );
	}

	public static function private_name( string $name ): bool {
		return 1 === preg_match( '/\A' . preg_quote( self::PREFIX, '/' ) . '[0-9a-f]{20}-hypertyr-(?:big|small)-[0-9a-f-]{36}\.[a-z0-9]+\z/i', $name );
	}

	public static function available( int $id, string $name, string $uploads ): ?string {
		if ( ! self::private_name( $name ) && is_file( $uploads . '/' . $name ) ) {
			return $uploads . '/' . $name;
		}
		$dir = self::folder( $id, false );
		if ( null === $dir ) {
			return null;
		}
		$file = $dir . '/' . $name;
		return is_file( $file ) && ! is_link( $file ) && realpath( $file ) === $file ? $file : null;
	}

	public static function eligible( int $id, string $path, string $size ): bool {
		$stem = self::stem( $id );
		return null !== $stem && self::private_name( basename( $path ) )
			&& str_starts_with( basename( $path ), $stem . '-hypertyr-' . $size . '-' )
			&& self::folder( $id, false ) === dirname( $path )
			&& ! is_link( $path ) && realpath( $path ) === $path;
	}

	/** @param array<string, ?string> $names */
	public static function directory( int $id, array $names, string $uploads ): string {
		$name = $names[ DownloadRendition::FILE ] ?? $names[ DownloadRendition::SMALL ] ?? '';
		return self::private_name( $name ) ? self::require_storage( $id ) : $uploads;
	}

	public static function cleanup( int $id ): void {
		$dir = self::folder( $id, false );
		if ( null === $dir ) {
			return;
		}
		$entries = scandir( $dir );
		foreach ( is_array( $entries ) ? $entries : array() as $name ) {
			if ( self::generated( $name ) ) {
				wp_delete_file_from_directory( $dir . '/' . $name, $dir );
			}
		}
	}

	private static function generated( string $name ): bool {
		return 1 === preg_match( '/-hypertyr-(?:big|small)-[0-9a-f-]{36}\.[a-z0-9]+\z/i', $name );
	}

	// Previously published URLs must stop working before the background render catches up.
	public static function retire_public( bool $was_open ): void {
		if ( ! $was_open && ! get_option( self::PENDING ) ) {
			return;
		}
		update_option( self::PENDING, true, false );
		foreach ( Rights::labelled_ids() as $id ) {
			$file = get_attached_file( $id, true );
			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}
			foreach ( array_filter( DownloadRendition::paths( $id ) ) as $path ) {
				$name = basename( $path );
				if ( dirname( $path ) !== dirname( $file ) || $file === $path || ! self::generated( $name ) || is_link( $path ) ) {
					continue;
				}
				$target = self::require_storage( $id ) . '/' . $name;
				if ( is_file( $target ) || ! LocalFiles::replace( $path, $target ) || is_file( $path ) ) {
					throw new LabelError( 'download_move', esc_html__( 'WordPress could not move an existing download into private storage. A public link may still work.', 'hypertyr' ) );
				}
			}
		}
		delete_option( self::PENDING );
	}
}
