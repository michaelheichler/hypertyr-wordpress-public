<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

use Hypertyr\Api\ApiError;
use Hypertyr\Connection\Connection;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelService;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckService;
use Hypertyr\Check\CheckStatus;

final class WizardChecks {

	public const META                = '_hypertyr_wizard_check';
	public const REQUESTED_META      = '_hypertyr_wizard_check_requested';
	public const OWNER_OVERRIDE_META = '_hypertyr_wizard_owner_override';
	public const QUEUED              = 'queued';
	public const RUNNING             = 'running';
	public const RESULT              = 'result';
	public const SHORTFALL           = 'shortfall';
	public const FAILED              = 'failed';
	public const LOCK                = 'wizard_checking';
	private const LOCK_SECONDS       = 300;
	private const ADVANCE_PER_READ   = 2;
	private const RETRY_DELAY        = 60;
	private const GIVE_UP_DAYS       = 1;

	public static function can_queue( int $attachment_id ): bool {
		return AttachmentState::is_supported_image( $attachment_id )
			&& ! self::is_requested( $attachment_id )
			&& array() === AttachmentState::test( $attachment_id );
	}

	public static function is_requested( int $attachment_id ): bool {
		return self::QUEUED === self::mark( $attachment_id );
	}

	public static function owner_changed_label( int $attachment_id, bool $label_applied = true ): void {
		if ( $label_applied ) {
			WithdrawnPills::owner_relabelled( $attachment_id );
		}
		if ( self::is_requested( $attachment_id ) && array() === AttachmentState::test( $attachment_id ) ) {
			update_post_meta( $attachment_id, self::OWNER_OVERRIDE_META, true );
		}
	}

	public static function queue( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::OWNER_OVERRIDE_META );
		update_post_meta( $attachment_id, self::META, self::QUEUED );
		update_post_meta( $attachment_id, self::REQUESTED_META, time() );
		Jobs::queue_wizard_check( $attachment_id );
	}

	// Because a queued Check spends its Quota only once its job submits it.
	public static function waiting_in( WizardSession $session ): int {
		return count( array_filter( $session->image_ids(), static fn ( int $id ): bool => self::QUEUED === self::mark( $id ) && array() === AttachmentState::test( $id ) ) );
	}

	public static function run( int $attachment_id ): void {
		if ( self::QUEUED !== self::mark( $attachment_id ) || array() !== AttachmentState::test( $attachment_id ) ) {
			return;
		}
		if ( ! AttachmentLock::claim( $attachment_id, self::LOCK, self::LOCK_SECONDS ) ) {
			return;
		}
		try {
			self::run_claimed( $attachment_id );
		} finally {
			AttachmentLock::release( $attachment_id, self::LOCK );
		}
	}

	// Because the wizard shows Results sooner than the background queue runs.
	/**
	 * @param list<int> $attachment_ids
	 */
	public static function advance( array $attachment_ids ): void {
		$running = array_filter( $attachment_ids, static fn ( int $id ): bool => WizardImage::is_open( $id ) && self::RUNNING === self::state( $id ) );
		foreach ( array_slice( $running, 0, self::ADVANCE_PER_READ ) as $id ) {
			if ( array() === AttachmentState::test( $id ) ) {
				self::run( $id );
				continue;
			}
			try {
				CheckService::create()->refresh_if_due( $id );
			} catch ( ApiError ) {
				continue;
			}
		}
	}

	private static function run_claimed( int $attachment_id ): void {
		if ( array() !== AttachmentState::test( $attachment_id ) ) {
			return;
		}
		if ( WizardImage::is_inspecting( $attachment_id ) ) {
			WizardImage::inspect( UploadInspection::create(), $attachment_id );
		}
		if ( WizardImage::is_inspecting( $attachment_id ) ) {
			self::retry_or_fail( $attachment_id, self::RETRY_DELAY );
			return;
		}
		try {
			self::start( $attachment_id );
		} catch ( ApiError $error ) {
			if ( $error->is_transient() ) {
				self::retry_or_fail( $attachment_id, max( self::RETRY_DELAY, $error->retry_after ) );
				return;
			}
			if ( ApiError::QUOTA === $error->detail ) {
				self::used_up();
			}
			update_post_meta( $attachment_id, self::META, ApiError::QUOTA === $error->detail ? self::SHORTFALL : self::FAILED );
		} catch ( LabelError | CopyChanged $error ) {
			if ( $error instanceof CopyChanged || AttachmentWrite::BUSY === $error->reason ) {
				self::retry_or_fail( $attachment_id, self::RETRY_DELAY );
				return;
			}
			update_post_meta( $attachment_id, self::META, self::FAILED );
		}
	}

	public static function state( int $attachment_id ): ?string {
		$mark = self::mark( $attachment_id );
		if ( self::QUEUED !== $mark ) {
			return $mark;
		}
		$test   = CheckService::give_up_if_overdue( $attachment_id );
		$status = CheckStatus::of( $test );
		if ( null === $status || $status->is_pending() ) {
			return self::RUNNING;
		}
		$tier = ResultTier::of( $test );
		if ( CheckStatus::Failed === $status || null === $tier || ! empty( $test['stale'] ) ) {
			return self::FAILED;
		}
		if ( ! CheckService::verified_pill_alone( $attachment_id, $test ) || self::has_verified_pill( $attachment_id ) ) {
			return self::RESULT;
		}
		return empty( $test['certify_error'] ) ? self::RUNNING : self::FAILED;
	}

	private static function has_verified_pill( int $attachment_id ): bool {
		return null !== ( AttachmentState::label_state( $attachment_id )?->placement['verified_pill'] ?? null );
	}

	// Because only a Result may replace a Label set before the Check.
	private static function start( int $attachment_id ): void {
		$preselected = AttachmentState::provenance( $attachment_id )->suggested_kind();
		if ( null !== $preselected && null === AttachmentState::label_state( $attachment_id ) && ! get_post_meta( $attachment_id, self::OWNER_OVERRIDE_META, true ) ) {
			LabelService::create()->apply_if_needed( $attachment_id, $preselected );
		}
		CheckService::create()->start_for_hypertyr_label( $attachment_id );
	}

	// Because the stored Quota would keep offering Checks the backend refuses.
	private static function used_up(): void {
		Connection::update_quota( array( 'remaining' => 0 ) );
		CheckOffer::hold();
	}

	private static function retry_or_fail( int $attachment_id, int $delay ): void {
		$raw       = get_post_meta( $attachment_id, self::REQUESTED_META, true );
		$requested = is_int( $raw ) || is_numeric( $raw ) ? (int) $raw : 0;
		$since     = $requested ? $requested : (int) get_post_time( 'U', true, $attachment_id );
		if ( $since < time() - self::GIVE_UP_DAYS * DAY_IN_SECONDS ) {
			update_post_meta( $attachment_id, self::META, self::FAILED );
			return;
		}
		Jobs::retry_wizard_check( $attachment_id, $delay );
	}

	private static function mark( int $attachment_id ): ?string {
		$mark = get_post_meta( $attachment_id, self::META, true );
		return in_array( $mark, array( self::QUEUED, self::SHORTFALL, self::FAILED ), true ) ? $mark : null;
	}
}
