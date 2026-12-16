<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingBudgetLedger {

	public const LEDGER_OPTION      = MatchingBudgetStore::LEDGER_OPTION;
	public const SCHEMA_VERSION     = MatchingBudgetStore::SCHEMA_VERSION;
	public const LOCK_KEY           = MatchingBudgetStore::LOCK_KEY;
	public const LOCK_LEASE         = MatchingBudgetStore::LOCK_LEASE;
	private const MAX_COMMITTED_OPS = 256;

	public static function month_key( ?int $now = null ): string {
		return MatchingBudgetStore::month_key( $now );
	}

	public static function used( string $site_id, ?int $now = null ): int {
		$entry = MatchingBudgetStore::site_entry( MatchingBudgetStore::read(), $site_id, $now ?? time() );
		return MatchingBudgetStore::entry_used( $entry );
	}

	public static function reserved( string $site_id, ?int $now = null ): int {
		$entry = MatchingBudgetStore::site_entry( MatchingBudgetStore::read(), $site_id, $now ?? time() );
		return MatchingBudgetStore::sum_reserved( MatchingBudgetStore::entry_reserved( $entry ) );
	}

	/** @param array<string, mixed> $request */
	public static function reserve( string $site_id, array $request ): bool {
		return (bool) MatchingBudgetStore::with_lock( static fn (): bool => self::reserve_locked( $site_id, $request ), false );
	}

	/** @param array<string, mixed> $request */
	public static function can_complete( string $site_id, array $request ): bool {
		return self::check_or_sync( $site_id, $request, false );
	}

	/** @param array<string, mixed> $request */
	public static function sync_reservation( string $site_id, array $request ): bool {
		return (bool) MatchingBudgetStore::with_lock( static fn (): bool => self::check_or_sync( $site_id, $request, true ), false );
	}

	/** @param array<string, mixed> $request */
	public static function commit( string $site_id, array $request ): void {
		MatchingBudgetStore::with_lock(
			static function () use ( $site_id, $request ): bool {
				self::commit_locked( $site_id, $request );
				return true;
			},
			false
		);
	}

	public static function release( string $site_id, string $reservation_id, ?int $now = null ): void {
		MatchingBudgetStore::with_lock(
			static function () use ( $site_id, $reservation_id, $now ): bool {
				self::release_locked( $site_id, $reservation_id, $now ?? time() );
				return true;
			},
			false
		);
	}

	public static function release_all( string $site_id, ?int $now = null ): void {
		MatchingBudgetStore::with_lock(
			static function () use ( $site_id, $now ): bool {
				self::release_all_locked( $site_id, $now ?? time() );
				return true;
			},
			false
		);
	}

	/** @param array<string, mixed> $request */
	private static function reserve_locked( string $site_id, array $request ): bool {
		$ts             = is_int( $request['now'] ?? null ) ? $request['now'] : time();
		$limit          = max( 0, MatchingAutoGrantStore::num( $request['limit'] ?? 0 ) );
		$units          = max( 1, MatchingAutoGrantStore::num( $request['units'] ?? 1, 1 ) );
		$reservation_id = MatchingAutoGrantStore::str( $request['reservation_id'] ?? '' );
		$attachment_id  = MatchingAutoGrantStore::num( $request['attachment_id'] ?? 0 );
		if ( '' === $site_id || '' === $reservation_id || $attachment_id <= 0 || $limit <= 0 ) {
			return false;
		}
		$ledger   = MatchingBudgetStore::read();
		$entry    = MatchingBudgetStore::site_entry( $ledger, $site_id, $ts );
		$reserved = MatchingBudgetStore::entry_reserved( $entry );
		if ( isset( MatchingBudgetStore::entry_committed( $entry )[ $reservation_id ] ) ) {
			return false;
		}
		if ( isset( $reserved[ $reservation_id ] ) ) {
			return true;
		}
		if ( ( MatchingBudgetStore::entry_used( $entry ) + MatchingBudgetStore::sum_reserved( $reserved ) + $units ) > $limit ) {
			return false;
		}
		$entry['reserved'] = self::append_reservation( $reserved, $reservation_id, $request + array( 'now' => $ts ) );
		return MatchingBudgetStore::write_site_entry( $ledger, $site_id, $entry );
	}

	/** @param array<string, mixed> $request */
	private static function commit_locked( string $site_id, array $request ): void {
		$ts             = is_int( $request['now'] ?? null ) ? $request['now'] : time();
		$units          = max( 1, MatchingAutoGrantStore::num( $request['units'] ?? 1, 1 ) );
		$reservation_id = MatchingAutoGrantStore::str( $request['reservation_id'] ?? '' );
		if ( '' === $site_id || '' === $reservation_id ) {
			return;
		}
		$ledger    = MatchingBudgetStore::read();
		$entry     = MatchingBudgetStore::site_entry( $ledger, $site_id, $ts );
		$committed = MatchingBudgetStore::entry_committed( $entry );
		if ( isset( $committed[ $reservation_id ] ) ) {
			return;
		}
		$reserved = MatchingBudgetStore::entry_reserved( $entry );
		unset( $reserved[ $reservation_id ] );
		$committed[ $reservation_id ] = $units;
		if ( count( $committed ) > self::MAX_COMMITTED_OPS ) {
			$committed = array_slice( $committed, -self::MAX_COMMITTED_OPS, null, true );
		}
		$entry['used']          = MatchingBudgetStore::entry_used( $entry ) + $units;
		$entry['committed_ops'] = $committed;
		$entry['reserved']      = $reserved;
		MatchingBudgetStore::write_site_entry( $ledger, $site_id, $entry );
	}

	private static function release_locked( string $site_id, string $reservation_id, int $ts ): void {
		if ( '' === $site_id || '' === $reservation_id ) {
			return;
		}
		$ledger   = MatchingBudgetStore::read();
		$entry    = MatchingBudgetStore::site_entry( $ledger, $site_id, $ts );
		$reserved = MatchingBudgetStore::entry_reserved( $entry );
		if ( ! isset( $reserved[ $reservation_id ] ) ) {
			return;
		}
		unset( $reserved[ $reservation_id ] );
		$entry['reserved'] = $reserved;
		MatchingBudgetStore::write_site_entry( $ledger, $site_id, $entry );
	}

	private static function release_all_locked( string $site_id, int $ts ): void {
		if ( '' === $site_id ) {
			return;
		}
		$ledger = MatchingBudgetStore::read();
		$entry  = MatchingBudgetStore::site_entry( $ledger, $site_id, $ts );
		if ( array() === MatchingBudgetStore::entry_reserved( $entry ) ) {
			return;
		}
		$entry['reserved'] = array();
		MatchingBudgetStore::write_site_entry( $ledger, $site_id, $entry );
	}

	/**
	 * @param array<string, array<string, int>> $reserved
	 * @param array<string, mixed>              $request
	 * @return array<string, array<string, int>>
	 */
	private static function append_reservation( array $reserved, string $reservation_id, array $request ): array {
		$ts                          = MatchingAutoGrantStore::num( $request['now'] ?? time(), time() );
		$reserved[ $reservation_id ] = array(
			'units'         => max( 1, MatchingAutoGrantStore::num( $request['units'] ?? 1, 1 ) ),
			'attachment_id' => max( 0, MatchingAutoGrantStore::num( $request['attachment_id'] ?? 0 ) ),
			'reserved_at'   => $ts,
			'expires_at'    => $ts + MatchingStore::OPT_IN_TTL,
		);
		return $reserved;
	}

	/** @param array<string, mixed> $request */
	private static function check_or_sync( string $site_id, array $request, bool $persist ): bool {
		$ts             = is_int( $request['now'] ?? null ) ? $request['now'] : time();
		$limit          = max( 0, MatchingAutoGrantStore::num( $request['limit'] ?? 0 ) );
		$units          = max( 1, MatchingAutoGrantStore::num( $request['units'] ?? 1, 1 ) );
		$reservation_id = MatchingAutoGrantStore::str( $request['reservation_id'] ?? '' );
		if ( '' === $site_id || '' === $reservation_id || $limit <= 0 ) {
			return false;
		}
		$ledger    = MatchingBudgetStore::read();
		$entry     = MatchingBudgetStore::site_entry( $ledger, $site_id, $ts );
		$committed = MatchingBudgetStore::entry_committed( $entry );
		$reserved  = MatchingBudgetStore::entry_reserved( $entry );
		if ( isset( $committed[ $reservation_id ] ) || ! isset( $reserved[ $reservation_id ] ) ) {
			return false;
		}
		if ( ( MatchingBudgetStore::entry_used( $entry ) + MatchingBudgetStore::sum_reserved( $reserved, $reservation_id ) + $units ) > $limit ) {
			return false;
		}
		if ( $persist && $reserved[ $reservation_id ]['units'] !== $units ) {
			$reserved[ $reservation_id ]['units'] = $units;
			$entry['reserved']                    = $reserved;
			return MatchingBudgetStore::write_site_entry( $ledger, $site_id, $entry );
		}
		return true;
	}
}
