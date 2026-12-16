<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;

final class MatchingIndexer {

	public const DEFAULT_BATCH_LIMIT = MatchingIndexGuard::DEFAULT_BATCH_LIMIT;
	public const MAX_SELECTION       = MatchingIndexGuard::MAX_SELECTION;

	public function __construct( private readonly MatchingService $service ) {}

	public static function create(): self {
		return new self( MatchingService::create() );
	}

	public static function batch_limit(): int {
		return MatchingIndexGuard::batch_limit();
	}

	/**
	 * @param list<int>            $attachment_ids
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function index_selected( array $attachment_ids, array $options ): array {
		$dry_run       = ! empty( $options['dry_run'] );
		$mode          = 'sync' === ( $options['mode'] ?? '' ) ? 'sync' : 'async';
		$force_refresh = ! empty( $options['force_refresh'] );

		if ( ! $dry_run && true !== ( $options['confirm'] ?? false ) ) {
			throw new MatchingError( esc_html( MatchingError::OPT_IN_REQUIRED ), '', 400 );
		}
		$account = MatchingService::require_paid_protect();
		$unique  = MatchingCandidates::unique_positive_ids( $attachment_ids );
		MatchingIndexGuard::assert_batch_allowed( count( $unique ) );
		$snapshot = $dry_run ? null : MatchingIndexPlanStore::require_valid(
			$account->site_id,
			array(
				'preview_id'     => $options['preview_id'] ?? null,
				'mode'           => $mode,
				'force_refresh'  => $force_refresh,
				'attachment_ids' => $unique,
			)
		);
		$quota    = $this->service->runner()->fetch_quota( $account->site_id );
		$screened = MatchingCandidates::screen_selection( $unique, $account->site_id, $force_refresh );
		$eligible = MatchingIndexPlanStore::normalize_eligible( $screened['eligible'] ?? array() );
		$context  = array(
			'mode'          => $mode,
			'selected'      => count( $unique ),
			'selected_ids'  => $unique,
			'screened'      => $screened,
			'eligible'      => $eligible,
			'cost'          => count( $eligible ) * $quota->fingerprint_cost,
			'quota'         => $quota,
			'snapshot'      => $snapshot,
			'force_refresh' => $force_refresh,
			'max_cost'      => is_int( $options['max_cost'] ?? null ) ? $options['max_cost'] : null,
		);
		return $dry_run
			? MatchingIndexPlanStore::record( $account->site_id, $context )
			: $this->execute_confirmed_index( $account->site_id, $context );
	}

	/**
	 * @param list<int> $attachment_ids
	 * @return array<string, mixed>
	 */
	public function cancel_selected( array $attachment_ids, ?string $preview_id = null ): array {
		$cancelled = array();
		$excluded  = array();
		$site_id   = Connection::is_usable() ? Connection::effective_account()->site_id : '';
		foreach ( array_slice( MatchingCandidates::unique_positive_ids( $attachment_ids ), 0, self::MAX_SELECTION ) as $cid ) {
			$reason = MatchingIndexGuard::cancel_rejection_reason( $cid );
			if ( null !== $reason ) {
				$excluded[] = array(
					'attachment_id' => $cid,
					'reason'        => $reason,
				);
				continue;
			}
			$prior = MatchingStore::read_opt_in_fresh( $cid );
			MatchingStore::clear_opt_in( $cid );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( Jobs::INDEX_HASHES, array( $cid ), Jobs::GROUP );
			}
			MatchingIndexGuard::on_skipped( $cid, null !== $prior ? $prior['site_id'] : $site_id, null !== $prior ? $prior['grant_id'] : null );
			$cancelled[] = $cid;
		}
		$preview_cleared = MatchingIndexPlanStore::clear_if_matches(
			$site_id,
			get_current_user_id(),
			array(
				'preview_id'     => $preview_id,
				'attachment_ids' => $cancelled,
			)
		);
		return array(
			'cancelled_ids'   => $cancelled,
			'excluded'        => $excluded,
			'preview_cleared' => $preview_cleared,
		);
	}

	public static function has_valid_opt_in( int $attachment_id ): bool {
		return MatchingIndexGuard::has_valid_opt_in( $attachment_id );
	}

	public static function enqueue( int $attachment_id ): bool {
		if ( ! self::has_valid_opt_in( $attachment_id ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		if ( Jobs::pending( Jobs::INDEX_HASHES, $attachment_id ) ) {
			return true;
		}
		$action_id = as_enqueue_async_action( Jobs::INDEX_HASHES, array( $attachment_id ), Jobs::GROUP );
		if ( $action_id <= 0 ) {
			return false;
		}
		if ( null === MatchingStore::read_opt_in_fresh( $attachment_id ) ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( Jobs::INDEX_HASHES, array( $attachment_id ), Jobs::GROUP );
			}
			return false;
		}
		return true;
	}

	public function run_opted_in_index( int $attachment_id ): bool {
		return $this->service->runner()->with_lock(
			$attachment_id,
			fn (): bool => $this->run_opted_in_locked( $attachment_id )
		);
	}

	private function run_opted_in_locked( int $attachment_id ): bool {
		$validated = MatchingIndexGuard::validate_opt_in_grant( $attachment_id );
		if ( null === $validated ) {
			$raw = MatchingStore::read_opt_in_fresh( $attachment_id );
			MatchingIndexGuard::on_skipped( $attachment_id, null !== $raw ? $raw['site_id'] : null, null !== $raw ? $raw['grant_id'] : null );
			MatchingStore::clear_opt_in( $attachment_id, null !== $raw ? $raw['grant_id'] : null );
			return false;
		}
		$grant_id = $validated['grant_id'];
		$site_id  = $validated['site_id'];
		if ( $validated['already_ready'] ) {
			MatchingIndexGuard::on_skipped( $attachment_id, $site_id, $grant_id );
			MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			return true;
		}
		try {
			$live_cost = MatchingIndexGuard::authorize_transfer( $attachment_id, $this->service->runner(), $validated );
			if ( null === $live_cost ) {
				return false;
			}
			$binding = $validated['binding'] + array( 'grant_id' => $grant_id );
			$result  = $this->service->runner()->fingerprint_attachment( $attachment_id, $site_id, $binding );
			MatchingIndexGuard::on_success( $attachment_id, $site_id, max( $live_cost, $result['quota']->fingerprint_cost ) );
			MatchingStore::clear_opt_in( $attachment_id, $grant_id );
			return true;
		} catch ( MatchingError $error ) {
			return MatchingIndexGuard::handle_failure( $attachment_id, $validated, $error );
		}
	}

	/**
	 * @param array{mode:string,selected:int,selected_ids:list<int>,screened:array<string,mixed>,eligible:list<array{attachment_id:int,binding:array<string,string>}>,cost:int,quota:MatchingQuota,snapshot:?array<string,mixed>,force_refresh:bool,max_cost:?int} $context
	 * @return array<string, mixed>
	 */
	private function execute_confirmed_index( string $site_id, array $context ): array {
		$quota      = $context['quota'];
		$cost       = $context['cost'];
		$snapshot   = $context['snapshot'];
		$preview_id = null !== $snapshot && is_string( $snapshot['preview_id'] ?? null ) ? $snapshot['preview_id'] : '';
		MatchingIndexPlanStore::assert_within_scope(
			$site_id,
			$context['screened'],
			array(
				'snapshot' => $snapshot,
				'cost'     => $cost,
				'max_cost' => $context['max_cost'],
			)
		);
		if ( ! $quota->can_afford( $cost ) ) {
			MatchingService::fail_quota_exceeded( $quota, $cost );
		}
		$payload = array(
			'response'      => MatchingResponses::index_result( $context ),
			'quota'         => $quota,
			'force_refresh' => $context['force_refresh'],
		);
		$result  = 'async' === $context['mode']
			? $this->queue_selected( $context['eligible'], $site_id, $payload )
			: $this->sync_selected( $context['eligible'], $site_id, $payload );
		MatchingIndexPlanStore::clear_if_matches( $site_id, get_current_user_id(), array( 'preview_id' => $preview_id ) );
		return $result;
	}

	/**
	 * @param list<array{attachment_id:int,binding:array<string,string>}>                $eligible
	 * @param array{response:array<string,mixed>,quota:MatchingQuota,force_refresh:bool} $context
	 * @return array<string, mixed>
	 */
	private function queue_selected( array $eligible, string $site_id, array $context ): array {
		$response = $context['response'];
		$user_id  = get_current_user_id();
		$queued   = array();
		$failed   = array();
		foreach ( $eligible as $item ) {
			$cid      = $item['attachment_id'];
			$grant_id = MatchingStore::grant_opt_in(
				$cid,
				array(
					'site_id'       => $site_id,
					'file_hash'     => $item['binding']['hash'] ?? '',
					'user_id'       => $user_id,
					'force_refresh' => $context['force_refresh'],
					'source'        => 'manual',
				)
			);
			$enqueued = false;
			try {
				$enqueued = Jobs::queue_index_hashes( $cid );
			} catch ( \Throwable ) {
				$enqueued = false;
			}
			if ( $enqueued ) {
				$queued[] = $cid;
				continue;
			}
			MatchingStore::clear_opt_in( $cid, $grant_id );
			$failed[] = MatchingIndexGuard::enqueue_failure( $cid );
		}
		$response['queued_ids'] = $queued;
		$response['failed']     = $failed;
		return $response;
	}

	/**
	 * @param list<array{attachment_id:int,binding:array<string,string>}>                $eligible
	 * @param array{response:array<string,mixed>,quota:MatchingQuota,force_refresh:bool} $context
	 * @return array<string, mixed>
	 */
	private function sync_selected( array $eligible, string $site_id, array $context ): array {
		$response      = $context['response'];
		$quota         = $context['quota'];
		$fingerprinted = array();
		$failed        = array();
		foreach ( $eligible as $item ) {
			$step = $this->sync_one(
				$item['attachment_id'],
				$site_id,
				array(
					'binding'       => $item['binding'],
					'quota'         => $quota,
					'force_refresh' => $context['force_refresh'],
				)
			);
			if ( isset( $step['quota'] ) ) {
				$quota           = $step['quota'];
				$fingerprinted[] = $item['attachment_id'];
				continue;
			}
			$failed[] = $step['failure'];
			if ( $step['stop'] ) {
				break;
			}
		}
		$response['fingerprinted_ids'] = $fingerprinted;
		$response['failed']            = $failed;
		$response['quota']             = $quota->to_array();
		return $response;
	}

	/**
	 * @param array{binding:array<string,string>,quota:MatchingQuota,force_refresh:bool} $context
	 * @return array{quota:MatchingQuota}|array{stop:bool,failure:array{attachment_id:int,code:string,message:string}}
	 */
	private function sync_one( int $cid, string $site_id, array $context ): array {
		try {
			MatchingService::require_paid_protect();
			$binding = $context['binding'];
			$res     = $this->service->runner()->with_lock(
				$cid,
				fn (): array => ! $context['force_refresh'] && null !== MatchingStore::bound_fingerprint( $cid, $site_id, $binding['hash'] ?? '' )
					? array( 'quota' => $context['quota'] )
					: $this->service->runner()->fingerprint_attachment( $cid, $site_id, $binding )
			);
			return array( 'quota' => $res['quota'] );
		} catch ( MatchingError $error ) {
			return MatchingIndexGuard::sync_failure( $cid, $error );
		}
	}
}
