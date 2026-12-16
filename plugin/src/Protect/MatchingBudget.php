<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Support\Settings;

final class MatchingBudget {

	public const MIN_BATCH_LIMIT         = 1;
	public const DEFAULT_BATCH_LIMIT     = 25;
	public const MAX_BATCH_LIMIT         = 100;
	public const DEFAULT_MONTHLY_LIMIT   = 0;
	public const MAX_MONTHLY_LIMIT       = 100000;
	public const LEDGER_OPTION           = MatchingBudgetLedger::LEDGER_OPTION;
	public const BATCH_LIMIT_EXCEEDED    = MatchingError::BATCH_LIMIT_EXCEEDED;
	public const MONTHLY_LIMIT_EXCEEDED  = 'monthly_limit_exceeded';
	public const AUTO_FINGERPRINT_PAUSED = 'auto_fingerprint_paused';

	public static function clamp_batch_limit( int $value ): int {
		return max( self::MIN_BATCH_LIMIT, min( self::MAX_BATCH_LIMIT, $value ) );
	}

	public static function clamp_monthly_limit( int $value ): int {
		return max( 0, min( self::MAX_MONTHLY_LIMIT, $value ) );
	}

	public static function batch_limit(): int {
		$raw = Settings::get( 'matching_batch_limit' );
		if ( ! is_int( $raw ) && ! is_numeric( $raw ) ) {
			return self::DEFAULT_BATCH_LIMIT;
		}
		return self::clamp_batch_limit( (int) $raw );
	}

	public static function monthly_limit(): int {
		$raw = Settings::get( 'matching_monthly_limit' );
		if ( ! is_int( $raw ) && ! is_numeric( $raw ) ) {
			return self::DEFAULT_MONTHLY_LIMIT;
		}
		return self::clamp_monthly_limit( (int) $raw );
	}

	public static function month_key( ?int $now = null ): string {
		return MatchingBudgetLedger::month_key( $now );
	}

	public static function assert_batch_allowed( int $item_count, ?int $batch_limit = null ): void {
		$limit = null !== $batch_limit ? self::clamp_batch_limit( $batch_limit ) : self::batch_limit();
		if ( $item_count > $limit ) {
			$details = array(
				'batch_limit'     => $limit,
				'requested_count' => $item_count,
			);
			$error   = new MatchingError( self::BATCH_LIMIT_EXCEEDED, '', 422, 0, $details );
			throw $error;
		}
	}

	public static function monthly_used( string $site_id, ?int $now = null ): int {
		return MatchingBudgetLedger::used( $site_id, $now );
	}

	public static function monthly_reserved( string $site_id, ?int $now = null ): int {
		return MatchingBudgetLedger::reserved( $site_id, $now );
	}

	public static function monthly_remaining( string $site_id, ?int $now = null ): int {
		$limit = self::monthly_limit();
		if ( '' === $site_id || $limit <= 0 ) {
			return 0;
		}
		$spent = self::monthly_used( $site_id, $now ) + self::monthly_reserved( $site_id, $now );
		return max( 0, $limit - $spent );
	}

	public static function can_afford_monthly( string $site_id, int $units = 1, ?int $now = null ): bool {
		$limit = self::monthly_limit();
		if ( '' === $site_id || $limit <= 0 ) {
			return false;
		}
		return self::monthly_remaining( $site_id, $now ) >= max( 1, $units );
	}

	public static function assert_monthly_allowed( string $site_id, int $units = 1, ?int $now = null ): void {
		$ts     = $now ?? time();
		$needed = max( 1, $units );
		if ( self::can_afford_monthly( $site_id, $needed, $ts ) ) {
			return;
		}
		$message = __( 'The monthly allowance for automatic image fingerprinting is used up. Manual matching stays available.', 'hypertyr' );
		$error   = new MatchingError( self::MONTHLY_LIMIT_EXCEEDED, $message, 429, 0, self::monthly_error_details( $site_id, $needed, $ts ) );
		throw $error;
	}

