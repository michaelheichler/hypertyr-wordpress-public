<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Media\AttachmentState;

final class MatchingService {

	private readonly MatchingRunner $runner;

	public function __construct( MatchingClient $client ) {
		$this->runner = new MatchingRunner( $client );
	}

	public static function create(): self {
		return new self( MatchingClient::create() );
	}

	public function runner(): MatchingRunner {
		return $this->runner;
	}

	/** @return array<string, int|string|null> */
	public function quota(): array {
		$account = self::require_paid_protect();
		return $this->runner->fetch_quota( $account->site_id )->to_array();
	}

	/** @return array<string, mixed> */
	public function cached_duplicates( int $attachment_id ): array {
		[ $available, $reason, $site_id ] = self::local_availability( $attachment_id );
		return MatchingResponses::cached_duplicates(
			$attachment_id,
			array(
				'site_id'   => $site_id,
				'binding'   => MatchingCandidates::file_binding( $attachment_id ),
				'cached'    => MatchingStore::read_duplicates( $attachment_id ),
				'available' => $available,
				'reason'    => $reason,
			)
		);
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array<string, mixed>
	 */
	public function match_duplicates( int $attachment_id, array $options ): array {
		$dry_run       = ! empty( $options['dry_run'] );
		$force_refresh = ! empty( $options['force_refresh'] );
		$selected      = is_array( $options['candidate_ids'] ?? null ) ? MatchingCandidates::unique_positive_ids( $options['candidate_ids'] ) : null;
		if ( ! $dry_run && true !== ( $options['confirm'] ?? false ) ) {
			throw new MatchingError( esc_html( MatchingError::OPT_IN_REQUIRED ), '', 400 );
		}
		$account  = self::require_paid_protect();
		$binding  = self::require_target_binding( $attachment_id );
		$snapshot = $dry_run ? null : $this->validate_preview(
			$attachment_id,
			$account->site_id,
			array(
				'hash'    => $binding['hash'],
				'options' => $options,
			)
		);
		$quota    = $this->runner->fetch_quota( $account->site_id );
		$plan     = $this->build_match_plan(
			$attachment_id,
			$account->site_id,
			array(
				'binding'       => $binding,
				'selected'      => null !== $snapshot ? $snapshot['candidate_ids'] : $selected,
				'excluded'      => null !== $snapshot ? $snapshot['excluded'] : array(),
				'force_refresh' => $force_refresh,
				'quota'         => $quota,
			)
		);
		$payload  = array(
			'plan'     => $plan,
			'quota'    => $quota,
			'snapshot' => $snapshot,
			'options'  => $options,
		);
		return $dry_run
			? $this->record_dry_run( $attachment_id, $account->site_id, $payload )
			: $this->execute_confirmed_match( $attachment_id, $account->site_id, $payload );
	}

	/**
	 * @param array{plan:array<string,mixed>,quota:MatchingQuota,options:array<string,mixed>} $context
	 * @return array<string, mixed>
	 */
	private function record_dry_run( int $attachment_id, string $site_id, array $context ): array {
		$options  = $context['options'];
		$selected = is_array( $options['candidate_ids'] ?? null ) ? MatchingCandidates::unique_positive_ids( $options['candidate_ids'] ) : null;
		return MatchingPlanStore::record_plan(
			$attachment_id,
			$site_id,
			array(
				'plan'                    => $context['plan'],
				'quota'                   => $context['quota'],
				'allow_target_upload'     => array_key_exists( 'allow_target_upload', $options ) ? (bool) $options['allow_target_upload'] : true,
				'explicit'                => null !== $selected,
				'requested_candidate_ids' => $selected,
			)
		);
	}

	public static function require_paid_protect(): Account {
		if ( ! Connection::is_usable() ) {
			throw new MatchingError( esc_html( MatchingError::NOT_CONNECTED ), '', 409 );
		}
		$account = Connection::effective_account();
		if ( ! $account->can( 'protect' ) || 'local' === $account->tier || '' === $account->site_id ) {
			throw new MatchingError( esc_html( MatchingError::TIER_NOT_ALLOWED ), '', 403 );
		}
		if ( ! $account->can_match() ) {
			throw new MatchingError( esc_html( MatchingError::MISSING_SCOPE ), '', 403 );
		}
		return $account;
	}

	public static function fail_quota_exceeded( MatchingQuota $quota, int $estimated_cost ): never {
		$error = MatchingError::quota_exceeded( $quota, $estimated_cost );
		throw $error;
	}

	/**
	 * @param array{hash:string,options:array<string,mixed>} $context
	 * @return array{version:int,preview_id:string,site_id:string,user_id:int,attachment_id:int,file_hash:string,allow_target_upload:bool,force_refresh:bool,explicit_selection:bool,requested_candidate_ids:?list<int>,candidate_ids:list<int>,candidate_hashes:array<int,string>,excluded:list<mixed>,fingerprint_needed:bool,estimated_cost:int,compare_batches:int,created_at:int,expires_at:int}
	 */
	private function validate_preview( int $attachment_id, string $site_id, array $context ): array {
		$options = $context['options'];
		return MatchingPlanStore::require_valid(
			$attachment_id,
			$site_id,
			array(
				'preview_id'          => $options['preview_id'] ?? null,
				'file_hash'           => $context['hash'],
				'allow_target_upload' => array_key_exists( 'allow_target_upload', $options ) ? (bool) $options['allow_target_upload'] : true,
				'force_refresh'       => ! empty( $options['force_refresh'] ),
				'selected'            => is_array( $options['candidate_ids'] ?? null ) ? $options['candidate_ids'] : null,
			)
		);
	}

	/**
	 * @param array{plan:array{binding:array<string,string>,existing_fp:?string,force_refresh:bool,fingerprint_needed:bool,valid_candidates:list<array<string,mixed>>,excluded:list<mixed>,indexed_candidates_count:int,local_cap:int,batches:list<list<array<string,mixed>>>,estimated_cost:int,sufficient_quota:bool,quota:MatchingQuota},snapshot:?array<string,mixed>,options:array<string,mixed>} $context
	 * @return array<string, mixed>
	 */
	private function execute_confirmed_match( int $attachment_id, string $site_id, array $context ): array {
		$plan                = $context['plan'];
		$options             = $context['options'];
		$allow_target_upload = array_key_exists( 'allow_target_upload', $options ) ? (bool) $options['allow_target_upload'] : true;
		if ( $plan['fingerprint_needed'] && ! $allow_target_upload ) {
			throw new MatchingError( esc_html( MatchingError::FINGERPRINT_REQUIRED ), '', 409 );
		}
		MatchingPlanStore::assert_within_scope(
			$attachment_id,
			$plan,
			array(
				'snapshot' => $context['snapshot'],
				'max_cost' => is_int( $options['max_cost'] ?? null ) ? $options['max_cost'] : null,
			)
		);
		if ( ! $plan['sufficient_quota'] ) {
			self::fail_quota_exceeded( $plan['quota'], $plan['estimated_cost'] );
		}
		return $this->runner->with_lock(
			$attachment_id,
			fn (): array => $this->run_match_locked( $attachment_id, $site_id, $context )
		);
	}

	/** @return array<string, string> */
	private static function require_target_binding( int $attachment_id ): array {
		if ( ! AttachmentState::is_supported_image( $attachment_id ) ) {
			throw new MatchingError( esc_html( MatchingError::UNSUPPORTED_FORMAT ), '', 422 );
		}
		$binding = MatchingCandidates::file_binding( $attachment_id );
		if ( null === $binding ) {
			throw new MatchingError( esc_html( MatchingError::MISSING_FILE ), '', 422 );
		}
		return $binding;
	}

	/** @return array{0:bool,1:?string,2:string} */
	private static function local_availability( int $attachment_id ): array {
		$site_id = Connection::is_usable() ? Connection::effective_account()->site_id : '';
		if ( ! AttachmentState::is_supported_image( $attachment_id ) ) {
			return array( false, MatchingError::UNSUPPORTED_FORMAT, $site_id );
		}
		try {
			$account = self::require_paid_protect();
			return array( true, null, $account->site_id );
		} catch ( MatchingError $error ) {
			return array( false, $error->detail, $site_id );
		}
	}

	/**
	 * @param array{binding:array<string,string>,selected:?list<int>,excluded:list<mixed>,force_refresh:bool,quota:MatchingQuota} $context
	 * @return array{binding:array<string,string>,existing_fp:?string,force_refresh:bool,fingerprint_needed:bool,valid_candidates:list<array<string,mixed>>,excluded:list<mixed>,indexed_candidates_count:int,local_cap:int,batches:list<list<array<string,mixed>>>,estimated_cost:int,sufficient_quota:bool,quota:MatchingQuota}
	 */
	private function build_match_plan( int $attachment_id, string $site_id, array $context ): array {
		$binding       = $context['binding'];
		$quota         = $context['quota'];
		$force_refresh = $context['force_refresh'];
		$existing_fp   = MatchingStore::bound_fingerprint( $attachment_id, $site_id, $binding['hash'] );
		$needs_fp      = $force_refresh || null === $existing_fp;
		$resolved      = MatchingCandidates::resolve_compare( $attachment_id, $site_id, $context['selected'] );
		$valid         = MatchingPlanStore::normalize_candidates( $resolved['valid'] ?? array() );
		$batches       = MatchingCandidates::batches( $valid, $quota->max_candidates );
		if ( count( $batches ) > MatchingStore::MAX_COMPARE_BATCHES ) {
			throw new MatchingError( esc_html( MatchingError::BATCH_LIMIT_EXCEEDED ), '', 422 );
		}
		$pending_count = MatchingOperationStore::count_uncompleted_batches(
			$attachment_id,
			$site_id,
			array(
				'fingerprint' => $needs_fp ? null : $existing_fp,
				'batches'     => $batches,
			)
		);
		$cost          = ( $needs_fp ? $quota->fingerprint_cost : 0 ) + ( $pending_count * $quota->compare_cost );
		return array(
			'binding'                  => $binding,
			'existing_fp'              => $existing_fp,
			'force_refresh'            => $force_refresh,
			'fingerprint_needed'       => $needs_fp,
			'valid_candidates'         => $valid,
			'excluded'                 => array_values( array_merge( $context['excluded'], is_array( $resolved['excluded'] ?? null ) ? array_values( $resolved['excluded'] ) : array() ) ),
			'indexed_candidates_count' => is_int( $resolved['indexed_candidates_count'] ?? null ) ? $resolved['indexed_candidates_count'] : 0,
			'local_cap'                => is_int( $resolved['local_cap'] ?? null ) ? $resolved['local_cap'] : MatchingCandidates::local_cap(),
			'batches'                  => $batches,
			'estimated_cost'           => $cost,
			'sufficient_quota'         => $quota->can_afford( $cost ),
			'quota'                    => $quota,
		);
	}

	/**
	 * @param array{plan:array{binding:array<string,string>,existing_fp:?string,force_refresh:bool,fingerprint_needed:bool,valid_candidates:list<array<string,mixed>>,excluded:list<mixed>,indexed_candidates_count:int,local_cap:int,batches:list<list<array<string,mixed>>>,estimated_cost:int,sufficient_quota:bool,quota:MatchingQuota},snapshot:?array<string,mixed>,options:array<string,mixed>} $context
	 * @return array<string, mixed>
	 */
	private function run_match_locked( int $attachment_id, string $site_id, array $context ): array {
		self::require_paid_protect();
		$plan       = $context['plan'];
		$snapshot   = $context['snapshot'];
		$preview_id = null !== $snapshot && is_string( $snapshot['preview_id'] ?? null ) ? $snapshot['preview_id'] : '';
		$live_plan  = MatchingPlanStore::read( $attachment_id, $site_id, get_current_user_id() );
		if ( null === $live_plan || $live_plan['preview_id'] !== $preview_id ) {
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		[ $target_fp, $quota, $uploaded ]    = $this->ensure_target_fingerprint( $attachment_id, $site_id, $plan );
		[ $stored_matches, $quota, $op_ids ] = $this->runner->run_compare_batches(
			$attachment_id,
			$site_id,
			array(
				'fingerprint' => $target_fp,
				'batches'     => $plan['batches'],
				'quota'       => $quota,
			)
		);
		$this->runner->assert_binding_unchanged( $attachment_id, $plan['binding'] );
		$checked_at = time();
		$record     = array(
			'site_id'        => $site_id,
			'file_hash'      => $plan['binding']['hash'],
			'checked_at'     => $checked_at,
			'compared_count' => count( $plan['valid_candidates'] ),
			'matches'        => $stored_matches,
		);
		MatchingStore::save_duplicates( $attachment_id, $record );
		if ( ! MatchingStore::duplicates_saved( $attachment_id, $record ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		MatchingStore::clear_compare_operations( $attachment_id, $op_ids );
		MatchingPlanStore::clear_if_matches( $attachment_id, $preview_id );
		$quota->cache_save( $site_id );

		return MatchingResponses::remote_duplicates(
			$attachment_id,
			array(
				'plan'           => $plan,
				'quota'          => $quota,
				'checked_at'     => $checked_at,
				'uploaded'       => $uploaded,
				'stored_matches' => $stored_matches,
			)
		);
	}

	/**
	 * @param array{binding:array<string,string>,force_refresh:bool,quota:MatchingQuota} $plan
	 * @return array{0:string,1:MatchingQuota,2:bool}
	 */
	private function ensure_target_fingerprint( int $attachment_id, string $site_id, array $plan ): array {
		$quota   = $plan['quota'];
		$binding = $plan['binding'];
		$fresh   = $plan['force_refresh'] ? null : MatchingStore::bound_fingerprint( $attachment_id, $site_id, $binding['hash'] );
		if ( null !== $fresh ) {
			return array( $fresh, $quota, false );
		}
		$result = $this->runner->fingerprint_attachment( $attachment_id, $site_id, $binding );
		return array( $result['fingerprint'], $result['quota'], true );
	}
}
