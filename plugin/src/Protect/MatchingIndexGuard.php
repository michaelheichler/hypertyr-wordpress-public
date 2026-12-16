<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Media\AttachmentState;

final class MatchingIndexGuard {

	public const DEFAULT_BATCH_LIMIT = MatchingBudget::DEFAULT_BATCH_LIMIT;
	public const MAX_SELECTION       = MatchingBudget::MAX_BATCH_LIMIT;

	public static function batch_limit(): int {
		return MatchingBudget::batch_limit();
	}

	public static function assert_batch_allowed( int $item_count ): void {
		MatchingBudget::assert_batch_allowed( $item_count );
	}

	/** @return array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool}|null */
	public static function validate_opt_in_grant( int $attachment_id ): ?array {
		$grant   = MatchingStore::read_opt_in_fresh( $attachment_id );
		$account = Connection::is_usable() ? Connection::effective_account() : Account::local();
		if ( null === $grant || ! $account->can_match() || '' === $account->site_id || $account->site_id !== $grant['site_id'] ) {
			return null;
		}
		$user_id = $grant['user_id'];
		if ( ! user_can( $user_id, 'upload_files' ) || ! user_can( $user_id, 'edit_post', $attachment_id ) ) {
			return null;
		}
		$binding = MatchingCandidates::file_binding( $attachment_id );
		if ( null === $binding || ! AttachmentState::is_supported_image( $attachment_id ) || ! hash_equals( $grant['file_hash'], $binding['hash'] ) ) {
			return null;
		}
		return array(
			'site_id'       => $account->site_id,
			'user_id'       => $user_id,
			'grant_id'      => $grant['grant_id'],
			'source'        => $grant['source'],
			'binding'       => $binding,
			'already_ready' => ! $grant['force_refresh'] && null !== MatchingStore::bound_fingerprint( $attachment_id, $account->site_id, $binding['hash'] ),
		);
	}

	public static function has_valid_opt_in( int $attachment_id ): bool {
		$grant = MatchingStore::read_opt_in_fresh( $attachment_id );
		if ( null === $grant || ! Connection::is_usable() ) {
			return false;
		}
		$account = Connection::effective_account();
		return $account->can_match() && '' !== $account->site_id && $account->site_id === $grant['site_id'];
	}

	public static function cancel_rejection_reason( int $cid ): ?string {
		if ( 'attachment' !== get_post_type( $cid ) ) {
			return 'not_found';
		}
		return current_user_can( 'edit_post', $cid ) ? null : 'permission_denied';
	}

	/** @return array{attachment_id:int,code:string,message:string} */
	public static function enqueue_failure( int $cid ): array {
		return array(
			'attachment_id' => $cid,
			'code'          => MatchingError::MATCHING_UNAVAILABLE,
			'message'       => ( new MatchingError( MatchingError::MATCHING_UNAVAILABLE, '', 503 ) )->user_message(),
		);
	}

	/** @return array{stop:bool,failure:array{attachment_id:int,code:string,message:string}} */
	public static function sync_failure( int $cid, MatchingError $error ): array {
		$stop = in_array(
			$error->detail,
			array(
				MatchingError::MATCHING_QUOTA_EXCEEDED,
				MatchingError::TIER_NOT_ALLOWED,
				MatchingError::MISSING_SCOPE,
				MatchingError::MATCHING_UNAVAILABLE,
			),
			true
		);
		return array(
			'stop'    => $stop,
			'failure' => array(
				'attachment_id' => $cid,
				'code'          => $error->detail,
				'message'       => $error->user_message(),
			),
		);
	}

	/** @param array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool} $validated */
	public static function is_auto_grant( int $attachment_id, array $validated ): bool {
		return 'auto' === $validated['source'] || MatchingBudget::is_auto_grant( $attachment_id );
	}

	/** @param array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool} $validated */
	public static function allow_transfer( int $attachment_id, array $validated, ?int $unit_cost = null ): bool {
		$context = array(
			'site_id'   => $validated['site_id'],
			'file_hash' => $validated['binding']['hash'] ?? '',
			'actor_id'  => $validated['user_id'],
		);
		if ( null !== $unit_cost ) {
			$context['unit_cost'] = $unit_cost;
		}
		return MatchingBudget::before_indexed_transfer( $attachment_id, $context );
	}