	/** @param array<string, mixed> $request */
	public static function reserve_auto( string $site_id, array $request ): bool {
		$request['limit'] = self::monthly_limit();
		return MatchingBudgetLedger::reserve( $site_id, $request );
	}

	/** @param array<string, mixed> $request */
	public static function can_complete_reservation( string $site_id, array $request ): bool {
		$request['limit'] = self::monthly_limit();
		return MatchingBudgetLedger::can_complete( $site_id, $request );
	}

	/** @param array<string, mixed> $request */
	public static function commit_auto( string $site_id, array $request ): void {
		MatchingBudgetLedger::commit( $site_id, $request );
	}

	public static function release_auto( string $site_id, string $reservation_id, ?int $now = null ): void {
		MatchingBudgetLedger::release( $site_id, $reservation_id, $now );
	}

	public static function release_all_reservations( string $site_id, ?int $now = null ): void {
		MatchingBudgetLedger::release_all( $site_id, $now );
	}

	public static function is_auto_grant( int $attachment_id ): bool {
		return MatchingAutoFingerprint::is_auto_grant( $attachment_id );
	}

	/** @param array<string, mixed> $context */
	public static function before_indexed_transfer( int $attachment_id, array $context ): bool {
		return MatchingAutoTransfer::before_transfer( $attachment_id, $context );
	}

	public static function after_indexed_success( int $attachment_id, string $site_id, int $actual_cost = 1 ): void {
		MatchingAutoTransfer::after_success(
			$attachment_id,
			array(
				'site_id'     => $site_id,
				'actual_cost' => max( 1, $actual_cost ),
			)
		);
	}

	public static function after_indexed_skipped( int $attachment_id, string $site_id, ?int $now = null ): void {
		MatchingAutoTransfer::after_skipped( $attachment_id, $site_id, $now );
	}

	public static function after_indexed_failure( int $attachment_id, string $site_id, MatchingError $error ): void {
		MatchingAutoTransfer::after_failure(
			$attachment_id,
			array(
				'site_id' => $site_id,
				'error'   => $error,
			)
		);
	}

	/** @return array<string, mixed> */
	public static function evaluate_batch( string $site_id, int $batch_items, ?int $now = null ): array {
		$ts    = $now ?? time();
		$limit = self::batch_limit();
		return array(
			'batch_limit'        => $limit,
			'requested_count'    => $batch_items,
			'within_batch_limit' => $batch_items <= $limit,
			'monthly_limit'      => self::monthly_limit(),
			'monthly_remaining'  => self::monthly_remaining( $site_id, $ts ),
			'month'              => self::month_key( $ts ),
		);
	}

	/** @return array<string, mixed> */
	public static function summary( string $site_id = '', ?int $now = null ): array {
		$ts = $now ?? time();
		return array(
			'batch_limit'       => self::batch_limit(),
			'max_batch_limit'   => self::MAX_BATCH_LIMIT,
			'monthly_limit'     => self::monthly_limit(),
			'max_monthly_limit' => self::MAX_MONTHLY_LIMIT,
			'month'             => self::month_key( $ts ),
			'monthly_used'      => self::monthly_used( $site_id, $ts ),
			'monthly_reserved'  => self::monthly_reserved( $site_id, $ts ),
			'monthly_remaining' => self::monthly_remaining( $site_id, $ts ),
			'auto_fingerprint'  => MatchingAutoFingerprint::status( $site_id, $ts ),
		);
	}

	/** @return array<string, int|string> */
	private static function monthly_error_details( string $site_id, int $needed, int $ts ): array {
		return array(
			'month'             => self::month_key( $ts ),
			'monthly_limit'     => self::monthly_limit(),
			'monthly_used'      => self::monthly_used( $site_id, $ts ),
			'monthly_reserved'  => self::monthly_reserved( $site_id, $ts ),
			'monthly_remaining' => self::monthly_remaining( $site_id, $ts ),
			'requested_units'   => $needed,
		);
	}
}
