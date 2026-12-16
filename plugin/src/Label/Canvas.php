<?php

declare(strict_types=1);

namespace Hypertyr\Label;

interface Canvas {

	public function luminance( Rect $region ): float;

	public function overlay( string $png, Rect $region, int $opacity ): void;

	/**
	 * @param list<array{0: string, 1: Rect}> $layers
	 */
	public function overlay_stack( array $layers, int $opacity ): void;

	/**
	 * @param list<Rect> $rects
	 */
	public function fill( array $rects, int $rgb ): void;

	public function rounded_rect( Rect $rect, float $radius, string $hex, ?string $ring_hex ): void;

	public function text( string $text, int $x, int $baseline, int $px, string $font_path, string $hex ): void;

	public function save( string $target ): void;
}
