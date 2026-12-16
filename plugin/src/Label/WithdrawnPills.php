<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Wizard\AttachmentLock;
use Hypertyr\Wizard\WizardChecks;

// Because a withdrawn Publication backs no Result, its pill leaves the pixels.
final class WithdrawnPills {

	public const SWEEP_CURSOR    = 'hypertyr_withdrawal_sweep';
	public const SWEEP_FAILED    = 'hypertyr_withdrawal_sweep_failed';
	private const STATUS         = 'withdrawn';
	private const GUARD          = 'withdrawn_pill';
	private const GUARD_SECONDS  = HOUR_IN_SECONDS;
	private const LOCK_SECONDS   = 300;
	private const RETRY_DELAY    = 60;
	private const SWEEP_WINDOW   = 1000;
	private const SWEEP_REQUESTS = 50;

	public function __construct(
		private readonly LabelService $labels,
		private readonly Certificates $certificates
	) {}

	public static function create(): self {
		return new self( LabelService::create(), Certificates::create() );
	}

	/**
	 * @param array<int|string, mixed> $facts
	 * @return array{at: ?string}|null
	 */
	public static function withdrawal( array $facts ): ?array {
		if ( self::STATUS !== ( $facts['status'] ?? '' ) ) {
			return null;
		}
		$raw  = $facts['withdrawn_at'] ?? null;
		$time = is_string( $raw ) && '' !== $raw ? strtotime( $raw ) : false;
		return array( 'at' => false === $time ? null : gmdate( 'c', $time ) );
	}

	// Because many facts reads see one withdrawal, only the first queues the job.
	public static function queue( int $attachment_id ): void {
		if ( AttachmentLock::claim( $attachment_id, self::GUARD, self::GUARD_SECONDS ) ) {
			Jobs::queue_withdrawn_pill( $attachment_id );
		}
	}

	public static function run( int $attachment_id, mixed $render = null, ?TrustProfile $profile = null ): void {
		if ( ! Connection::is_usable() ) {
			return;
		}
		if ( ! AttachmentLock::claim( $attachment_id, WizardChecks::LOCK, self::LOCK_SECONDS ) ) {
			self::retry_or_fail( $attachment_id, __( 'The image was busy while removing its withdrawn Verified pill.', 'hypertyr' ), $render );
			return;
		}
		try {
			self::run_locked( $attachment_id, $render, $profile );
		} finally {
			AttachmentLock::release( $attachment_id, WizardChecks::LOCK );
		}
	}

	private static function run_locked( int $attachment_id, mixed $render, ?TrustProfile $profile ): void {
		$listener_failure = null;
		$report           = static function ( \Throwable $failure ) use ( &$listener_failure ): void {
			$listener_failure = $failure;
		};
		try {
			$worker   = new self( RenderJob::labels( $render, $profile ), Certificates::create() );
			$terminal = $worker->settle( $attachment_id, $report );
		} catch ( LabelError | ApiError $error ) {
			self::handle_failure( $attachment_id, $error, $render );
			return;
		}
		if ( ! $terminal ) {
			self::retry_or_fail( $attachment_id, __( 'The image changed repeatedly while removing its withdrawn Verified pill.', 'hypertyr' ), $render );
			return;
		}
		self::finish_success( $attachment_id );
		if ( null !== $listener_failure ) {
			throw $listener_failure;
		}
	}

	private static function handle_failure( int $id, LabelError|ApiError $error, mixed $render ): void {
		if ( ! $error instanceof LabelError ) {
			return;
		}
		if ( AttachmentWrite::BUSY === $error->reason ) {
			self::retry_or_fail( $id, $error->getMessage(), $render );
		} elseif ( 'missing_artwork' === $error->reason ) {
			self::fail( $id, $error->getMessage(), $render );
		}
	}

	private static function finish_success( int $attachment_id ): void {
		StepFailures::reset_retries( Jobs::WITHDRAWN_PILL, $attachment_id );
		if ( 'withdrawn_pill' === ( StepFailures::get( $attachment_id )['kind'] ?? '' ) ) {
			StepFailures::clear( $attachment_id );
		}
		AttachmentLock::clear( $attachment_id, self::GUARD );
	}

	private static function retry_or_fail( int $attachment_id, string $message, mixed $render ): void {
		if ( StepFailures::can_retry( Jobs::WITHDRAWN_PILL, $attachment_id ) ) {
			Jobs::retry_withdrawn_pill( $attachment_id, self::RETRY_DELAY, $render );
			return;
		}
		self::fail( $attachment_id, $message, $render );
	}

	private static function fail( int $attachment_id, string $message, mixed $render ): void {
		StepFailures::record_job( $attachment_id, array( 'withdrawn_pill' => array( 'render' => $render ) ), $message );
		AttachmentLock::clear( $attachment_id, self::GUARD );
	}

