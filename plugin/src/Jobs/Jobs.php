<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Analytics\Analytics;
use Hypertyr\Analytics\Reporter;
use Hypertyr\Api\ApiError;
use Hypertyr\Brand\ArtworkSync;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\Certificates;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Connection;
use Hypertyr\ErrorReports\ErrorReport;
use Hypertyr\Events\EventQueue;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\RenderArtwork;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Media\CopySigning;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Protect\MatchingIndexer;
use Hypertyr\Wizard\WizardChecks;

final class Jobs {

	public const GROUP             = 'hypertyr';
	public const POLL              = 'hypertyr_poll_test';
	public const RETRY_WATERMARK   = 'hypertyr_retry_watermark';
	public const RETRY_CERTIFY     = 'hypertyr_retry_certify';
	public const RETRY_LINK        = 'hypertyr_retry_link';
	public const LABEL             = 'hypertyr_label_attachment';
	public const TEST              = 'hypertyr_test_attachment';
	public const REMOVE            = 'hypertyr_remove_label';
	public const FLUSH_EVENTS      = 'hypertyr_flush_events';
	public const ACCOUNT_CHECK     = 'hypertyr_account_check';
	public const INSPECT_UPLOAD    = 'hypertyr_inspect_upload';
	public const WIZARD_CHECK      = 'hypertyr_wizard_check';
	public const WITHDRAWN_PILL    = 'hypertyr_withdrawn_pill';
	public const FLUSH_ANALYTICS   = 'hypertyr_flush_analytics';
	public const HEARTBEAT         = 'hypertyr_analytics_heartbeat';
	public const CREDIT_RENDER     = 'hypertyr_credit_render';
	public const INDEX_HASHES      = 'hypertyr_index_hashes';
	public const SEND_ERRORS       = 'hypertyr_send_error_report';
	public const BULK_TEST_SPACING = 6;
	public const ANALYTICS_DELAY   = 300;

	private static function register_artwork_jobs(): void {
		add_action( ArtworkSchedule::HOOK, array( new ArtworkSync(), 'run' ) );
		add_action(
			ArtworkSchedule::CANCEL,
			static function (): void {
				ArtworkSchedule::cancel();
			}
		);
		add_action( self::LABEL, array( self::class, 'run_label' ), 10, 4 );
		add_action( self::WITHDRAWN_PILL, array( WithdrawnPills::class, 'run' ), 10, 2 );
		add_action( self::CREDIT_RENDER, array( self::class, 'run_credit_render' ), 10, 2 );
	}

	public static function register(): void {
		self::register_artwork_jobs();
		add_action( \Hypertyr\Check\CheckSubmission::INSTALL, array( \Hypertyr\Check\CheckSubmission::class, 'retry' ), 10, 2 );
		add_action( self::POLL, array( self::class, 'run_poll' ) );
		add_action( self::RETRY_WATERMARK, array( self::class, 'run_retry_watermark' ) );
		add_action( self::RETRY_CERTIFY, array( self::class, 'run_retry_certify' ) );
		add_action( self::RETRY_LINK, array( self::class, 'run_retry_link' ) );
		add_action( self::TEST, array( self::class, 'run_test' ), 10, 2 );
		add_action( self::REMOVE, array( self::class, 'run_remove' ), 10, 2 );
		add_action( self::FLUSH_EVENTS, array( self::class, 'run_flush' ) );
		add_action( self::ACCOUNT_CHECK, array( self::class, 'run_account_check' ) );
		add_action( self::INSPECT_UPLOAD, array( self::class, 'run_inspect_upload' ) );
		add_action( self::INDEX_HASHES, array( self::class, 'run_index_hashes' ) );
		add_action( self::WIZARD_CHECK, array( WizardChecks::class, 'run' ) );
		add_action( self::FLUSH_ANALYTICS, array( self::class, 'run_flush_analytics' ), 10, 0 );
		add_action( self::HEARTBEAT, array( self::class, 'run_heartbeat' ) );
		add_action( self::SEND_ERRORS, array( self::class, 'run_send_errors' ), 10, 0 );
		add_action( 'add_attachment', array( self::class, 'queue_inspect_upload' ) );
		add_action( 'init', array( self::class, 'schedule_heartbeat' ) );
	}

