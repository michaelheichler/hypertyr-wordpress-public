<?php

declare(strict_types=1);

namespace Hypertyr\Label;

// Because each GD build measures glyphs a little differently, the layout takes its widths through this seam.
interface TextMeasure {

	public function width( string $text, int $px, int $weight ): float;

	public function covers( string $text ): bool;
}
