<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\CheckService;
use Hypertyr\ErrorReports\FailureWatch;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\CopySigning;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\RenderVersion;

final class RetryJobs {

	public static function poll( int $id ): void {
		$failure  = StepFailures::stored( $id );
		$raw_id   = AttachmentState::test( $id )['id'] ?? null;
		$check_id = is_string( $raw_id ) ? $raw_id : '';
		try {
			CheckService::create()->poll( $id );
			StepFailures::consume( $id, $failure );
		} catch ( ApiError | LabelError $error ) {
			if ( $error instanceof LabelError && \Hypertyr\Label\AttachmentWrite::BUSY === $error->reason ) {
				Jobs::schedule_poll( $id, 10 );
				return;
			}
			self::failure( $id, array( 'poll' => array( 'check_id' => $check_id ) ), $error );
		}
	}

	/** @param array<string, ?string> $names */
	public static function settle_copy_signing( array $names, CopySigning $run ): void {
		AttachmentState::forget_cached_meta( $run->id );
		$raw_meta = wp_get_attachment_metadata( $run->id, true );
		if ( DownloadRendition::names( is_array( $raw_meta ) ? $raw_meta : array() ) !== $names ) {
			return;
		}
		$reason = $run->reason();
		if ( null === $reason ) {
			StepFailures::reset_retries( Jobs::RETRY_WATERMARK, $run->id );
			if ( 'watermark' === ( StepFailures::get( $run->id )['kind'] ?? '' ) ) {
				StepFailures::clear( $run->id );
			}
			return;
		}
		if ( Jobs::pending( Jobs::RETRY_WATERMARK, $run->id ) ) {
			return;
		}
		$file   = $names[ DownloadRendition::FILE ] ?? null;
		$window = new RetryWindow( Jobs::RETRY_WATERMARK, $run->id, is_string( $file ) ? $file : '' );
		$at     = $window->retry_at( max( 60, $run->retry_after() ), $reason );
		if ( null !== $at ) {
			Jobs::schedule_watermark_retry( $run->id, max( 0, $at - time() ) );
			return;
		}
		StepFailures::record( $run->id, 'watermark', '' !== $reason ? $reason : $window->message() );
	}

	public static function watermark( int $id ): void {
		$state = AttachmentState::label_state( $id );
		if ( null === $state || isset( AttachmentState::test( $id )['withdrawal'] ) ) {
			return;
		}
		try {
			$raw_meta = wp_get_attachment_metadata( $id, true );
			$names    = DownloadRendition::names( is_array( $raw_meta ) ? $raw_meta : array() );
			DownloadRendition::sign_copies( $id, $state, $names );
			RenderVersion::invalidate_pages( $id, RenderVersion::get( $id ) );
		} catch ( LabelError | ApiError $error ) {
			self::failure( $id, array( 'watermark' => array() ), $error );
		}
	}

	public static function certify( int $id ): void {
		$failure  = StepFailures::stored( $id );
		$raw_id   = AttachmentState::test( $id )['id'] ?? null;
		$check_id = is_string( $raw_id ) ? $raw_id : '';
		try {
			CheckService::create()->retry_certify( $id, $check_id );
			StepFailures::consume( $id, $failure );
		} catch ( ApiError | LabelError $error ) {
			self::failure( $id, array( 'certify' => array( 'check_id' => $check_id ) ), $error );
		}
	}

	public static function link( int $id, ?TrustProfile $profile = null ): void {
		AttachmentState::forget_cached_meta( $id );
		$failure  = StepFailures::stored( $id );
		$check    = AttachmentState::test( $id );
		$check_id = $check['id'] ?? null;
		if ( empty( $check[ ChosenLabels::WAITING_KEY ] ) || ! is_string( $check_id ) || '' === $check_id ) {
			return;
		}
		$render  = array_key_exists( ChosenLabels::RENDER_KEY, $check ) ? ( $check[ ChosenLabels::RENDER_KEY ] ?? false ) : null;
		$version = RenderVersion::get( $id );
		try {
			if ( ChosenLabels::create( $render, $profile )->link_when_issued( $id, $check_id ) ) {
				StepFailures::consume( $id, $failure );
			}
		} catch ( LabelError | ApiError $error ) {
			if ( $error instanceof LabelError ) {
				$check = LinkRestart::stop( $id, $check, $version );
				if ( null === $check ) {
					return;
				}
			}
			self::failure( $id, array( 'link' => self::link_job( $check, $render, $version ) ), $error );
		}
	}

	/**
	 * @param array<int|string, mixed> $check
	 * @return array<string, mixed>
	 */
	private static function link_job( array $check, mixed $render, string $version ): array {
		return array(
			'check_id'       => $check['id'],
			'render'         => $render,
			'version'        => $version,
			'owner_override' => $check['owner_override'] ?? null,
			'chosen_label'   => $check['chosen_label'] ?? null,
		);
	}

	/** @param non-empty-array<string, array<string, mixed>> $step */
	private static function failure( int $id, array $step, ApiError|LabelError $error ): void {
		FailureWatch::step_failed( $error );
		StepFailures::record_job( $id, $step, $error instanceof ApiError ? $error->user_message() : $error->getMessage() );
	}
}
