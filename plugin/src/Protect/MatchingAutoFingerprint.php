<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Support\Settings;

final class MatchingAutoFingerprint {

	public const GRANT_OPTION = MatchingAutoGrantStore::GRANT_OPTION;
	public const AUTO_META    = MatchingAutoGrantStore::AUTO_META;

	public static function register(): void {
		MatchingAutoHooks::register();
	}

	public static function is_auto_grant( int $attachment_id ): bool {
		return null !== MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
	}

	public static function authorize( int $actor_user_id, ?int $now = null ): bool {
		$ts = $now ?? time();
		if ( ! self::can_authorize( $actor_user_id ) ) {
			self::revoke( 'authorization_requirements_unmet', $ts );
			return false;
		}
		$account      = Connection::effective_account();
		$summary      = Connection::summary();
		$connected_at = is_int( $summary['connected_at'] ?? null ) ? $summary['connected_at'] : 0;
		MatchingAutoGrantStore::cancel_pending_attachments( MatchingAutoGrantStore::pending_ids( MatchingAutoGrantStore::read_grant() ) );
		return MatchingAutoGrantStore::write_grant(
			array(
				'active'        => true,
				'site_id'       => $account->site_id,
				'connected_at'  => $connected_at,
				'granted_by'    => $actor_user_id,
				'granted_at'    => $ts,
				'generation'    => MatchingStore::generate_uuid_v4(),
				'paused_reason' => null,
				'paused_at'     => 0,
				'pending_ids'   => array(),
			)
		);
	}

	public static function revoke( string $reason = 'revoked', ?int $now = null ): void {
		$ts          = $now ?? time();
		$clean_code  = sanitize_key( $reason );
		$paused_code = '' !== $clean_code ? $clean_code : 'revoked';
		$prior       = MatchingAutoGrantStore::read_grant();
		if ( null === $prior && ! (bool) Settings::get( 'matching_auto_fingerprint' ) && 'authorization_requirements_unmet' !== $paused_code ) {
			return;
		}
		$prior_site  = is_array( $prior ) ? MatchingAutoGrantStore::str( $prior['site_id'] ?? '' ) : '';
		$pending_ids = MatchingAutoGrantStore::pending_ids( $prior );
		MatchingAutoGrantStore::write_grant( self::revoked_record( $prior, $paused_code, $ts ) );
		MatchingAutoGrantStore::cancel_pending_attachments( $pending_ids );
		self::release_site_reservations( $prior_site, $ts );
		MatchingAutoGrantStore::disable_setting_flag();
	}

	public static function pause( string $reason, ?int $now = null ): void {
		self::revoke( $reason, $now );
	}

	public static function is_active( ?string $site_id = null ): bool {
		if ( ! (bool) Settings::get( 'matching_auto_fingerprint' ) || MatchingBudget::monthly_limit() <= 0 || ! Connection::is_usable() ) {
			return false;
		}
		$account = Connection::effective_account();
		if ( ! $account->can_match() || '' === $account->site_id ) {
			return false;
		}
		if ( null !== $site_id && '' !== $site_id && $account->site_id !== $site_id ) {
			return false;
		}
		return self::grant_matches_connection( MatchingAutoGrantStore::read_grant(), $account->site_id );
	}

	/** @return array<string, mixed> */
	public static function status( string $site_id = '', ?int $now = null ): array {
		$grant  = MatchingAutoGrantStore::read_grant();
		$target = '' !== $site_id ? $site_id : ( Connection::is_usable() ? Connection::effective_account()->site_id : '' );
		return array(
			'enabled'       => (bool) Settings::get( 'matching_auto_fingerprint' ),
			'active'        => self::is_active( '' !== $target ? $target : null ),
			'paused'        => null !== $grant && null !== $grant['paused_reason'],
			'paused_reason' => $grant['paused_reason'] ?? null,
			'paused_at'     => is_array( $grant ) ? MatchingAutoGrantStore::num( $grant['paused_at'] ?? 0 ) : 0,
			'site_id'       => is_array( $grant ) ? MatchingAutoGrantStore::str( $grant['site_id'] ?? '' ) : '',
			'granted_by'    => is_array( $grant ) ? MatchingAutoGrantStore::num( $grant['granted_by'] ?? 0 ) : 0,
			'granted_at'    => is_array( $grant ) ? MatchingAutoGrantStore::num( $grant['granted_at'] ?? 0 ) : 0,
			'pending_count' => count( MatchingAutoGrantStore::pending_ids( $grant ) ),
			'month'         => MatchingBudget::month_key( $now ),
		);
	}