	public static function schedule_analytics_flush(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::FLUSH_ANALYTICS, array(), self::GROUP ) ) {
			as_schedule_single_action( time() + self::ANALYTICS_DELAY, self::FLUSH_ANALYTICS, array(), self::GROUP );
		}
	}

	public static function schedule_heartbeat(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HEARTBEAT, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HEARTBEAT, array(), self::GROUP );
		}
	}

	public static function run_flush_analytics(): void {
		Reporter::flush();
	}

	public static function run_send_errors(): void {
		ErrorReport::send_automatic();
	}

	public static function run_heartbeat(): void {
		Analytics::record( 'heartbeat' );
		Reporter::flush();
		ErrorReport::send_automatic();
	}

	public static function queue_index_hashes( int $attachment_id ): bool {
		return MatchingIndexer::enqueue( $attachment_id );
	}

	public static function run_index_hashes( int $attachment_id ): void {
		MatchingIndexer::create()->run_opted_in_index( $attachment_id );
	}

	public static function pending_total(): int {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}
		return self::pending_count( array() );
	}

	/** @param array{hook?: string, args?: array<int|string, mixed>, per_page?: int} $filter */
	private static function pending_count( array $filter ): int {
		$query = $filter + array(
			'status'   => \ActionScheduler_Store::STATUS_PENDING,
			'group'    => self::GROUP,
			'per_page' => 1000,
		);
		return count( as_get_scheduled_actions( $query, 'ids' ) );
	}

	public static function schedule_recurring(): void {
		if ( ! wp_next_scheduled( self::FLUSH_EVENTS ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::FLUSH_EVENTS );
		}
		if ( ! wp_next_scheduled( self::ACCOUNT_CHECK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::ACCOUNT_CHECK );
		}
	}

	public static function unschedule_all(): void {
		ArtworkSchedule::cancel();
		wp_clear_scheduled_hook( self::FLUSH_EVENTS );
		wp_clear_scheduled_hook( self::ACCOUNT_CHECK );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}

	public static function schedule_poll( int $attachment_id, int $delay ): void {
		self::once( self::POLL, $attachment_id, $delay );
	}

	public static function schedule_watermark_retry( int $attachment_id, int $delay ): void {
		self::once( self::RETRY_WATERMARK, $attachment_id, $delay );
	}

	public static function schedule_certify_retry( int $attachment_id, int $delay ): void {
		self::once( self::RETRY_CERTIFY, $attachment_id, $delay );
	}

	public static function schedule_link_retry( int $attachment_id, int $delay ): void {
		self::once( self::RETRY_LINK, $attachment_id, $delay );
	}

	/** @param array<int|string, int|string> $attachment_ids */
	public static function queue_labels( array $attachment_ids, LabelKind $kind, bool $owner_relabel = false, ?RenderArtwork $artwork = null ): int {
		$artwork ??= new RenderArtwork();
		$render    = array() === $attachment_ids || $artwork->paid_only() ? null : RenderJob::capture( $artwork );
		foreach ( $attachment_ids as $attachment_id ) {
			$id   = (int) $attachment_id;
			$args = self::label_args(
				$id,
				array(
					'kind'          => $kind->value,
					'owner_relabel' => $owner_relabel,
					'version'       => RenderVersion::get( $id ),
					'render'        => $render,
				)
			);
			StepFailures::reset_retries( self::LABEL, $id );
			as_enqueue_async_action( self::LABEL, $args, self::GROUP );
		}
		return count( $attachment_ids );
	}

	/**
	 * @param array{kind: string, owner_relabel?: bool, version?: string, render?: mixed} $job
	 * @return array{0: int, 1: string}|array{0: int, 1: string, 2: bool, 3: string|array<string, mixed>}
	 */
	public static function label_args( int $attachment_id, array $job ): array {
		$owner_relabel = ! empty( $job['owner_relabel'] );
		$version       = $job['version'] ?? '';
		if ( isset( $job['render'] ) ) {
			$version = array(
				'version'    => $version,
				'render'     => $job['render'],
				'render_key' => RenderJob::label_key( $attachment_id, $version ),
			);
		}
		return match ( true ) {
			$owner_relabel, '' !== $version => array( $attachment_id, $job['kind'], $owner_relabel, $version ),
			default => array( $attachment_id, $job['kind'] ),
		};
	}

	public static function queue_wizard_check( int $attachment_id ): void {
		as_enqueue_async_action( self::WIZARD_CHECK, array( $attachment_id ), self::GROUP );
	}

	public static function retry_wizard_check( int $attachment_id, int $delay ): void {
		self::once( self::WIZARD_CHECK, $attachment_id, $delay );
	}

	public static function queue_withdrawn_pill( int $attachment_id, ?TrustProfile $profile = null ): void {
		if ( ! self::withdrawal_pending( $attachment_id ) ) {
			StepFailures::reset_retries( self::WITHDRAWN_PILL, $attachment_id );
			$render = RenderJob::capture( new RenderArtwork( profile: $profile ) );
			as_enqueue_async_action( self::WITHDRAWN_PILL, self::withdrawal_args( $attachment_id, $render ), self::GROUP );
		}
	}

	public static function retry_withdrawn_pill( int $attachment_id, int $delay, mixed $render = null ): void {
		if ( ! self::withdrawal_pending( $attachment_id ) ) {
			as_schedule_single_action( time() + $delay, self::WITHDRAWN_PILL, self::withdrawal_args( $attachment_id, $render ), self::GROUP );
		}
	}

	public static function withdrawal_pending( int $id ): bool {
		return self::pending( self::WITHDRAWN_PILL, $id ) || RenderJob::pending( self::WITHDRAWN_PILL, (string) $id );
	}

	/** @return array<int, mixed> */
	public static function withdrawal_args( int $id, mixed $render ): array {
		if ( null === $render ) {
			return array( $id );
		}
		if ( is_array( $render ) ) {
			$render['render_key'] = (string) $id;
		}
		return array( $id, $render );
	}

	/** @param array<int|string, int|string> $attachment_ids */
	public static function queue_removals( array $attachment_ids ): int {
		foreach ( $attachment_ids as $attachment_id ) {
			$id = (int) $attachment_id;
			StepFailures::reset_retries( self::REMOVE, $id );
			as_enqueue_async_action( self::REMOVE, array( $id, RenderVersion::get( $id ) ), self::GROUP );
		}
		return count( $attachment_ids );
	}

	/** @param array<int|string, int|string> $attachment_ids */
	public static function queue_tests( array $attachment_ids, bool $publish = true ): int {
		$queued = 0;
		foreach ( array_values( $attachment_ids ) as $index => $attachment_id ) {
			$id = (int) $attachment_id;
			if ( self::test_pending( $id ) ) {
				continue;
			}
			$args = array( $id, $publish && Certificates::for_new_check( $id ) );
			StepFailures::reset_retries( self::TEST, $id );
			if ( as_schedule_single_action( time() + $index * self::BULK_TEST_SPACING, self::TEST, $args, self::GROUP ) ) {
				++$queued;
			}
		}
		return $queued;
	}

	public static function test_pending( int $id ): bool {
		return self::pending( self::TEST, $id )
			|| self::pending( self::TEST, array( $id, true ) )
			|| self::pending( self::TEST, array( $id, false ) );
	}

	/** @return array{labels: int, tests: int} */
	public static function pending_bulk(): array {
		return array(
			'labels' => self::pending_count( array( 'hook' => self::LABEL ) ) + self::pending_count( array( 'hook' => self::REMOVE ) ),
			'tests'  => self::pending_count( array( 'hook' => self::TEST ) ),
		);
	}

	public static function cancel_for_attachment( int $attachment_id ): void {
		foreach ( array( true, false ) as $publish ) {
			as_unschedule_all_actions( self::TEST, array( $attachment_id, $publish ), self::GROUP );
		}
		foreach ( array( self::RETRY_WATERMARK, self::RETRY_CERTIFY, self::RETRY_LINK, self::TEST ) as $hook ) {
			as_unschedule_all_actions( $hook, array( $attachment_id ), self::GROUP );
		}
	}

	public static function run_poll( int $attachment_id ): void {
		RetryJobs::poll( $attachment_id );
	}

	/** @param array<string, ?string> $names */
	public static function settle_copy_signing( array $names, CopySigning $run ): void {
		RetryJobs::settle_copy_signing( $names, $run );
	}

	public static function run_retry_watermark( int $attachment_id ): void {
		RetryJobs::watermark( $attachment_id );
	}

	public static function run_retry_certify( int $attachment_id ): void {
		RetryJobs::certify( $attachment_id );
	}

	public static function run_retry_link( int $attachment_id, ?TrustProfile $profile = null ): void {
		RetryJobs::link( $attachment_id, $profile );
	}

	/** @param string|array<string, mixed>|null $expected_version */
	public static function run_label( int $attachment_id, string $kind, bool $owner_relabel = false, string|array|null $expected_version = null, ?TrustProfile $profile = null ): void {
		if ( is_array( $expected_version ) ) {
			$version = $expected_version['version'] ?? null;
			if ( ! is_string( $version ) ) {
				return;
			}
			$render = $expected_version['render'] ?? false;
		} else {
			$version = $expected_version ?? '';
			$artwork = new RenderArtwork( profile: $profile );
			$render  = $artwork->paid_only() ? null : RenderJob::capture( $artwork );
		}
		$job = array(
			'kind'          => $kind,
			'owner_relabel' => $owner_relabel,
			'version'       => $version,
			'render'        => $render,
		);
		BulkJobRunner::label( $attachment_id, $job, $profile );
	}

	public static function run_remove( int $attachment_id, ?string $expected_version = null ): void {
		BulkJobRunner::remove( $attachment_id, $expected_version );
	}

	public static function run_test( int $attachment_id, ?bool $publish = null ): void {
		// Because older scheduled jobs carry only the attachment ID.
		BulkJobRunner::test( $attachment_id, $publish ?? Certificates::wants_publication( $attachment_id ) );
	}

	public static function run_flush(): void {
		if ( Connection::is_usable() ) {
			EventQueue::flush();
		}
	}

	public static function run_account_check(): void {
		try {
			Connection::refresh();
		} catch ( ApiError ) {
			self::schedule_confirmation();
			return;
		}
		Config::refresh();
		if ( Connection::is_usable() ) {
			WithdrawnPills::create()->sweep();
		}
	}

	// Because paid features wait for the account, the daily check is too late.
	public static function schedule_confirmation(): void {
		if ( Connection::is_unconfirmed() && ! self::pending( self::ACCOUNT_CHECK, array() ) ) {
			$age = time() - Connection::summary()['connected_at'];
			as_schedule_single_action( time() + min( HOUR_IN_SECONDS, max( MINUTE_IN_SECONDS, $age ) ), self::ACCOUNT_CHECK, array(), self::GROUP );
		}
	}

	public static function queue_inspect_upload( int $attachment_id ): void {
		self::run_inspect_upload( $attachment_id );
	}

	public static function run_inspect_upload( int $attachment_id ): void {
		if ( UploadInspection::wants( $attachment_id ) ) {
			UploadInspection::create()->run( $attachment_id );
		}
	}

	public static function certify_retry_pending( int $attachment_id ): bool {
		return self::pending( self::RETRY_CERTIFY, $attachment_id );
	}

	public static function cancel_certify_retry( int $attachment_id ): void {
		as_unschedule_all_actions( self::RETRY_CERTIFY, array( $attachment_id ), self::GROUP );
	}

	/** @param int|array<int|string, mixed> $args */
	public static function pending( string $hook, int|array $args ): bool {
		return 0 !== self::pending_count(
			array(
				'hook'     => $hook,
				'args'     => is_array( $args ) ? $args : array( $args ),
				'per_page' => 1,
			)
		);
	}

	public static function schedule_credit_render( ?int $attachment_id, ?TrustProfile $profile = null ): void {
		CreditRenderJobs::schedule( $attachment_id, $profile );
	}

	/** @param int|array<string, mixed> $after */
	public static function run_credit_render( ?int $attachment_id = null, int|array $after = 0, ?TrustProfile $profile = null ): void {
		CreditRenderJobs::run( $attachment_id, $after, $profile );
	}

	private static function once( string $hook, int $attachment_id, int $delay ): void {
		if ( ! self::pending( $hook, $attachment_id ) ) {
			as_schedule_single_action( time() + $delay, $hook, array( $attachment_id ), self::GROUP );
		}
	}
}
