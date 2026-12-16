<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class Rect {

	public function __construct(
		public readonly int $x,
		public readonly int $y,
		public readonly int $width,
		public readonly int $height,
		public readonly int $pill = 0
	) {}

	public static function union( Rect ...$rects ): self {
		if ( array() === $rects ) {
			throw new \InvalidArgumentException( 'Rect::union requires at least one rectangle.' );
		}
		$first  = array_shift( $rects );
		$left   = $first->x;
		$top    = $first->y;
		$right  = $first->x + $first->width;
		$bottom = $first->y + $first->height;
		foreach ( $rects as $rect ) {
			$left   = min( $left, $rect->x );
			$top    = min( $top, $rect->y );
			$right  = max( $right, $rect->x + $rect->width );
			$bottom = max( $bottom, $rect->y + $rect->height );
		}
		return new self( $left, $top, $right - $left, $bottom - $top );
	}
}
