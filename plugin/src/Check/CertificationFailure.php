<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\RenderArtwork;
use Hypertyr\Label\ResultLabels;
use Hypertyr\Media\AttachmentState;

final class CertificationFailure {

	private const BACKOFF    = 600;
	private const CLAIM_WAIT = 30;

	/**
	 * @return array<int|string, mixed>
	 */
	public static function record( int $attachment_id, string $id, ApiError|LabelError $error, ?TrustProfile $profile = null ): array {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( ( $test['id'] ?? null ) !== $id ) {
			return $test;
		}
		$raw_attempts = $test['certify_attempts'] ?? 0;
		$attempts     = is_numeric( $raw_attempts ) ? (int) $raw_attempts : 0;
		$delay        = self::retry_delay( $error instanceof ApiError ? $error : null, $attempts );
		if ( $delay > 0 && $attempts < CheckService::CERTIFY_ATTEMPTS ) {
			return self::schedule_retry( $attachment_id, $test, $delay, $profile );
		}
		$failed = array( 'certify_error' => sanitize_key( $error instanceof ApiError ? $error->detail : $error->reason ) ) + $test;
		unset( $failed[ ResultLabels::RENDER_KEY ] );
		return AttachmentState::replace_test( $attachment_id, $test, $failed ) ? $failed : AttachmentState::test( $attachment_id );
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<int|string, mixed>
	 */
	private static function schedule_retry( int $id, array $test, int $delay, ?TrustProfile $profile ): array {
		if ( ! isset( $test[ ResultLabels::RENDER_KEY ] ) && ResultLabels::needs_application( $id, $test ) ) {
			$render = RenderJob::capture( new RenderArtwork( profile: $profile ) );
			if ( null !== $render ) {
				$next = array( ResultLabels::RENDER_KEY => $render ) + $test;
				if ( ! AttachmentState::replace_test( $id, $test, $next ) ) {
					return AttachmentState::test( $id );
				}
				$test = $next;
			}
		}
		Jobs::schedule_certify_retry( $id, $delay );
		return $test;
	}

	// Retry only CERT_PENDING because CERT_CONFLICT is a permanent rejection.
	private static function retry_delay( ?ApiError $error, int $attempts ): int {
		return match ( true ) {
			ApiError::CERT_PENDING === $error?->detail => self::CLAIM_WAIT * 2 ** $attempts,
			true === $error?->is_transient()           => self::BACKOFF * ( $attempts + 1 ),
			default                                    => 0,
		};
	}
}
