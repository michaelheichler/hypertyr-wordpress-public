<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Label\LabelKind;
use Hypertyr\Label\LabelStatus;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ResultName;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckStatus;

final class Chips {

	public static function for_attachment( int $attachment_id ): string {
		$chips   = array();
		$kind    = AttachmentState::applied_kind( $attachment_id );
		$attempt = AttachmentState::attempt( $attachment_id );
		$test    = AttachmentState::test( $attachment_id );
		if ( null !== $kind ) {
			$chips[] = self::label_chip( $attachment_id, LabelKind::from( $kind ) );
		}
		// Emit verdict_chip alongside label_chip because checked images show both.
		if ( $test ) {
			$chips[] = self::verdict_chip( $test );
		}
		$pending_mislabel = null === $kind && LabelStatus::Mislabel->value === ( $attempt['status'] ?? '' );
		$kept_mislabel    = null !== $kind && null !== AttachmentState::mislabel( $attachment_id );
		if ( $kept_mislabel || $pending_mislabel ) {
			$chips[] = self::chip( 'state is-mislabel', __( 'Contradicts provenance', 'hypertyr' ) );
		}
		if ( ! $chips ) {
			return '<span class="hypertyr-chip-empty">' . esc_html__( 'No Label', 'hypertyr' ) . '</span>';
		}
		return '<span class="hypertyr-chips">' . implode( '', $chips ) . '</span>';
	}

	private static function label_chip( int $attachment_id, LabelKind $kind ): string {
		$state     = AttachmentState::label_state( $attachment_id );
		$stored    = null !== $state ? $state->placement : array();
		$placement = Placement::from_array(
			array_merge(
				$stored,
				array(
					'kind'    => $kind->value,
					'variant' => 'black',
				)
			)
		);
		if ( $placement->is_checked() ) {
			return self::chip( 'state', ResultName::on_pill( $placement ) );
		}
		$id = 'labels/svg/' . $placement->artwork_slug( get_locale() ) . '.svg';
		if ( null === DisplayImage::preview( $id ) ) {
			return self::chip( 'state', ResultName::on_pill( $placement ) . ' (' . __( 'Label artwork unavailable', 'hypertyr' ) . ')' );
		}
		$url = DisplayImage::url( $id );
		return '<img class="hypertyr-chip-art" src="' . esc_url( $url ) . '" alt="' . esc_attr( ResultName::on_pill( $placement ) ) . '" height="24">';
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function verdict_chip( array $test ): string {
		$status = CheckStatus::of( $test );
		if ( $status?->is_pending() ) {
			return self::chip( 'verdict is-pending', __( 'Check running', 'hypertyr' ) );
		}
		if ( CheckStatus::Failed === $status ) {
			return self::chip( 'verdict is-failed', __( 'Check failed', 'hypertyr' ) );
		}
		$tier = ResultTier::of( $test ) ?? ResultTier::Diffuse;
		return self::chip( 'verdict is-' . $tier->value, ResultName::of( $tier ) );
	}

	private static function chip( string $modifiers, string $text ): string {
		$classes = implode( ' ', array_map( static fn ( string $m ): string => 'hypertyr-chip--' . sanitize_html_class( $m ), explode( ' ', $modifiers ) ) );
		return '<span class="hypertyr-chip ' . esc_attr( $classes ) . '">' . esc_html( $text ) . '</span>';
	}
}