	/** @param array<string, mixed> $context */
	public static function enqueue_future_upload( int $attachment_id, array $context = array() ): bool {
		$ts = is_int( $context['now'] ?? null ) ? $context['now'] : time();
		if ( ! self::is_active() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		$grant    = MatchingAutoGrantStore::read_grant();
		$actor_id = is_int( $context['actor_id'] ?? null )
			? $context['actor_id']
			: ( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( null === $grant || ! self::can_actor_upload( $attachment_id, $actor_id, $grant ) ) {
			return false;
		}
		$site_id = MatchingAutoGrantStore::str( $grant['site_id'] ?? '' );
		$binding = self::eligible_upload_binding( $attachment_id, $site_id, $grant );
		if ( null === $binding ) {
			return false;
		}
		return self::reserve_and_queue(
			$attachment_id,
			array(
				'grant'    => $grant,
				'site_id'  => $site_id,
				'actor_id' => $actor_id,
				'hash'     => $binding['hash'],
				'now'      => $ts,
			)
		);
	}

	/** @param array<string, mixed> $job */
	private static function reserve_and_queue( int $attachment_id, array $job ): bool {
		$site_id        = MatchingAutoGrantStore::str( $job['site_id'] ?? '' );
		$ts             = MatchingAutoGrantStore::num( $job['now'] ?? time(), time() );
		$cached_quota   = MatchingQuota::cache_read( $site_id );
		$units          = max( 1, null !== $cached_quota ? $cached_quota->fingerprint_cost : 1 );
		$reservation_id = MatchingStore::generate_uuid_v4();
		$reserved       = MatchingBudget::reserve_auto(
			$site_id,
			array(
				'reservation_id' => $reservation_id,
				'attachment_id'  => $attachment_id,
				'units'          => $units,
				'now'            => $ts,
			)
		);
		if ( ! $reserved ) {
			self::pause( MatchingBudget::MONTHLY_LIMIT_EXCEEDED, $ts );
			return false;
		}
		$job['reservation_id'] = $reservation_id;
		$job['units']          = $units;
		$job['grant_id']       = MatchingStore::generate_uuid_v4();
		return self::persist_queued_job( $attachment_id, $job );
	}

	/** @param array<string, mixed> $job */
	private static function persist_queued_job( int $attachment_id, array $job ): bool {
		$meta     = self::build_attachment_meta( $job );
		$grant_id = (string) $meta['grant_id'];
		try {
			if ( self::grant_and_queue( $attachment_id, $meta ) ) {
				return true;
			}
		} catch ( \Throwable ) {
			self::unwind_failed_queue( $attachment_id, $grant_id, $meta );
			return false;
		}
		self::unwind_failed_queue( $attachment_id, $grant_id, $meta );
		return false;
	}

	/** @param array<string, int|string> $meta */
	private static function grant_and_queue( int $attachment_id, array $meta ): bool {
		MatchingAutoGrantStore::save_attachment_meta( $attachment_id, $meta );
		if ( ! MatchingAutoGrantStore::add_pending( $attachment_id ) ) {
			return false;
		}
		MatchingStore::grant_opt_in(
			$attachment_id,
			array(
				'grant_id'      => (string) $meta['grant_id'],
				'site_id'       => (string) $meta['site_id'],
				'file_hash'     => (string) $meta['file_hash'],
				'user_id'       => (int) $meta['actor_id'],
				'force_refresh' => false,
				'source'        => 'auto',
			)
		);
		return Jobs::queue_index_hashes( $attachment_id );
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array<string, int|string>
	 */
	private static function build_attachment_meta( array $job ): array {
		$grant = is_array( $job['grant'] ?? null ) ? $job['grant'] : array();
		return array(
			'site_id'        => MatchingAutoGrantStore::str( $job['site_id'] ?? '' ),
			'generation'     => MatchingAutoGrantStore::str( $grant['generation'] ?? '' ),
			'grant_id'       => MatchingAutoGrantStore::str( $job['grant_id'] ?? '' ),
			'granted_by'     => MatchingAutoGrantStore::num( $grant['granted_by'] ?? 0 ),
			'actor_id'       => MatchingAutoGrantStore::num( $job['actor_id'] ?? 0 ),
			'file_hash'      => MatchingAutoGrantStore::str( $job['hash'] ?? '' ),
			'reservation_id' => MatchingAutoGrantStore::str( $job['reservation_id'] ?? '' ),
			'units'          => MatchingAutoGrantStore::num( $job['units'] ?? 1, 1 ),
			'queued_at'      => MatchingAutoGrantStore::num( $job['now'] ?? time(), time() ),
		);
	}

	/** @param array<string, int|string> $meta */
	private static function unwind_failed_queue( int $attachment_id, string $grant_id, array $meta ): void {
		MatchingAutoGrantStore::clear_attachment_meta( $attachment_id );
		MatchingAutoGrantStore::cancel_matching_auto_opt_in( $attachment_id, $grant_id );
		MatchingAutoGrantStore::remove_pending( $attachment_id );
		MatchingBudget::release_auto( (string) $meta['site_id'], (string) $meta['reservation_id'], (int) $meta['queued_at'] );
	}

	/**
	 * @param array<string, mixed>|null $prior
	 * @return array<string, mixed>
	 */
	private static function revoked_record( ?array $prior, string $paused_code, int $ts ): array {
		return array(
			'active'        => false,
			'site_id'       => is_array( $prior ) ? MatchingAutoGrantStore::str( $prior['site_id'] ?? '' ) : '',
			'connected_at'  => is_array( $prior ) ? MatchingAutoGrantStore::num( $prior['connected_at'] ?? 0 ) : 0,
			'granted_by'    => is_array( $prior ) ? MatchingAutoGrantStore::num( $prior['granted_by'] ?? 0 ) : 0,
			'granted_at'    => is_array( $prior ) ? MatchingAutoGrantStore::num( $prior['granted_at'] ?? 0 ) : 0,
			'generation'    => '',
			'paused_reason' => $paused_code,
			'paused_at'     => $ts,
			'pending_ids'   => array(),
		);
	}

	private static function release_site_reservations( string $prior_site, int $ts ): void {
		if ( '' !== $prior_site ) {
			MatchingBudget::release_all_reservations( $prior_site, $ts );
		}
		$active_site = Connection::is_usable() ? Connection::effective_account()->site_id : '';
		if ( '' !== $active_site && $active_site !== $prior_site ) {
			MatchingBudget::release_all_reservations( $active_site, $ts );
		}
	}

	private static function can_authorize( int $actor_user_id ): bool {
		if ( $actor_user_id <= 0 || ! user_can( $actor_user_id, 'manage_options' ) ) {
			return false;
		}
		if ( ! (bool) Settings::get( 'matching_auto_fingerprint' ) || MatchingBudget::monthly_limit() <= 0 || ! Connection::is_usable() ) {
			return false;
		}
		$account = Connection::effective_account();
		return $account->can_match() && '' !== $account->site_id;
	}

	/** @param array<string, mixed>|null $grant */
	private static function grant_matches_connection( ?array $grant, string $site_id ): bool {
		if ( null === $grant || ! $grant['active'] || null !== $grant['paused_reason'] || '' === $grant['generation'] ) {
			return false;
		}
		$connected_at = MatchingAutoGrantStore::num( Connection::summary()['connected_at'] ?? 0 );
		$granted_by   = MatchingAutoGrantStore::num( $grant['granted_by'] ?? 0 );
		return $grant['site_id'] === $site_id
			&& MatchingAutoGrantStore::num( $grant['connected_at'] ?? 0 ) === $connected_at
			&& $granted_by > 0
			&& user_can( $granted_by, 'manage_options' );
	}

	/** @param array<string, mixed> $grant */
	private static function can_actor_upload( int $attachment_id, int $actor_id, array $grant ): bool {
		if ( $actor_id <= 0 || ! user_can( $actor_id, 'upload_files' ) || ! user_can( $actor_id, 'edit_post', $attachment_id ) ) {
			return false;
		}
		if ( ImageFiles::is_regenerating( $attachment_id ) || null !== AttachmentState::label_state( $attachment_id ) ) {
			return false;
		}
		if ( 'attachment' !== get_post_type( $attachment_id ) || ! AttachmentState::is_supported_image( $attachment_id ) ) {
			return false;
		}
		$created    = function_exists( 'get_post_time' ) ? get_post_time( 'U', true, $attachment_id ) : false;
		$granted_at = MatchingAutoGrantStore::num( $grant['granted_at'] ?? 0 );
		return ! ( is_numeric( $created ) && (int) $created > 0 && (int) $created < $granted_at );
	}

	/**
	 * @param array<string, mixed> $grant
	 * @return array<string, string>|null
	 */
	private static function eligible_upload_binding( int $attachment_id, string $site_id, array $grant ): ?array {
		if ( self::is_auto_grant( $attachment_id ) || count( MatchingAutoGrantStore::pending_ids( $grant ) ) >= MatchingAutoGrantStore::MAX_PENDING_IDS ) {
			return null;
		}
		$binding = MatchingCandidates::file_binding( $attachment_id );
		if ( null === $binding ) {
			return null;
		}
		return null === MatchingStore::bound_fingerprint( $attachment_id, $site_id, $binding['hash'] ) ? $binding : null;
	}
}
