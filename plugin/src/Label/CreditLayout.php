<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Credit;

final class CreditLayout {

	public const MIN_FONT_PX   = 11;
	public const FONT_SHARE    = 0.33;
	public const GAP_SHARE     = 0.14;
	public const ROW_SHARE     = 0.52;
	public const PAD_START     = 0.3;
	public const PAD_END       = 0.3;
	public const PAD_BLOCK     = 0.1;
	public const ITEM_GAP_EM   = 0.45;
	public const LINE_HEIGHT   = 1.25;
	public const INK           = 0x181611;
	public const PAPER         = 0xFFFDF7;
	private const MIN_CONTRAST = 3.0;

	// Because the capsule lines up with the visible pill, never with the clear bleed.
	public static function choose( Rect $image, Burned $pill, Credit $credit, Canvas $canvas, TextMetrics $metrics, ?Rect $visible = null ): CreditPlacement {
		$fit = self::fit( $image, $pill, $credit, $metrics, $visible );
		if ( null === $fit ) {
			return CreditPlacement::none();
		}
		[ $layout, $rect, $lines, $font_px, $height ] = $fit;
		$tone = 'white' === $pill->placement->variant ? 'paper' : 'ink';
		$ring = self::contrast( Luminance::of_rgb( 'paper' === $tone ? self::PAPER : self::INK ), $canvas->luminance( $rect ) ) < self::MIN_CONTRAST;
		return new CreditPlacement( $layout, $rect, $lines, $font_px, $tone, $ring, $height );
	}

	public static function fits( Rect $image, Burned $pill, Credit $credit, TextMetrics $metrics, ?Rect $visible = null ): bool {
		return null !== self::fit( $image, $pill, $credit, $metrics, $visible );
	}

	/**
	 * @return array{0: string, 1: Rect, 2: list<string>, 3: int, 4: int}|null
	 */
	private static function fit( Rect $image, Burned $pill, Credit $credit, TextMetrics $metrics, ?Rect $visible ): ?array {
		$box     = $pill->box;
		$height  = $box->pill > 0 ? $box->pill : $box->height;
		$font_px = (int) round( $height * self::FONT_SHARE );
		if ( $font_px < self::MIN_FONT_PX || ! $metrics->covers( $credit->text() ) ) {
			return null;
		}
		$lines = array_values( array_filter( array( $credit->company, $credit->creator ), static fn ( ?string $line ): bool => null !== $line && '' !== $line ) );
		if ( array() === $lines ) {
			return null;
		}
		foreach ( self::sizes( $height, $font_px, $lines, $metrics ) as $layout => [ $width, $rows ] ) {
			$rect = self::rect( $image, $box, $visible ?? $box, $pill->placement->corner, $height, $width, $rows );
			if ( null !== $rect ) {
				return array( $layout, $rect, $lines, $font_px, $height );
			}
		}
		return null;
	}

	public static function item_gap( int $font_px ): float {
		return self::ITEM_GAP_EM * $font_px;
	}

	/**
	 * @param non-empty-list<string> $lines
	 * @return array<string, array{0: float, 1: int}>
	 */
	private static function sizes( int $height, int $font_px, array $lines, TextMetrics $metrics ): array {
		$gap     = self::item_gap( $font_px );
		$frame   = ( self::PAD_START + self::PAD_END ) * $height;
		$company = $metrics->width( $lines[0], $font_px, 600 );
		$creator = isset( $lines[1] ) ? $metrics->width( $lines[1], $font_px, 500 ) : 0.0;
		$one     = $frame + $company + ( isset( $lines[1] ) ? 2 * $gap + $metrics->width( '·', $font_px, 500 ) + $creator : 0.0 );
		$sizes   = array( CreditPlacement::ONE_LINE => array( $one, (int) round( self::ROW_SHARE * $height ) ) );
		if ( isset( $lines[1] ) ) {
			$rows                                = (int) ceil( 2 * self::PAD_BLOCK * $height + 2 * self::LINE_HEIGHT * $font_px );
			$sizes[ CreditPlacement::TWO_LINES ] = array( $frame + max( $company, $creator ), $rows );
		}
		return $sizes;
	}

	private static function rect( Rect $image, Rect $box, Rect $visible, string $corner, int $height, float $width, int $rows ): ?Rect {
		$w        = (int) ceil( $width );
		$gap      = (int) round( $height * self::GAP_SHARE );
		$right    = str_ends_with( $corner, 'right' );
		$margin_x = $right ? $image->width - $box->x - $box->width : $box->x;
		$margin_y = str_starts_with( $corner, 'bottom' ) ? $image->height - $box->y - $box->height : $box->y;
		$x        = $right ? $visible->x + $visible->width - $w : $visible->x;
		$y        = str_starts_with( $corner, 'bottom' ) ? $box->y - $gap - $rows : $box->y + $box->height + $gap;
		// Because the JS twin in creditLayout.js tests the width against both margins.
		$fits = $w <= $image->width - 2 * $margin_x && $x >= 0 && $x + $w <= $image->width && $y >= $margin_y && $y + $rows <= $image->height - $margin_y;
		return $fits ? new Rect( $x, $y, $w, $rows ) : null;
	}

	private static function contrast( float $first, float $second ): float {
		return ( max( $first, $second ) + 0.05 ) / ( min( $first, $second ) + 0.05 );
	}
}
