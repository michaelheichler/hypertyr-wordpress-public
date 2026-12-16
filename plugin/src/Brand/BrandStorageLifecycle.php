<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class BrandStorageLifecycle {

	public static function on_uninstall(): void {
		self::clean_current_site( purge: false );
	}

	public static function purge_site(): void {
		self::clean_current_site( purge: true );
	}

	private static function clean_current_site( bool $purge ): void {
		if ( ! function_exists( 'get_current_blog_id' ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return;
		}
		$site_id  = (int) get_current_blog_id();
		$base_dir = StoragePathPolicy::configured_wordpress_base_dir( $site_id );
		try {
			if ( self::has_site_directory( $base_dir, $site_id ) ) {
				$store = SiteAssetStore::for_current_site( $base_dir );
				if ( $purge ) {
					$store->purge_site();
				} else {
					$store->clean_ephemeral_on_uninstall();
				}
				return;
			}
		} catch ( BrandVerificationException $error ) {
			if ( ! in_array( $error->error_code(), array( BrandVerificationException::INVALID_DESTINATION, BrandVerificationException::INTEGRITY_FAILED ), true ) ) {
				throw $error;
			}
		}

		if ( ! self::has_state_row() ) {
			return;
		}
		if ( $purge ) {
			self::delete_option_under_lock( $site_id );
		} else {
			self::clear_option_pins_only( $site_id );
		}
	}

	private static function has_site_directory( ?string $base_dir, int $site_id ): bool {
		if ( null === $base_dir || '' === $base_dir ) {
			return false;
		}
		$site_root = ( new StoragePathPolicy() )->site_root_path( $base_dir, $site_id );
		return file_exists( $site_root );
	}

	private static function has_state_row(): bool {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because lifecycle boundary checks inspect live option presence.
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WordPressStateStore::OPTION )
		);
		return is_string( $found );
	}

	private static function clear_option_pins_only( int $site_id ): void {
		$lock  = new WordPressSiteLock();
		$token = $lock->acquire( $site_id, SiteAssetStore::DEFAULT_LOCK_TTL );
		if ( null === $token ) {
			throw new BrandVerificationException( 'lock_contention', 'Another brand asset operation is currently active for this site.' );
		}
		try {
			$store    = new WordPressStateStore();
			$snapshot = $store->read_snapshot( $site_id );
			if ( array() !== $snapshot->state->pins() ) {
				$store->commit_under_lock( $snapshot, $snapshot->state->without_all_pins(), $token );
			}
		} catch ( BrandVerificationException $error ) {
			if ( BrandVerificationException::STATE_CORRUPT !== $error->error_code() ) {
				throw $error;
			}
		} finally {
			$lock->release( $site_id, $token );
		}
	}

	private static function delete_option_under_lock( int $site_id ): void {
		$lock  = new WordPressSiteLock();
		$token = $lock->acquire( $site_id, SiteAssetStore::DEFAULT_LOCK_TTL );
		if ( null === $token ) {
			throw new BrandVerificationException( 'lock_contention', 'Another brand asset operation is currently active for this site.' );
		}
		try {
			( new WordPressStateStore() )->delete_under_lock( $site_id, $token );
		} finally {
			$lock->release( $site_id, $token );
		}
	}
}
