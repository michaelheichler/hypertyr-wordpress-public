<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\BulkChecks;
use Hypertyr\Check\CheckSubmission;
use Hypertyr\ErrorReports\FailureWatch;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\LabelService;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;

final class BulkJobRunner {

	/** @param array{kind: string, owner_relabel: bool, version: string, render?: mixed} $job */
	public static function label( int $id, array $job, ?TrustProfile $profile = null ): void {
		$kind = LabelKind::tryFrom( $job['kind'] );
		if ( null === $kind ) {
			return;
		}
		AttachmentState::forget_cached_meta( $id );
		try {
			RenderJob::labels( $job['render'] ?? null, $profile )->apply_if_needed( $id, $kind, $job['version'], $job['owner_relabel'] );
			StepFailures::reset_retries( Jobs::LABEL, $id );
			StepFailures::clear( $id );
		} catch ( CopyChanged ) {
			do_action( 'hypertyr_label_work_superseded', $id, Jobs::LABEL, $job['version'] );
		} catch ( LabelError | ApiError $error ) {
			if ( $error instanceof LabelError && AttachmentWrite::BUSY === $error->reason && StepFailures::can_retry( Jobs::LABEL, $id ) ) {
				as_schedule_single_action( time() + 60, Jobs::LABEL, Jobs::label_args( $id, $job ), Jobs::GROUP );
				return;
			}
			FailureWatch::step_failed( $error );
			StepFailures::record_job( $id, array( 'label' => $job ), $error instanceof ApiError ? $error->user_message() : $error->getMessage() );
		}
	}

	public static function remove( int $id, ?string $expected_version ): void {
		AttachmentState::forget_cached_meta( $id );
		$version = $expected_version ?? RenderVersion::get( $id );
		try {
			LabelService::create()->remove( $id, $version );
			StepFailures::reset_retries( Jobs::REMOVE, $id );
			StepFailures::clear( $id );
		} catch ( CopyChanged ) {
			do_action( 'hypertyr_label_work_superseded', $id, Jobs::REMOVE, $version );
		} catch ( LabelError $error ) {
			if ( AttachmentWrite::BUSY === $error->reason && StepFailures::can_retry( Jobs::REMOVE, $id ) ) {
				as_schedule_single_action( time() + 60, Jobs::REMOVE, array( $id, $version ), Jobs::GROUP );
				return;
			}
			FailureWatch::step_failed( $error );
			StepFailures::record_job( $id, array( 'remove' => array( 'version' => $version ) ), $error->getMessage() );
		}
	}

	public static function test( int $id, bool $publish ): void {
		$step = array( 'test' => array( 'publish_certificate' => $publish ) );
		try {
			BulkChecks::create()->run( $id, $publish );
			StepFailures::reset_retries( Jobs::TEST, $id );
			StepFailures::clear( $id );
		} catch ( LabelError | CopyChanged $error ) {
			if ( ( $error instanceof CopyChanged || AttachmentWrite::BUSY === $error->reason ) && StepFailures::can_retry( Jobs::TEST, $id ) ) {
				as_schedule_single_action( time() + 60, Jobs::TEST, array( $id, $publish ), Jobs::GROUP );
				return;
			}
			FailureWatch::step_failed( $error );
			StepFailures::record_job( $id, $step, $error instanceof LabelError ? $error->getMessage() : __( 'The image changed before the Check could start.', 'hypertyr' ) );
		} catch ( ApiError $error ) {
			// Because the receipt queued a retry, a second job could check twice.
			if ( CheckSubmission::is_waiting( $id ) ) {
				return;
			}
			if ( $error->is_transient() && StepFailures::can_retry( Jobs::TEST, $id ) ) {
				$delay = ApiError::RATE_LIMITED === $error->detail ? max( 30, $error->retry_after ) : 60;
				as_schedule_single_action( time() + $delay, Jobs::TEST, array( $id, $publish ), Jobs::GROUP );
				return;
			}
			if ( ApiError::QUOTA === $error->detail ) {
				as_unschedule_all_actions( Jobs::TEST );
			}
			StepFailures::record_job( $id, $step, $error->user_message() );
		}
	}
}
