<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingBudgetStore {

	public const LEDGER_OPTION  = 'hypertyr_matching_budget_ledger';
	public const SCHEMA_VERSION = 1;
	public const LOCK_KEY       = 'matching_budget';
	public const LOCK_NAME      = 'hypertyr_lock_matching_budget_0';
	public const LOCK_LEASE     = 15;

	public static function month_key( ?int $now = null ): string {
		return gmdate( 'Y-m', $now ?? time() );
	}

	public static function with_lock( callable $action, mixed $fallback ): mixed {
		if ( ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return defined( 'ABSPATH' ) ? $fallback : $action();
		}
		$token = self::claim_lock();
		if ( null === $token ) {
			return $fallback;
		}
		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::LEDGER_OPTION, 'options' );
			}
			return $action();
		} finally {
			self::release_lock( $token );
		}
	}

	/** @return array<string, mixed> */
	public static function read(): array {
		$raw = get_option( self::LEDGER_OPTION, array() );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) || ! is_array( $raw['sites'] ?? null ) ) {
			return array(
				'version' => self::SCHEMA_VERSION,
				'sites'   => array(),
			);
		}
		return $raw;
	}

	/**
	 * @param array<string, mixed> $ledger
	 * @return array<string, mixed>
	 */
	public static function site_entry( array $ledger, string $site_id, int $now ): array {
		$month = self::month_key( $now );
		$sites = is_array( $ledger['sites'] ?? null ) ? $ledger['sites'] : array();
		$raw   = '' !== $site_id && is_array( $sites[ $site_id ] ?? null ) ? $sites[ $site_id ] : null;
		if ( null === $raw || ( $raw['month'] ?? '' ) !== $month ) {
			return array(
				'month'         => $month,
				'used'          => 0,
				'committed_ops' => array(),
				'reserved'      => array(),
			);
		}
		return array(
			'month'         => $month,
			'used'          => max( 0, is_int( $raw['used'] ?? null ) ? $raw['used'] : 0 ),
			'committed_ops' => self::clean_committed_ops( $raw['committed_ops'] ?? array() ),
			'reserved'      => self::clean_reserved( $raw['reserved'] ?? array(), $now ),
		);
	}

	/**
	 * @param array<string, mixed> $ledger
	 * @param array<string, mixed> $entry
	 */
	public static function write_site_entry( array $ledger, string $site_id, array $entry ): bool {
		$sites             = is_array( $ledger['sites'] ?? null ) ? $ledger['sites'] : array();
		$sites[ $site_id ] = $entry;
		$payload           = array(
			'version' => self::SCHEMA_VERSION,
			'sites'   => $sites,
		);
		return $payload === $ledger || (bool) update_option( self::LEDGER_OPTION, $payload, false );
	}

	/** @param array<string, mixed> $entry */
	public static function entry_used( array $entry ): int {
		return max( 0, is_int( $entry['used'] ?? null ) ? $entry['used'] : 0 );
	}

	/**
	 * @param array<string, mixed> $entry
	 * @return array<string, int>
	 */
	public static function entry_committed( array $entry ): array {
		return self::clean_committed_ops( $entry['committed_ops'] ?? array() );
	}

	/**
	 * @param array<string, mixed> $entry
	 * @return array<string, array<string, int>>
	 */
	public static function entry_reserved( array $entry ): array {
		$raw = $entry['reserved'] ?? null;
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $reservation_id => $item ) {
			if ( is_string( $reservation_id ) && '' !== $reservation_id && is_array( $item ) ) {
				$clean[ $reservation_id ] = array(
					'units'         => max( 0, MatchingAutoGrantStore::num( $item['units'] ?? 0 ) ),
					'attachment_id' => max( 0, MatchingAutoGrantStore::num( $item['attachment_id'] ?? 0 ) ),
					'reserved_at'   => max( 0, MatchingAutoGrantStore::num( $item['reserved_at'] ?? 0 ) ),
					'expires_at'    => max( 0, MatchingAutoGrantStore::num( $item['expires_at'] ?? 0 ) ),
				);
			}
		}
		return $clean;
	}

	/** @param array<string, array<string, int>> $reserved */
	public static function sum_reserved( array $reserved, ?string $exclude_id = null ): int {
		$total = 0;
		foreach ( $reserved as $reservation_id => $item ) {
			if ( null !== $exclude_id && $reservation_id === $exclude_id ) {
				continue;
			}
			$total += max( 0, (int) ( $item['units'] ?? 0 ) );
		}
		return $total;
	}

	// Because INSERT IGNORE and value-matched DELETE let one worker hold the ledger lock.
	private static function claim_lock(): ?string {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return null;
		}
		$token = time() . ':' . MatchingStore::generate_uuid_v4();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because atomic lock rows bypass option caching.
		$created = $wpdb->query(
			(string) $wpdb->prepare( "INSERT IGNORE INTO %i ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'off' )", $wpdb->options, self::LOCK_NAME, $token )
		);
		if ( $created ) {
			return $token;
		}
		$held  = self::held_lock();
		$since = (int) $held;
		if ( 0 === $since || $since > time() - self::LOCK_LEASE ) {
			return null;
		}
		return self::delete_lock( $held ) ? self::claim_lock() : null;
	}

	private static function release_lock( string $token ): void {
		self::delete_lock( $token );
	}

	private static function held_lock(): string {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because stale-lock checks read live database state.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_NAME ) );
		return is_string( $value ) ? $value : '';
	}

	private static function delete_lock( string $token ): bool {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because value-matched release prevents freeing another owner.
		$deleted = (bool) $wpdb->query(
			(string) $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_NAME, $token )
		);
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::LOCK_NAME, 'options' );
		}
		return $deleted;
	}

	/** @return array<string, int> */
	private static function clean_committed_ops( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $op_id => $units ) {
			if ( is_string( $op_id ) && '' !== $op_id && is_int( $units ) && $units > 0 ) {
				$clean[ $op_id ] = $units;
			}
		}
		return $clean;
	}

	/** @return array<string, array<string, int>> */
	private static function clean_reserved( mixed $raw, int $now ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $reservation_id => $item ) {
			if ( ! is_string( $reservation_id ) || '' === $reservation_id || ! is_array( $item ) ) {
				continue;
			}
			$units      = is_int( $item['units'] ?? null ) ? $item['units'] : 0;
			$reserved   = is_int( $item['reserved_at'] ?? null ) ? $item['reserved_at'] : 0;
			$expires    = is_int( $item['expires_at'] ?? null ) ? $item['expires_at'] : 0;
			$attachment = is_int( $item['attachment_id'] ?? null ) ? $item['attachment_id'] : 0;
			$effective  = min( $expires, $reserved + MatchingStore::OPT_IN_TTL );
			if ( $units > 0 && $reserved > 0 && $effective > $now ) {
				$clean[ $reservation_id ] = array(
					'units'         => $units,
					'attachment_id' => $attachment,
					'reserved_at'   => $reserved,
					'expires_at'    => $effective,
				);
			}
		}
		return $clean;
	}
}
