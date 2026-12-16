<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\CreditRender;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\Certificates;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\RenderArtwork;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;

final class CreditRenderJobs {

	private const SITE_CHAIN = array( null, 0 );

	public static function publication_key( int $id ): ?string {
		AttachmentState::forget_cached_meta( $id );
		$certificate = Certificates::active_id( $id ) ?? Certificates::linked_id( $id );
		if ( null === $certificate || isset( AttachmentState::test( $id )['withdrawal'] ) || null === AttachmentState::label_state( $id ) ) {
			return null;
		}
		return RenderJob::label_key( $id, $certificate . ':' . RenderVersion::get( $id ) );
	}

	/** @param array<string, mixed>|null $render */
	public static function retry_publication( int $id, ?string $publication, ?array $render, ApiError $error ): bool {
		if ( null === $publication || self::publication_key( $id ) !== $publication || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}
		$render ??= RenderJob::capture();
		if ( null !== $render ) {
			$render['publication'] = $publication;
		}
		self::enqueue( $id, $render, $error );
		return true;
	}

	public static function schedule( ?int $id, ?TrustProfile $profile = null ): void {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$render = RenderJob::capture( new RenderArtwork( profile: $profile ) );
		if ( null === $id ) {
			as_unschedule_all_actions( Jobs::CREDIT_RENDER );
			as_enqueue_async_action( Jobs::CREDIT_RENDER, self::args( null, $render ), Jobs::GROUP );
			return;
		}
		self::enqueue( $id, $render );
	}

	/** @return array<int, mixed> */
	public static function args( ?int $id, mixed $render, int $after = 0 ): array {
		if ( null === $render ) {
			return null === $id ? array( null, $after ) : array( $id );
		}
		return array(
			$id,
			array(
				'after'      => $after,
				'render'     => $render,
				'render_key' => (string) ( $id ?? 0 ),
			),
		);
	}

	private static function enqueue( int $id, mixed $render, ?ApiError $failure = null ): void {
		if ( ! Jobs::pending( Jobs::CREDIT_RENDER, $id ) && ! RenderJob::pending( Jobs::CREDIT_RENDER, (string) $id ) ) {
			StepFailures::reset_retries( Jobs::CREDIT_RENDER, $id );
			if ( null !== $failure ) {
				$window = new RetryWindow( Jobs::CREDIT_RENDER, $id, '' );
				$window->open_attempt();
				self::retry_or_fail( $id, $render, $window, $failure );
				return;
			}
			as_enqueue_async_action( Jobs::CREDIT_RENDER, self::args( $id, $render ), Jobs::GROUP );
		}
	}

	/** @param int|array<string, mixed> $after */
	public static function run( ?int $id, int|array $after, ?TrustProfile $profile = null ): void {
		$render = is_array( $after ) ? ( $after['render'] ?? false ) : RenderJob::capture( new RenderArtwork( profile: $profile ) );
		if ( null === $id ) {
			$cursor = is_array( $after ) ? $after['after'] ?? null : $after;
			if ( is_int( $cursor ) ) {
				self::batch( $cursor, $render );
			}
			return;
		}
		self::render_image( $id, $render, $profile );
	}

	private static function render_image( int $id, mixed $render, ?TrustProfile $profile ): void {
		if ( is_array( $render ) && isset( $render['publication'] ) && self::publication_key( $id ) !== $render['publication'] ) {
			return;
		}
		$window = new RetryWindow( Jobs::CREDIT_RENDER, $id, '' );
		if ( null === $window->open_attempt() ) {
			self::failed( $id, $render, $window->message() );
			return;
		}
		try {
			$complete = CreditRender::attempt( $id, RenderJob::labels( $render, $profile ) );
		} catch ( ApiError $error ) {
			self::retry_or_fail( $id, $render, $window, $error );
			return;
		} catch ( LabelError $error ) {
			self::failed( $id, $render, $error->getMessage() );
			return;
		}
		if ( $complete ) {
			StepFailures::reset_retries( Jobs::CREDIT_RENDER, $id );
			StepFailures::clear( $id );
			return;
		}
		self::retry_or_fail( $id, $render, $window );
	}

	private static function retry_or_fail( int $id, mixed $render, RetryWindow $window, ?ApiError $error = null ): void {
		$message = $error?->user_message() ?? __( 'The download copy could not be updated automatically.', 'hypertyr' );
		$at      = null === $error || $error->is_transient() ? $window->retry_at( max( 60, $error->retry_after ?? 0 ), $message ) : null;
		if ( null !== $at ) {
			as_schedule_single_action( $at, Jobs::CREDIT_RENDER, self::args( $id, $render ), Jobs::GROUP );
			return;
		}
		self::failed( $id, $render, $message );
	}

	private static function failed( int $id, mixed $render, string $message ): void {
		StepFailures::record_job( $id, array( 'credit_render' => array( 'render' => $render ) ), $message );
	}

	private static function batch( int $after, mixed $render ): void {
		$ids = CreditRender::labelled_after( $after );
		foreach ( $ids as $id ) {
			self::enqueue( $id, $render );
		}
		if ( CreditRender::BATCH === count( $ids ) && ! Jobs::pending( Jobs::CREDIT_RENDER, self::SITE_CHAIN ) && ! RenderJob::pending( Jobs::CREDIT_RENDER, '0' ) ) {
			as_enqueue_async_action( Jobs::CREDIT_RENDER, self::args( null, $render, (int) end( $ids ) ), Jobs::GROUP );
		}
	}
}
