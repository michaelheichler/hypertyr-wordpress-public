<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckIdentity;
use Hypertyr\Check\CheckService;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelKind;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Wizard\AttachmentLock;

final class StepRetry {

	private const CLAIM = 'step_retry';

	public static function dispatch( int $id, string $displayed = '', ?TrustProfile $profile = null, string $restart_token = '' ): void {
		if ( ! AttachmentLock::claim( $id, self::CLAIM, 300 ) ) {
			return;
		}
		$token = AttachmentLock::token( $id, self::CLAIM );
		try {
			self::retry_claimed( $id, $displayed, $profile, $restart_token );
		} finally {
			AttachmentLock::release( $id, self::CLAIM, $token );
		}
	}

	private static function retry_claimed( int $id, string $displayed, ?TrustProfile $profile, string $restart_token ): void {
		AttachmentState::forget_cached_meta( $id );
		$failure = StepFailures::stored( $id );
		$kind    = is_string( $failure['kind'] ?? null ) ? $failure['kind'] : '';
		$job     = is_array( $failure['job'] ?? null ) ? $failure['job'] : array();
		$restart = self::restart_requested( $restart_token, $kind, $failure['token'] ?? null );
		self::verify_target( $id, $displayed, $kind, $job );
		$finished = 'link' === $kind
			? self::link( $id, $displayed, $job, $profile, $restart )
			: '' !== $kind && RenderJob::retryable( $job['render'] ?? null, $profile ) && self::retry( $id, $kind, $job );
		if ( $finished ) {
			StepFailures::consume( $id, $failure );
		}
	}

	private static function restart_requested( string $token, string $kind, mixed $stored_token ): bool {
		if ( '' === $token ) {
			return false;
		}
		if ( 'link' !== $kind || $stored_token !== $token ) {
			throw CheckIdentity::replaced();
		}
		return true;
	}

	/** @param array<int|string, mixed> $job */
	private static function verify_target( int $id, string $displayed, string $kind, array $job ): void {
		if ( in_array( $kind, array( 'poll', 'certify', 'link' ), true ) ) {
			if ( '' === $displayed || ( $job['check_id'] ?? null ) !== $displayed ) {
				throw CheckIdentity::replaced();
			}
			CheckIdentity::displayed( $id, $displayed );
		}
		if ( 'link' === $kind && isset( $job['version'] ) && ! LinkRestart::matches( $id, $job ) ) {
			throw CheckIdentity::replaced();
		}
	}

	/**
	 * @param array<int|string, mixed> $job
	 */
	private static function link( int $id, string $displayed, array $job, ?TrustProfile $profile, bool $restart ): bool {
		$render = $job['render'] ?? null;
		if ( $restart ) {
			if ( ! isset( $job['version'] ) || RenderJob::retryable( $render, $profile ) ) {
				throw CheckIdentity::replaced();
			}
			return LinkRestart::start( $id, $displayed, $job, $profile );
		}
		if ( ! RenderJob::retryable( $render, $profile ) ) {
			throw new LabelError( 'result_replaced', esc_html( LinkRestart::message( LinkRestart::available( $id, $profile ) ) ) );
		}
		return ChosenLabels::create( $render, $profile )->link_when_issued( $id, $displayed );
	}

	/** @param array<int|string, mixed> $job */
	private static function retry( int $id, string $kind, array $job ): bool {
		$check_id = is_string( $job['check_id'] ?? null ) ? $job['check_id'] : '';
		return false !== match ( $kind ) {
			'credit_render'  => self::enqueue( Jobs::CREDIT_RENDER, $id, CreditRenderJobs::args( $id, $job['render'] ?? null ) ),
			'watermark'      => self::enqueue( Jobs::RETRY_WATERMARK, $id, array( $id ) ),
			'withdrawn_pill' => Jobs::withdrawal_pending( $id ) || self::enqueue( Jobs::WITHDRAWN_PILL, $id, Jobs::withdrawal_args( $id, $job['render'] ?? null ) ),
			'certify'        => '' !== $check_id ? CheckService::create()->retry_certify( $id, $check_id ) : false,
			'test'           => current_user_can( CheckService::capability() ) && self::retry_test( $id, $job ),
			'label'          => self::label( $id, $job ),
			'remove'         => self::removal( $id, $job ),
			'poll'           => self::poll( $id, $job ),
			default          => false,
		};
	}

	/** @param array<int|string, mixed> $job */
	private static function retry_test( int $id, array $job ): bool {
		$publish = $job['publish_certificate'] ?? Certificates::wants_publication( $id );
		return (bool) CheckService::create()->start_for_hypertyr_label( $id, true === $publish );
	}

	/** @param array<int|string, mixed> $job */
	private static function label( int $id, array $job ): bool {
		$kind    = is_string( $job['kind'] ?? null ) ? $job['kind'] : '';
		$version = $job['version'] ?? null;
		if ( ! is_string( $version ) || null === LabelKind::tryFrom( $kind ) ) {
			return false;
		}
		$label_job = array(
			'kind'          => $kind,
			'owner_relabel' => ! empty( $job['owner_relabel'] ),
			'version'       => $version,
			'render'        => $job['render'] ?? null,
		);
		return RenderVersion::get( $id ) !== $version || self::enqueue( Jobs::LABEL, $id, Jobs::label_args( $id, $label_job ) );
	}

	/** @param array<int|string, mixed> $job */
	private static function removal( int $id, array $job ): bool {
		$version = $job['version'] ?? null;
		return is_string( $version ) && ( RenderVersion::get( $id ) !== $version || self::enqueue( Jobs::REMOVE, $id, array( $id, $version ) ) );
	}

	/** @param array<int|string, mixed> $job */
	private static function poll( int $id, array $job ): bool {
		$test = AttachmentState::test( $id );
		if ( empty( $test['id'] ) || ( $job['check_id'] ?? null ) !== $test['id'] ) {
			return true;
		}
		return match ( CheckStatus::of( $test ) ) {
			CheckStatus::Failed => self::reopen( $id, $test ) && self::enqueue( Jobs::POLL, $id, array( $id ) ),
			CheckStatus::Queued, CheckStatus::Processing => self::enqueue( Jobs::POLL, $id, array( $id ) ),
			default => true,
		};
	}

	/** @param array<int|string, mixed> $failed */
	private static function reopen( int $id, array $failed ): bool {
		$processing = array( 'status' => CheckStatus::Processing->value ) + $failed;
		return AttachmentState::replace_test( $id, $failed, $processing );
	}

	// Because the failed action still runs while it records its failure, only a pending action counts as the retry.
	/** @param array<int|string, mixed> $args */
	private static function enqueue( string $hook, int $id, array $args ): bool {
		if ( Jobs::pending( $hook, $args ) ) {
			return true;
		}
		StepFailures::reset_retries( $hook, $id );
		return 0 < as_enqueue_async_action( $hook, $args, Jobs::GROUP );
	}
}