	public function settle( int $attachment_id, ?callable $report_listener_failure = null ): bool {
		AttachmentState::forget_cached_meta( $attachment_id );
		$check       = AttachmentState::test( $attachment_id );
		$certificate = Certificates::active_id( $attachment_id );
		$version     = RenderVersion::get( $attachment_id );
		$withdrawal  = null === $certificate ? null : self::withdrawal( $this->certificates->facts( $certificate ) );
		if ( null === $withdrawal ) {
			return true;
		}
		$changes = array(
			'published'  => false,
			'stale'      => true,
			'withdrawal' => $withdrawal,
		);
		if ( $this->labels->drop_checked_pill( $attachment_id, $check, $changes, $version, $report_listener_failure ) ) {
			return true;
		}
		return $this->settle_conflict( $attachment_id, $check, $version );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	private function settle_conflict( int $attachment_id, array $check, string $version ): bool {
		AttachmentState::forget_cached_meta( $attachment_id );
		$current = AttachmentState::test( $attachment_id );
		$active  = Certificates::active_id( $attachment_id );
		if ( null !== $active && ( $check['certificate_id'] ?? null ) === $active && ( $current['id'] ?? null ) === ( $check['id'] ?? null ) ) {
			return false;
		}
		if ( true === CheckStatus::of( $current )?->is_pending() && null === $active ) {
			$this->labels->drop_checked_pill( $attachment_id, $current, expected_version: $version );
		}
		return true;
	}

	// Because a deliberate owner relabel gives the image its download back (W3).
	public static function owner_relabelled( int $attachment_id ): void {
		$test = AttachmentState::test( $attachment_id );
		if ( isset( $test['withdrawal'] ) ) {
			unset( $test['withdrawal'] );
			AttachmentWrite::store_check( $attachment_id, $test );
		}
	}

	// Because the owner opens the Label panel right after a withdrawal.
	public static function check( int $attachment_id ): void {
		$certificate = Connection::is_usable() ? Certificates::active_id( $attachment_id ) : null;
		if ( null === $certificate ) {
			return;
		}
		try {
			self::create()->look( $attachment_id, $certificate );
		} catch ( ApiError ) {
			return;
		}
	}

	// Because an image nobody opens never reads its facts.
	public function sweep(): void {
		$ids    = self::tested_after( self::option_int( self::SWEEP_CURSOR ) );
		$active = self::active_certificates( $ids );
		$failed = self::option_int( self::SWEEP_FAILED );
		foreach ( array_slice( $active, 0, self::SWEEP_REQUESTS, true ) as $attachment_id => $certificate ) {
			// Because a request that hangs past the time limit must not pin the cursor.
			update_option( self::SWEEP_CURSOR, $attachment_id, false );
			if ( ! $this->answered( $attachment_id, $certificate ) ) {
				self::failed_on( $attachment_id, $failed );
				return;
			}
			if ( 0 !== $failed ) {
				delete_option( self::SWEEP_FAILED );
				$failed = 0;
			}
		}
		if ( count( $active ) <= self::SWEEP_REQUESTS ) {
			update_option( self::SWEEP_CURSOR, count( $ids ) < self::SWEEP_WINDOW ? 0 : (int) end( $ids ), false );
		}
	}

	private static function option_int( string $name ): int {
		$raw = get_option( $name, 0 );
		return is_int( $raw ) ? $raw : ( is_numeric( $raw ) ? (int) $raw : 0 );
	}

	// Because one record that always fails must not stop every later sweep.
	private static function failed_on( int $attachment_id, int $failed_before ): void {
		if ( $failed_before === $attachment_id ) {
			delete_option( self::SWEEP_FAILED );
			return;
		}
		update_option( self::SWEEP_FAILED, $attachment_id, false );
		update_option( self::SWEEP_CURSOR, $attachment_id - 1, false );
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, string>
	 */
	private static function active_certificates( array $ids ): array {
		update_meta_cache( 'post', $ids );
		$active = array();
		foreach ( $ids as $attachment_id ) {
			$certificate = Certificates::active_id( $attachment_id );
			if ( null !== $certificate ) {
				$active[ $attachment_id ] = $certificate;
			}
		}
		return $active;
	}

	// Because a backend that fails for one image would fail for the next ones too.
	private function answered( int $attachment_id, string $certificate ): bool {
		try {
			$this->look( $attachment_id, $certificate );
		} catch ( ApiError $error ) {
			return ! $error->is_transient();
		}
		return true;
	}

	private function look( int $attachment_id, string $certificate ): void {
		if ( null !== self::withdrawal( $this->certificates->facts( $certificate ) ) ) {
			self::queue( $attachment_id );
		}
	}

	/**
	 * @return list<int>
	 */
	private static function tested_after( int $after ): array {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT post_id FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d',
				$wpdb->postmeta,
				AttachmentState::TEST_META,
				$after,
				self::SWEEP_WINDOW
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}
}
