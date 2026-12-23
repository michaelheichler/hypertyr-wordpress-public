<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Label\LabelStatus;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ResultName;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Check\CheckSubmission;

final class Chips {

	public static function for_attachment( int $attachment_id ): string {
		$chips     = array();
		$placement = DisplayImage::list_placement( $attachment_id );
		$attempt   = AttachmentState::attempt( $attachment_id );
		$test      = CheckSubmission::for_display( $attachment_id );
		if ( null !== $placement ) {
			$chips[] = self::label_chip( $attachment_id, $placement );
		}
		// Emit verdict_chip alongside label_chip because checked images show both.
		if ( $test ) {
			$chips[] = self::verdict_chip( $test );
		}
		$pending_mislabel = null === $placement && LabelStatus::Mislabel->value === ( $attempt['status'] ?? '' );
		$kept_mislabel    = null !== $placement && null !== AttachmentState::mislabel( $attachment_id );
		if ( $kept_mislabel || $pending_mislabel ) {
			$chips[] = self::chip( 'state is-mislabel', __( 'Contradicts provenance', 'hypertyr' ) );
		}
		if ( ! $chips ) {
			return '<span class="hypertyr-chip-empty">' . esc_html__( 'No Label', 'hypertyr' ) . '</span>';
		}
		return '<span class="hypertyr-chips">' . implode( '', $chips ) . '</span>';
	}

	private static function label_chip( int $attachment_id, Placement $placement ): string {
		$name = ResultName::checked_title( $placement );
		if ( $placement->is_checked() ) {
			$id = DisplayImage::checked_asset( $attachment_id );
			if ( null === $id ) {
				return self::chip( 'state', $name );
			}
			$url = DisplayImage::can_preview( $attachment_id, $id ) ? DisplayImage::checked_url( $attachment_id, $id ) : null;
		} else {
			$id  = 'labels/svg/' . $placement->artwork_slug( get_locale() ) . '.svg';
			$url = null === DisplayImage::preview( $id ) ? null : DisplayImage::url( $id );
		}
		if ( null === $url ) {
			return self::chip( 'state', $name . ' (' . __( 'Label artwork unavailable', 'hypertyr' ) . ')' );
		}
		return '<img class="hypertyr-chip-art" src="' . esc_url( $url ) . '" alt="' . esc_attr( $name ) . '" height="' . DisplayImage::CHIP_HEIGHT . '">';
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function verdict_chip( array $test ): string {
		$status = CheckStatus::of( $test );
		if ( CheckStatus::Queued === $status ) {
			return self::chip( 'verdict is-pending', __( 'Please wait while your check is in the queue.', 'hypertyr' ), true );
		}
		if ( CheckStatus::Processing === $status ) {
			return self::chip( 'verdict is-pending', __( 'Check running', 'hypertyr' ) );
		}
		if ( CheckStatus::Failed === $status ) {
			return self::chip( 'verdict is-failed', __( 'Check failed', 'hypertyr' ) );
		}
		$tier = ResultTier::of( $test ) ?? ResultTier::Diffuse;
		return self::chip( 'verdict is-' . $tier->value, ResultName::of( $tier ) );
	}

	private static function chip( string $modifiers, string $text, bool $multiline = false ): string {
		$classes = implode( ' ', array_map( static fn ( string $m ): string => 'hypertyr-chip--' . sanitize_html_class( $m ), explode( ' ', $modifiers ) ) );
		$wrap    = $multiline ? ' style="white-space:normal;line-height:1.4;max-width:100%;overflow-wrap:anywhere;box-sizing:border-box"' : '';
		return '<span class="hypertyr-chip ' . esc_attr( $classes ) . '"' . $wrap . '>' . esc_html( $text ) . '</span>';
	}
}
