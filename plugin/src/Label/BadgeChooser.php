<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class BadgeChooser {

	// Because the label generator sets the pill main word at this height share.
	public const PILL_WORD_CAP_SHARE = 0.255;
	// Because the 22 px pill sets its main word cap at 5.61 px.
	public const SMALLEST_PILL_WORD_CAP = 5.6;
	public const WCAG_TARGET_SIZE       = 24;
	// Because the Medal box and its margins span these multiples of the diameter.
	public const MEDAL_FIT_WIDTH_DIVISOR  = 1.8;
	public const MEDAL_FIT_HEIGHT_DIVISOR = 1.63;
	// Because the word cap takes half of a capsule that is 0.34 of the diameter.
	public const BADGE_WORD_CAP_SHARE = 0.17;
	// Because the declared HUMAN CREATED pill raster at 384 px measures 1836x399.
	public const HUMAN_CREATED_PILL_ASPECT = 1836 / 399;
	// Because the Badge budget is the pill area on a 3:2 photo, whatever the photo.
	public const REFERENCE_PHOTO_SHAPE = 1.5;

	/**
	 * @param array{imageWidth: int|float, imageHeight: int|float, size: int|float, aspect: int|float, scale: int|float, windowWidth: int|float, windowHeight: int|float, target?: string} $input
	 * @return array{form: string, diameter: float}
	 */
	public function choose( array $input ): array {
		$width   = (float) $input['imageWidth'];
		$height  = (float) $input['imageHeight'];
		$aspect  = (float) $input['aspect'];
		$scale   = (float) $input['scale'];
		$shown_w = (float) $input['windowWidth'];
		$shown_h = (float) $input['windowHeight'];

		$chosen      = max( Compositor::MIN_HEIGHT, min( $width * (float) $input['size'] / 100, $height * Compositor::MAX_HEIGHT_SHARE ) );
		$box_h       = min( $chosen * Compositor::ARTWORK_BLEED, $width * Compositor::MAX_BOX_SHARE / $aspect, $height * Compositor::MAX_BOX_SHARE );
		$pill_height = $box_h / Compositor::ARTWORK_BLEED;
		$box_w       = $box_h * $aspect;
		$margin      = Compositor::MARGIN_SHARE * $pill_height;
		$share       = (float) $input['size'] / 100;
		$budget      = $share * $share * self::HUMAN_CREATED_PILL_ASPECT * self::REFERENCE_PHOTO_SHAPE;

		$diameter = min( sqrt( 4 * $budget * $shown_w * $shown_h / M_PI ), $this->medal_fit( $shown_w, $shown_h ) );
		if ( 'browser' === ( $input['target'] ?? 'rendition' ) ) {
			$diameter = max( (float) self::WCAG_TARGET_SIZE, $diameter );
		}

		$pill_fits = ( $box_w + 2 * $margin ) * $scale <= $shown_w
			&& ( $box_h + 2 * $margin ) * $scale <= $shown_h
			&& self::PILL_WORD_CAP_SHARE * $pill_height * $scale >= self::SMALLEST_PILL_WORD_CAP;

		return array(
			'form'     => $this->form( $pill_fits, $diameter ),
			'diameter' => $diameter,
		);
	}

	private function form( bool $pill_fits, float $diameter ): string {
		return $pill_fits ? 'pill' : $this->badge_form( $diameter );
	}

	public function badge_form( float $diameter ): string {
		return self::BADGE_WORD_CAP_SHARE * $diameter >= self::SMALLEST_PILL_WORD_CAP ? 'badge' : 'badge-mark';
	}

	public function medal_fit( float $width, float $height ): float {
		return min( $width / self::MEDAL_FIT_WIDTH_DIVISOR, $height / self::MEDAL_FIT_HEIGHT_DIVISOR );
	}
}
