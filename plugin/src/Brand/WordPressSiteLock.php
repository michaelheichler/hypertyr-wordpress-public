<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class WordPressSiteLock implements SiteLock {

	public const LOCK_NAME      = 'hypertyr_lock_brand_assets';
	private const TOKEN_PATTERN = '/\A([1-9][0-9]*):([1-9][0-9]*):[0-9a-f]{32}\z/';

	private readonly \Closure $clock;

	/**
	 * @param (\Closure(): int)|null $clock
	 */
	public function __construct(
		?\Closure $clock = null
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	// Because INSERT IGNORE and value-matched DELETE ensure one administrator mutates a site at a time.
	public function acquire( int $site_id, int $ttl_seconds ): ?string {
		self::assert_current_site( $site_id );
		$wpdb       = self::require_wpdb();
		$now        = ( $this->clock )();
		$expires_at = $now + max( 1, $ttl_seconds );
		$token      = self::make_token( $expires_at, $site_id );
		if ( $this->try_insert( $wpdb, $token ) ) {
			return $token;
		}
		$held = $this->read_held( $wpdb );
		if ( null === $held ) {
			$retry_token = self::make_token( $expires_at, $site_id );
			return $this->try_insert( $wpdb, $retry_token ) ? $retry_token : null;
		}
		if ( self::is_valid_active_token( $held, $site_id, $now ) ) {
			return null;
		}
		if ( ! $this->delete_matching( $wpdb, $held ) ) {
			return null;
		}
		$retry_token = self::make_token( $expires_at, $site_id );
		return $this->try_insert( $wpdb, $retry_token ) ? $retry_token : null;
	}

	public function is_held_by( int $site_id, string $token ): bool {
		self::assert_current_site( $site_id );
		$wpdb = self::require_wpdb();
		if ( ! self::is_valid_active_token( $token, $site_id, ( $this->clock )() ) ) {
			return false;
		}
		$held = $this->read_held( $wpdb );
		return null !== $held && hash_equals( $held, $token );
	}

	public function release( int $site_id, string $token ): void {
		self::assert_current_site( $site_id );
		$wpdb = self::require_wpdb();
		if ( ! self::token_matches_site( $token, $site_id ) ) {
			return;
		}
		$this->delete_matching( $wpdb, $token );
	}

	public static function is_valid_active_token( string $token, int $site_id, int $now ): bool {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token, $matches ) ) {
			return false;
		}
		return (int) $matches[2] === $site_id && (int) $matches[1] > $now;
	}

	public static function assert_current_site( int $site_id ): void {
		if ( $site_id < 1 || ! function_exists( 'get_current_blog_id' ) || (int) get_current_blog_id() !== $site_id ) {
			throw new BrandVerificationException( 'site_mismatch', 'Brand operation does not match the active WordPress site.' );
		}
	}

	public static function flush_option_caches( string $option_name ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		wp_cache_delete( $option_name, 'options' );
		if ( ! function_exists( 'wp_cache_get' ) || ! function_exists( 'wp_cache_set' ) ) {
			return;
		}
		foreach ( array( 'notoptions', 'alloptions' ) as $bucket ) {
			$cached = wp_cache_get( $bucket, 'options' );
			if ( is_array( $cached ) && array_key_exists( $option_name, $cached ) ) {
				unset( $cached[ $option_name ] );
				wp_cache_set( $bucket, $cached, 'options' );
			}
		}
	}

	private static function require_wpdb(): \wpdb {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new BrandVerificationException( 'lock_contention', 'WordPress database connection is unavailable for site brand locking.' );
		}
		return $wpdb;
	}

	private static function make_token( int $expires_at, int $site_id ): string {
		return sprintf( '%d:%d:%s', $expires_at, $site_id, bin2hex( random_bytes( 16 ) ) );
	}

	private function try_insert( \wpdb $wpdb, string $token ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because atomic lock inserts must bypass option caching.
		$inserted = (bool) $wpdb->query(
			(string) $wpdb->prepare( "INSERT IGNORE INTO %i ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'off' )", $wpdb->options, self::LOCK_NAME, $token )
		);
		if ( $inserted ) {
			self::flush_option_caches( self::LOCK_NAME );
		}
		return $inserted;
	}

	private function read_held( \wpdb $wpdb ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because get_row distinguishes absent lock rows from empty option values.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $wpdb->options, self::LOCK_NAME ),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! array_key_exists( 'option_value', $row ) ) {
			return null;
		}
		return is_string( $row['option_value'] ) ? $row['option_value'] : '';
	}

	private function delete_matching( \wpdb $wpdb, string $token ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because value-matched release avoids freeing another owner.
		$deleted = (bool) $wpdb->query(
			(string) $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_NAME, $token )
		);
		self::flush_option_caches( self::LOCK_NAME );
		return $deleted;
	}

	private static function token_matches_site( string $token, int $site_id ): bool {
		return 1 === preg_match( self::TOKEN_PATTERN, $token, $matches ) && (int) $matches[2] === $site_id;
	}
}
