<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\Certificates;
use Hypertyr\Wizard\WizardImage;

final class ResultLabels {

	public const RENDER_KEY = 'certify_render';

	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function needs_application( int $attachment_id, array $test ): bool {
		$choices = ResultTier::choices_for( $test );
		if ( 1 !== count( $choices ) || ! empty( $test['stale'] ) || ! empty( $test['owner_override'] ) ) {
			return false;
		}
		if ( Certificates::wants_publication( $attachment_id ) && false === ( $test['published'] ?? true ) ) {
			return true;
		}
		$state = AttachmentState::label_state( $attachment_id );
		if ( ResultTier::VERIFIED_PILL === $choices[0] ) {
			return 'authentic' !== ( $state?->placement['verified_pill'] ?? null );
		}
		$detect = ResultTier::VARIANT_HYPERTYR === ResultTier::label_variant_for( $test );
		return $choices[0] !== $state?->kind->value || empty( $state?->placement['detect'] ) === $detect;
	}

	public static function apply( int $attachment_id, ?TrustProfile $profile = null ): void {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( ! self::needs_application( $attachment_id, $test ) ) {
			return;
		}
		$check_id = is_string( $test['id'] ?? null ) ? $test['id'] : '';
		$render   = $test[ self::RENDER_KEY ] ?? RenderJob::capture_required( $profile );
		try {
			$state = self::apply_choice( $attachment_id, $test, $check_id, $render, $profile );
		} catch ( ApiError $error ) {
			self::remember_retry( $attachment_id, $check_id, $render );
			throw $error;
		} catch ( CopyChanged | LabelError $error ) {
			if ( $error instanceof LabelError && AttachmentWrite::BUSY !== $error->reason ) {
				throw $error;
			}
			if ( self::remember_retry( $attachment_id, $check_id, $render ) ) {
				Jobs::schedule_certify_retry( $attachment_id, 60 );
			}
			return;
		}
		if ( isset( $test[ self::RENDER_KEY ] ) ) {
			self::forget_retry( $attachment_id, $check_id, $render );
		}
		if ( $state instanceof LabelState && WizardImage::is_open( $attachment_id ) ) {
			WizardImage::settle( $attachment_id, WizardImage::LABELLED );
		}
	}

	/** @param array<int|string, mixed> $test */
	private static function apply_choice( int $id, array $test, string $check_id, mixed $render, ?TrustProfile $profile ): ?LabelState {
		$choice = ResultTier::choices_for( $test )[0];
		if ( ResultTier::VERIFIED_PILL === $choice ) {
			return '' !== $check_id ? VerifiedPills::create( $render, $profile )->certify_for_check( $id, $check_id ) : null;
		}
		$request = LabelRequest::of( LabelKind::from( $choice ) )->with_detect();
		return ChosenLabels::create( $render, $profile )->apply( $id, $request, ResultTier::of( $test ), $test );
	}

	private static function remember_retry( int $id, string $check_id, mixed $render ): bool {
		AttachmentState::forget_cached_meta( $id );
		$current = AttachmentState::test( $id );
		if ( '' === $check_id || ( $current['id'] ?? null ) !== $check_id || ! empty( $current['owner_override'] ) ) {
			return false;
		}
		if ( null === $render || isset( $current[ self::RENDER_KEY ] ) ) {
			return true;
		}
		return AttachmentState::replace_test( $id, $current, array( self::RENDER_KEY => $render ) + $current );
	}

	private static function forget_retry( int $id, string $check_id, mixed $render ): void {
		AttachmentState::forget_cached_meta( $id );
		$current = AttachmentState::test( $id );
		if ( ( $current['id'] ?? null ) === $check_id && ( $current[ self::RENDER_KEY ] ?? null ) === $render ) {
			$next = $current;
			unset( $next[ self::RENDER_KEY ] );
			AttachmentState::replace_test( $id, $current, $next );
		}
	}
}
