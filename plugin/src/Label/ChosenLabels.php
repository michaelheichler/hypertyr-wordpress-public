<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckService;

final class ChosenLabels {

	public const WAITING_KEY    = 'link_attempts';
	public const RENDER_KEY     = 'link_render';
	private const CLAIM_WAIT    = 30;
	private const LINK_ATTEMPTS = 5;

	public function __construct(
		private readonly LabelService $labels,
		private readonly Certificates $certificates,
		private readonly CheckService $tests,
		private readonly mixed $render = null,
		private readonly ?RenderArtwork $artwork = null
	) {}

	public static function create( mixed $render = null, ?TrustProfile $profile = null ): self {
		$artwork = null === $render ? new RenderArtwork( profile: $profile ) : null;
		$labels  = null === $artwork ? RenderJob::labels( $render, $profile ) : LabelService::create( $artwork );
		return new self( $labels, Certificates::create(), CheckService::create(), $render, $artwork );
	}

	/**
	 * @param array<int|string, mixed>|null $check
	 */
	public function apply_for_result( int $attachment_id, LabelRequest $request, ?array $check = null ): LabelState {
		AttachmentState::forget_cached_meta( $attachment_id );
		$check ??= AttachmentState::test( $attachment_id );
		$tier    = empty( $check['stale'] ) ? ResultTier::of( $check ) : null;
		if ( true !== $tier?->offers( $request->placement->kind->value ) ) {
			throw new LabelError( 'not_offered', esc_html__( 'This Result offers other Labels.', 'hypertyr' ) );
		}
		return $this->apply( $attachment_id, $request, $tier, $check );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	// Because the Diffuse Certificate must name the Label the panel picker sets.
	public function apply_from_panel( int $attachment_id, LabelRequest $request, array $check ): LabelState {
		return empty( $check['stale'] ) && ResultTier::Diffuse === ResultTier::of( $check )
			? $this->apply( $attachment_id, $request, ResultTier::Diffuse, $check )
			: $this->labels->apply( $attachment_id, $request, check: $check );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	// Because a Label that Inspection blocks must declare nothing to the Certificate.
	public function apply( int $attachment_id, LabelRequest $request, ?ResultTier $tier, array $check ): LabelState {
		if ( null !== $tier && ResultTier::VARIANT_HYPERTYR === ResultTier::label_variant_for( $check ) ) {
			$request = $request->with_detect();
		}
		$current  = AttachmentWrite::read( $attachment_id, static fn () => self::matching_label( $attachment_id, $request, $check ) );
		$result   = $current ?? $this->labels->apply( $attachment_id, $request, check: $check );
		$check_id = is_string( $check['id'] ?? null ) ? $check['id'] : '';
		if ( null !== $tier && ( '' === $check_id || ! $this->link_when_issued( $attachment_id, $check_id ) ) ) {
			throw new CopyChanged();
		}
		return $result;
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	private static function matching_label( int $id, LabelRequest $request, array $check ): ?LabelState {
		$current = AttachmentState::label_state( $id );
		if ( AttachmentState::test( $id ) !== $check ) {
			throw new CopyChanged();
		}
		return $current?->kind === $request->placement->kind
			&& null === ( $current->placement['verified_pill'] ?? null )
			&& ! empty( $current->placement['detect'] ) === $request->placement->detect ? $current : null;
	}

	// Because the backend refuses a declaration while it issues the Certificate.
	public function link_when_issued( int $attachment_id, string $check_id ): bool {
		AttachmentState::forget_cached_meta( $attachment_id );
		$check = AttachmentState::test( $attachment_id );
		if ( ( $check['id'] ?? null ) !== $check_id ) {
			return false;
		}
		try {
			if ( ! $this->link( $attachment_id, $check ) ) {
				return false;
			}
		} catch ( ApiError $error ) {
			return $this->handle_link_error( $attachment_id, $check, $error );
		}
		return self::wait( $attachment_id, $check_id, 0 );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	private function handle_link_error( int $id, array $check, ApiError $error ): bool {
		$check_id = is_string( $check['id'] ?? null ) ? $check['id'] : '';
		if ( ApiError::CERT_PENDING !== $error->detail ) {
			if ( '' !== $check_id ) {
				self::wait( $id, $check_id, 0 );
			}
			throw $error;
		}
		if ( '' === $check_id ) {
			return false;
		}
		return $this->schedule_link( $id, $check_id, self::int_val( $check[ self::WAITING_KEY ] ?? 0 ) );
	}

	private function schedule_link( int $id, string $check_id, int $attempts ): bool {
		if ( $attempts >= self::LINK_ATTEMPTS ) {
			return self::wait( $id, $check_id, 0 );
		}
		$render = $this->render ?? RenderJob::capture( $this->artwork );
		if ( ! self::wait( $id, $check_id, $attempts + 1, $render ) ) {
			return false;
		}
		Jobs::schedule_link_retry( $id, self::CLAIM_WAIT * 2 ** $attempts );
		return true;
	}

	private static function wait( int $attachment_id, string $check_id, int $attempts, mixed $render = null ): bool {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( ( $test['id'] ?? null ) !== $check_id ) {
			return false;
		}
		$next = $test;
		unset( $next[ self::WAITING_KEY ], $next[ self::RENDER_KEY ] );
		if ( $attempts > 0 ) {
			$next[ self::WAITING_KEY ] = $attempts;
			if ( null !== $render ) {
				$next[ self::RENDER_KEY ] = $render;
			}
		}
		return $next === $test || AttachmentState::replace_test( $attachment_id, $test, $next );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	// Because the declaration must name the Label that sits on the image.
	private function link( int $attachment_id, array $check ): bool {
		if ( ! empty( $check['stale'] ) || null === ResultTier::of( $check ) ) {
			return true;
		}
		$check_id = is_string( $check['id'] ?? null ) ? $check['id'] : '';
		if ( '' === $check_id ) {
			return false;
		}
		if ( ResultTier::VARIANT_CREATOR !== ResultTier::label_variant_for( $check ) ) {
			return $this->certify_and_publish( $attachment_id, $check_id, null );
		}
		$chosen   = AttachmentState::label_state( $attachment_id )?->kind;
		$declared = $check['chosen_label'] ?? null;
		if ( null !== $declared && $chosen?->value !== $declared ) {
			return true;
		}
		return $this->certify_and_publish( $attachment_id, $check_id, null === $declared ? $chosen : null );
	}

	private static function int_val( mixed $value ): int {
		return is_int( $value ) ? $value : ( is_numeric( $value ) ? (int) $value : 0 );
	}

	private function certify_and_publish( int $attachment_id, string $check_id, ?LabelKind $chosen ): bool {
		$label = AttachmentState::label_state( $attachment_id );
		if ( null !== $label ) {
			$this->labels->require_artwork( $attachment_id, Placement::from_array( $label->placement ) );
		}
		$certified = $this->tests->certify( $attachment_id, $chosen, $check_id );
		if ( ( $certified['id'] ?? null ) !== $check_id ) {
			return false;
		}
		if ( empty( $certified['certificate_id'] ) || ( null !== $chosen && ( $certified['chosen_label'] ?? null ) !== $chosen->value ) ) {
			throw AttachmentWrite::busy();
		}
		$published = $this->certificates->publish( $attachment_id, $check_id );
		if ( ( $published['id'] ?? null ) !== $check_id ) {
			return false;
		}
		$this->labels->refresh_downloads( $attachment_id );
		return true;
	}
}