	/** @param array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool} $validated */
	public static function authorize_transfer( int $attachment_id, MatchingRunner $runner, array $validated ): ?int {
		$site_id  = $validated['site_id'];
		$grant_id = $validated['grant_id'];
		if ( ! self::is_auto_grant( $attachment_id, $validated ) ) {
			return self::allow_transfer( $attachment_id, $validated ) ? 1 : null;
		}
		if ( ! self::allow_transfer( $attachment_id, $validated ) ) {
			MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			return null;
		}
		$quota = $runner->fetch_quota( $site_id );
		if ( $quota->fingerprint_cost < 1 ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		if ( ! $quota->can_afford( $quota->fingerprint_cost ) ) {
			MatchingService::fail_quota_exceeded( $quota, $quota->fingerprint_cost );
		}
		if ( ! self::recheck_grant( $attachment_id, $validated ) ) {
			self::on_skipped( $attachment_id, $site_id, $grant_id );
			MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			return null;
		}
		if ( ! self::allow_transfer( $attachment_id, $validated, $quota->fingerprint_cost ) ) {
			MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			return null;
		}
		return $quota->fingerprint_cost;
	}

	/** @param array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool} $expected */
	public static function recheck_grant( int $attachment_id, array $expected ): bool {
		$rechecked = self::validate_opt_in_grant( $attachment_id );
		if ( null === $rechecked ) {
			return false;
		}
		return $rechecked['grant_id'] === $expected['grant_id']
			&& $rechecked['site_id'] === $expected['site_id']
			&& $rechecked['user_id'] === $expected['user_id']
			&& hash_equals( $expected['binding']['hash'] ?? '', $rechecked['binding']['hash'] ?? '' );
	}

	public static function on_success( int $attachment_id, string $site_id, int $actual_cost ): void {
		MatchingBudget::after_indexed_success( $attachment_id, $site_id, max( 1, $actual_cost ) );
	}

	public static function on_skipped( int $attachment_id, ?string $site_id = null, ?string $grant_id = null ): void {
		$meta = MatchingAutoGrantStore::read_attachment_meta( $attachment_id );
		if ( null === $meta ) {
			return;
		}
		$meta_grant = is_string( $meta['grant_id'] ?? null ) ? $meta['grant_id'] : '';
		if ( null !== $grant_id && '' !== $grant_id && '' !== $meta_grant && ! hash_equals( $meta_grant, $grant_id ) ) {
			return;
		}
		$meta_site = is_string( $meta['site_id'] ?? null ) ? $meta['site_id'] : '';
		$resolved  = '' !== $meta_site ? $meta_site : ( $site_id ?? '' );
		MatchingBudget::after_indexed_skipped( $attachment_id, $resolved );
	}

	public static function on_failure( int $attachment_id, string $site_id, MatchingError $error ): void {
		MatchingBudget::after_indexed_failure( $attachment_id, $site_id, $error );
	}

	/** @param array{site_id:string,user_id:int,grant_id:string,source:'auto'|'manual',binding:array<string,string>,already_ready:bool} $validated */
	public static function handle_failure( int $attachment_id, array $validated, MatchingError $error ): bool {
		$site_id  = $validated['site_id'];
		$grant_id = $validated['grant_id'];
		if ( MatchingError::OPT_IN_REQUIRED === $error->detail ) {
			self::on_skipped( $attachment_id, $site_id, $grant_id );
			return false;
		}
		$is_auto = self::is_auto_grant( $attachment_id, $validated );
		$live    = MatchingStore::read_opt_in_fresh( $attachment_id );
		if ( null === $live || '' === $grant_id || '' === $live['grant_id'] || hash_equals( $grant_id, $live['grant_id'] ) ) {
			self::on_failure( $attachment_id, $site_id, $error );
			$retryable = in_array( $error->detail, array( MatchingError::MATCHING_UNAVAILABLE, MatchingError::RATE_LIMITED ), true );
			if ( ! $retryable || $is_auto ) {
				MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			}
		}
		throw $error;
	}
}
