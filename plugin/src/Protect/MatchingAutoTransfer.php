<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingAutoTransfer {

	/** @param array<string, mixed> $context */
	public static function before_transfer( int $attachment_id, array $context ): bool {
		$meta = MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
		if ( null === $meta ) {
			return 'auto' !== ( MatchingStore::read_opt_in_fresh( $attachment_id )['source'] ?? '' );
		}
		$ts      = is_int( $context['now'] ?? null ) ? $context['now'] : time();
		$site_id = MatchingAutoGrantStore::str( $context['site_id'] ?? '' );
		if ( ! self::matches_active_grant( $attachment_id, $meta, $context ) ) {
			self::clear_auto_attachment( $attachment_id, $meta, $ts );
			return false;
		}
		if ( ! self::reservation_fits( $site_id, $meta, $context ) ) {
			self::clear_auto_attachment( $attachment_id, $meta, $ts );
			MatchingAutoFingerprint::pause( MatchingBudget::MONTHLY_LIMIT_EXCEEDED, $ts );
			return false;
		}
		return true;
	}

	/** @param array<string, mixed> $context */
	public static function after_success( int $attachment_id, array $context ): void {
		$meta = MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
		if ( null === $meta ) {
			return;
		}
		$ts      = is_int( $context['now'] ?? null ) ? $context['now'] : time();
		$ctx_id  = MatchingAutoGrantStore::str( $context['site_id'] ?? '' );
		$site_id = '' !== $ctx_id ? $ctx_id : (string) $meta['site_id'];
		$units   = max( 1, is_int( $context['actual_cost'] ?? null ) ? $context['actual_cost'] : (int) $meta['units'] );
		MatchingBudget::commit_auto(
			$site_id,
			array(
				'reservation_id' => (string) $meta['reservation_id'],
				'units'          => $units,
				'now'            => $ts,
			)
		);
		MatchingAutoGrantStore::clear_attachment_meta( $attachment_id );
		MatchingAutoGrantStore::remove_pending( $attachment_id );
		if ( MatchingBudget::monthly_used( $site_id, $ts ) >= MatchingBudget::monthly_limit() ) {
			MatchingAutoFingerprint::pause( MatchingBudget::MONTHLY_LIMIT_EXCEEDED, $ts );
		}
	}

	public static function after_skipped( int $attachment_id, string $site_id, ?int $now = null ): void {
		$meta = MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
		if ( null === $meta ) {
			return;
		}
		$target = '' !== $site_id ? $site_id : (string) $meta['site_id'];
		MatchingBudget::release_auto( $target, (string) $meta['reservation_id'], $now ?? time() );
		MatchingAutoGrantStore::clear_attachment_meta( $attachment_id );
		MatchingAutoGrantStore::remove_pending( $attachment_id );
	}

	/** @param array<string, mixed> $context */
	public static function after_failure( int $attachment_id, array $context ): void {
		$meta = MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
		if ( null === $meta ) {
			return;
		}
		$ts      = is_int( $context['now'] ?? null ) ? $context['now'] : time();
		$ctx_id  = MatchingAutoGrantStore::str( $context['site_id'] ?? '' );
		$site_id = '' !== $ctx_id ? $ctx_id : (string) $meta['site_id'];
		$error   = $context['error'] ?? null;
		$reason  = $error instanceof MatchingError ? $error->detail : ( is_string( $error ) ? $error : 'service_failure' );
		MatchingBudget::release_auto( $site_id, (string) $meta['reservation_id'], $ts );
		MatchingAutoGrantStore::clear_attachment_meta( $attachment_id );
		MatchingAutoGrantStore::remove_pending( $attachment_id );
		MatchingAutoFingerprint::pause( $reason, $ts );
	}

	/**
	 * @param array<string, int|string> $meta
	 * @param array<string, mixed>      $context
	 */
	private static function reservation_fits( string $site_id, array $meta, array $context ): bool {
		$ts    = is_int( $context['now'] ?? null ) ? $context['now'] : time();
		$units = max( 1, is_int( $context['unit_cost'] ?? null ) ? $context['unit_cost'] : (int) $meta['units'] );
		return MatchingBudgetLedger::sync_reservation(
			$site_id,
			array(
				'reservation_id' => (string) $meta['reservation_id'],
				'units'          => $units,
				'limit'          => MatchingBudget::monthly_limit(),
				'now'            => $ts,
			)
		);
	}

	/**
	 * @param array<string, int|string> $meta
	 * @param array<string, mixed>      $context
	 */
	private static function matches_active_grant( int $attachment_id, array $meta, array $context ): bool {
		$site_id   = MatchingAutoGrantStore::str( $context['site_id'] ?? '' );
		$file_hash = MatchingAutoGrantStore::str( $context['file_hash'] ?? '' );
		$actor_id  = MatchingAutoGrantStore::num( $context['actor_id'] ?? 0 );
		if ( '' === $site_id || '' === $file_hash || $actor_id <= 0 || ! MatchingAutoFingerprint::is_active( $site_id ) ) {
			return false;
		}
		$grant      = MatchingAutoGrantStore::read_grant();
		$generation = null !== $grant ? MatchingAutoGrantStore::str( $grant['generation'] ?? '' ) : '';
		if ( '' === $generation ) {
			return false;
		}
		return (string) $meta['site_id'] === $site_id
			&& hash_equals( $generation, (string) $meta['generation'] )
			&& (int) $meta['actor_id'] === $actor_id
			&& hash_equals( (string) $meta['file_hash'], $file_hash )
			&& user_can( $actor_id, 'upload_files' )
			&& user_can( $actor_id, 'edit_post', $attachment_id );
	}

	/** @param array<string, int|string> $meta */
	private static function clear_auto_attachment( int $attachment_id, array $meta, int $now ): void {
		MatchingBudget::release_auto( (string) $meta['site_id'], (string) $meta['reservation_id'], $now );
		MatchingAutoGrantStore::clear_attachment_meta( $attachment_id );
		MatchingAutoGrantStore::remove_pending( $attachment_id );
		MatchingAutoGrantStore::cancel_matching_auto_opt_in( $attachment_id, (string) $meta['grant_id'] );
	}
}
