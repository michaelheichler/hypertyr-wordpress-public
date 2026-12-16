<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Brand\TrustProfile;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckService;
use Hypertyr\Check\CheckVerdict;

final class VerifiedPills {

	public function __construct(
		private readonly LabelService $labels,
		private readonly Certificates $certificates,
		private readonly CheckService $tests
	) {}

	public static function create( mixed $render = null, ?TrustProfile $profile = null ): self {
		return new self( RenderJob::labels( $render, $profile ), Certificates::create(), CheckService::create() );
	}

	public static function register(): void {
		add_action(
			CheckService::CERTIFIED,
			static function ( int $attachment_id ): void {
				ResultLabels::apply( $attachment_id );
			}
		);
	}

	// Because the Certificate turns public when the owner applies its pill.
	public function apply_verified_pill( int $attachment_id, bool $replace_label = false, ?string $expected = null ): LabelState {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test     = null === $expected ? AttachmentState::test( $attachment_id ) : \Hypertyr\Check\CheckIdentity::displayed( $attachment_id, $expected );
		$verdict  = CheckVerdict::of( $test );
		$check_id = is_string( $test['id'] ?? null ) ? $test['id'] : '';
		if ( ! self::offers_pill( $test ) || null === $verdict || '' === $check_id ) {
			throw new LabelError( 'not_certifiable', esc_html__( 'This Result offers no Verified pill.', 'hypertyr' ) );
		}
		if ( ! $replace_label ) {
			self::guard_replacement( $attachment_id, $verdict );
		}
		return $this->certify_for_check( $attachment_id, $check_id ) ?? throw \Hypertyr\Check\CheckIdentity::replaced();
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function has_certificate( array $test, ?string $check_id ): bool {
		return isset( $test['id'] ) && ( null === $check_id || $check_id === $test['id'] ) && ! empty( $test['certificate_id'] );
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function offers_pill( array $test ): bool {
		return empty( $test['stale'] ) && true === ResultTier::of( $test )?->offers( ResultTier::VERIFIED_PILL );
	}

	/**
	 * @param array<string, mixed> $placement
	 */
	public function certify_for_check( int $attachment_id, string $check_id, array $placement = array() ): ?LabelState {
		$check   = AttachmentState::test( $attachment_id );
		$verdict = CheckVerdict::of( $check );
		if ( ( $check['id'] ?? null ) === $check_id && true === $verdict?->is_public() && self::offers_pill( $check ) ) {
			$kind = self::verified_pill_kind( $attachment_id, $verdict );
			$this->labels->require_artwork( $attachment_id, LabelRequest::of( $kind, $placement )->with_verified_pill( $verdict )->placement );
		}
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$certified = $this->tests->certify( $attachment_id, check_id: $check_id );
			if ( ( $certified['id'] ?? null ) !== $check_id ) {
				return null;
			}
			if ( ! empty( $certified['certificate_id'] ) ) {
				return $this->apply_verdict( $attachment_id, $placement, $check_id );
			}
		}
		throw AttachmentWrite::busy();
	}

	/**
	 * @param array<string, mixed> $placement
	 */
	// Because a Verified pill never sits on a Label that contradicts its Result.
	public function apply_verdict( int $attachment_id, array $placement = array(), ?string $check_id = null ): ?LabelState {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test    = AttachmentState::test( $attachment_id );
		$verdict = CheckVerdict::of( $test );
		$test_id = is_string( $test['id'] ?? null ) ? $test['id'] : '';
		if ( '' === $test_id || ! self::has_certificate( $test, $check_id ) || ! self::offers_pill( $test ) || true !== $verdict?->is_public() ) {
			return null;
		}
		$state = AttachmentState::label_state( $attachment_id );
		$kind  = self::verified_pill_kind( $attachment_id, $verdict );
		if ( ! self::carries_verified_pill( $state, $kind, $verdict ) ) {
			$state = $this->labels->apply( $attachment_id, LabelRequest::of( $kind, $placement )->with_verified_pill( $verdict ), check: $test );
		}
		$this->publish( $attachment_id, $test_id );
		return $state;
	}

	// Because a second write would log another label_set and mint another mark ID.
	private static function carries_verified_pill( ?LabelState $state, LabelKind $kind, CheckVerdict $verdict ): bool {
		return $state?->kind === $kind && ( $state->placement['verified_pill'] ?? null ) === $verdict->value;
	}

	// Because the Certificate turns public only once its pill sits on the image.
	private function publish( int $attachment_id, string $check_id ): void {
		if ( ! Certificates::wants_publication( $attachment_id ) || null !== Certificates::active_id( $attachment_id ) ) {
			return;
		}
		$test = $this->certificates->publish( $attachment_id, $check_id );
		if ( ( $test['id'] ?? null ) !== $check_id || empty( $test['certificate_id'] ) ) {
			return;
		}
		$this->labels->refresh_downloads( $attachment_id );
	}

	// Because an unasked Verified pill must change no Label and make no Mislabel.
	public static function applies_unasked( int $attachment_id, CheckVerdict $verdict ): bool {
		$current = AttachmentState::label_state( $attachment_id )?->kind;
		$kind    = self::verified_pill_kind( $attachment_id, $verdict );
		return ( null === $current || $kind === $current ) && null === self::mislabel_for( $attachment_id, $kind );
	}

	public static function verified_pill_kind( int $attachment_id, CheckVerdict $verdict ): LabelKind {
		$current = AttachmentState::label_state( $attachment_id )?->kind;
		return null !== $current && $current->fits( $verdict ) ? $current : LabelKind::for_verdict( $verdict );
	}

	/**
	 * @return array<int|string, mixed>|null
	 */
	public static function mislabel_for( int $attachment_id, LabelKind $kind ): ?array {
		if ( ! $kind->is_human() ) {
			return null;
		}
		$kept = AttachmentState::label_state( $attachment_id )?->kind === $kind ? AttachmentState::mislabel( $attachment_id ) : null;
		return $kept ?? AttachmentState::provenance( $attachment_id )->mislabel_for( $kind );
	}

	private static function guard_replacement( int $attachment_id, CheckVerdict $verdict ): void {
		$current  = AttachmentState::label_state( $attachment_id )?->kind;
		$kind     = self::verified_pill_kind( $attachment_id, $verdict );
		$mislabel = self::mislabel_for( $attachment_id, $kind );
		if ( $kind === $current || ( null === $current && null === $mislabel ) ) {
			return;
		}
		$conflict = new LabelError(
			'conflict',
			null === $current
				/* translators:because word order varies, %s holds the Label name */
				? sprintf( esc_html__( 'Embedded provenance points to AI, which contradicts %s.', 'hypertyr' ), esc_html( $kind->title() ) )
				/* translators:because word order varies, %s holds the Label name */
				: sprintf( esc_html__( 'The Verified pill replaces the %s Label.', 'hypertyr' ), esc_html( $current->title() ) ),
			array(
				'verdict'  => $verdict->value,
				'replaces' => $current?->value,
				'kind'     => $kind->value,
				'mislabel' => $mislabel,
			)
		);
		throw $conflict;
	}
}
