<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Credit;

final class CreditPainter {

	private const INK         = '#181611';
	private const PAPER       = '#fffdf7';
	private const CAP_SHARE   = 0.36;
	private const DOT_OPACITY = 0.55;
	private const TWO_RADIUS  = 0.26;

	public function __construct( private readonly TextMetrics $metrics = new TextMetrics() ) {}

	public function place( Canvas $canvas, Burned $pill, ?Credit $credit, ?Rect $visible = null ): ?CreditPlacement {
		if ( null === $credit ) {
			return null;
		}
		$placement = CreditLayout::choose( $pill->image, $pill, $credit, $canvas, $this->metrics, $visible );
		if ( null === $placement->rect ) {
			return null;
		}
		$this->paint( $canvas, $placement );
		return $placement;
	}

	public function fits( Burned $pill, Credit $credit, ?Rect $visible = null ): bool {
		return CreditLayout::fits( $pill->image, $pill, $credit, $this->metrics, $visible );
	}

	private function paint( Canvas $canvas, CreditPlacement $credit ): void {
		$rect = $credit->rect;
		if ( null === $rect ) {
			return;
		}
		$h       = $credit->pill_height;
		$px      = $credit->font_px;
		$fill    = 'paper' === $credit->tone ? self::PAPER : self::INK;
		$letters = 'paper' === $credit->tone ? self::INK : self::PAPER;
		$two     = CreditPlacement::TWO_LINES === $credit->layout;
		$canvas->rounded_rect( $rect, $two ? self::TWO_RADIUS * $h : $rect->height / 2, $fill, $credit->ring ? $letters : null );
		$line                  = CreditLayout::LINE_HEIGHT * $px;
		$centre                = $two ? $rect->y + CreditLayout::PAD_BLOCK * $h + $line / 2 : $rect->y + $rect->height / 2;
		$x                     = $rect->x + (int) round( CreditLayout::PAD_START * $h );
		$baseline              = (int) round( $centre + self::CAP_SHARE * $px );
		[ $company, $creator ] = array_pad( $credit->lines, 2, null );
		$canvas->text( (string) $company, $x, $baseline, $px, $this->metrics->font( 600 ), $letters );
		if ( null === $creator ) {
			return;
		}
		if ( $two ) {
			$canvas->text( $creator, $x, (int) round( $baseline + $line ), $px, $this->metrics->font( 500 ), $letters );
			return;
		}
		$gap = CreditLayout::item_gap( $px );
		$x  += (int) round( $this->metrics->width( (string) $company, $px, 600 ) + $gap );
		$canvas->text( '·', $x, $baseline, $px, $this->metrics->font( 500 ), self::mix( $letters, $fill, self::DOT_OPACITY ) );
		$x += (int) round( $this->metrics->width( '·', $px, 500 ) + $gap );
		$canvas->text( $creator, $x, $baseline, $px, $this->metrics->font( 500 ), $letters );
	}

	private static function mix( string $front, string $back, float $share ): string {
		$a   = (int) hexdec( ltrim( $front, '#' ) );
		$b   = (int) hexdec( ltrim( $back, '#' ) );
		$mix = static fn ( int $shift ): int => (int) round( ( ( $a >> $shift ) & 0xFF ) * $share + ( ( $b >> $shift ) & 0xFF ) * ( 1 - $share ) );
		return sprintf( '#%02x%02x%02x', $mix( 16 ), $mix( 8 ), $mix( 0 ) );
	}
}
