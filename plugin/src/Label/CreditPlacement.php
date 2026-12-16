<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class CreditPlacement {

	public const ONE_LINE  = 'one_line';
	public const TWO_LINES = 'two_lines';
	public const NONE      = 'none';

	/**
	 * @param list<string> $lines
	 */
	public function __construct(
		public readonly string $layout,
		public readonly ?Rect $rect,
		public readonly array $lines,
		public readonly int $font_px,
		public readonly string $tone,
		public readonly bool $ring,
		public readonly int $pill_height = 0,
	) {}

	public static function none(): self {
		return new self( self::NONE, null, array(), 0, 'ink', false );
	}

	/**
	 * @return array{left: float, top: float, width: float, height: float}|null
	 */
	public function box_percent( Rect $image ): ?array {
		if ( null === $this->rect ) {
			return null;
		}
		$scale = static fn ( int $part, int $whole ): float => round( 100 * $part / max( 1, $whole ), 3 );
		return array(
			'left'   => $scale( $this->rect->x, $image->width ),
			'top'    => $scale( $this->rect->y, $image->height ),
			'width'  => $scale( $this->rect->width, $image->width ),
			'height' => $scale( $this->rect->height, $image->height ),
		);
	}
}
