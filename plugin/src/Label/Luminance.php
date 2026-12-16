<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class Luminance {

	public static function of_rgb( int $rgb ): float {
		return self::of_channels( ( $rgb >> 16 ) & 0xFF, ( $rgb >> 8 ) & 0xFF, $rgb & 0xFF );
	}

	public static function of_channels( int $red, int $green, int $blue ): float {
		return 0.2126 * self::linear( $red ) + 0.7152 * self::linear( $green ) + 0.0722 * self::linear( $blue );
	}

	private static function linear( int $channel ): float {
		$value = $channel / 255;
		return $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
	}
}
