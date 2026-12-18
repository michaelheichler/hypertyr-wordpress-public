<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Support\LocalFiles;
use Hypertyr\Support\PluginInfo;

final class TextMetrics implements TextMeasure {

	// Because GD renders TrueType at 96 dpi and takes the size in points.
	private const POINTS_PER_PIXEL = 0.75;

	/**
	 * @var array<string, list<array{0: int, 1: int}>>
	 */
	private static array $coverage = array();

	public function __construct( private readonly ?string $font_dir = null ) {}

	public function font( int $weight ): string {
		return ( $this->font_dir ?? PluginInfo::dir() . 'assets/fonts' ) . '/fira-sans-' . ( $weight >= 600 ? 600 : 500 ) . '.ttf';
	}

	public function width( string $text, int $px, int $weight ): float {
		if ( '' === $text || ! function_exists( 'imagettfbbox' ) ) {
			return 0.0;
		}
		$box = imagettfbbox( $px * self::POINTS_PER_PIXEL, 0, $this->font( $weight ), $text );
		if ( false === $box ) {
			return 0.0;
		}
		return (float) ( max( $box[2], $box[4] ) - min( $box[0], $box[6] ) );
	}

	public function covers( string $text ): bool {
		if ( ! function_exists( 'imagettfbbox' ) || ! function_exists( 'mb_str_split' ) || ! function_exists( 'mb_ord' ) ) {
			return false;
		}
		foreach ( array( 500, 600 ) as $weight ) {
			$ranges = self::ranges( $this->font( $weight ) );
			foreach ( mb_str_split( $text ) as $char ) {
				$code = mb_ord( $char, 'UTF-8' );
				if ( false === $code || ( $code > 0x20 && ! self::has( $ranges, $code ) ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * @param list<array{0: int, 1: int}> $ranges
	 */
	private static function has( array $ranges, int $code ): bool {
		foreach ( $ranges as [ $start, $end ] ) {
			if ( $code >= $start && $code <= $end ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<array{0: int, 1: int}>
	 */
	private static function ranges( string $file ): array {
		if ( ! isset( self::$coverage[ $file ] ) ) {
			self::$coverage[ $file ] = is_readable( $file ) ? self::cmap( (string) LocalFiles::read( $file ) ) : array();
		}
		return self::$coverage[ $file ];
	}

	/**
	 * @return list<array{0: int, 1: int}>
	 */
	private static function cmap( string $font ): array {
		$tables = self::u16( $font, 4 );
		if ( null === $tables ) {
			return array();
		}
		$offset = null;
		for ( $i = 0; $i < $tables; $i++ ) {
			$entry = 12 + 16 * $i;
			if ( 'cmap' === substr( $font, $entry, 4 ) ) {
				$offset = self::u32( $font, $entry + 8 );
			}
		}
		if ( null === $offset ) {
			return array();
		}
		$subs = self::u16( $font, $offset + 2 );
		if ( null === $subs ) {
			return array();
		}
		$best = null;
		for ( $i = 0; $i < $subs; $i++ ) {
			$platform = self::u16( $font, $offset + 4 + 8 * $i );
			$encoding = self::u16( $font, $offset + 6 + 8 * $i );
			$at       = self::u32( $font, $offset + 8 + 8 * $i );
			if ( null === $platform || null === $encoding || null === $at ) {
				continue;
			}
			$format  = self::u16( $font, $offset + $at );
			$unicode = 0 === $platform || ( 3 === $platform && in_array( $encoding, array( 1, 10 ), true ) );
			if ( $unicode && ( 12 === $format || ( 4 === $format && null === $best ) ) ) {
				$best = array( $format, $offset + $at );
			}
		}
		if ( null === $best ) {
			return array();
		}
		return 12 === $best[0] ? self::format_12( $font, $best[1] ) : self::format_4( $font, $best[1] );
	}

	/**
	 * @return list<array{0: int, 1: int}>
	 */
	private static function format_12( string $font, int $at ): array {
		$groups = self::u32( $font, $at + 12 );
		if ( null === $groups ) {
			return array();
		}
		$ranges = array();
		for ( $i = 0; $i < $groups; $i++ ) {
			$start = self::u32( $font, $at + 16 + 12 * $i );
			$end   = self::u32( $font, $at + 20 + 12 * $i );
			if ( null !== $start && null !== $end ) {
				$ranges[] = array( $start, $end );
			}
		}
		return $ranges;
	}

	/**
	 * @return list<array{0: int, 1: int}>
	 */
	private static function format_4( string $font, int $at ): array {
		$seg_bytes = self::u16( $font, $at + 6 );
		if ( null === $seg_bytes ) {
			return array();
		}
		$segments = intdiv( $seg_bytes, 2 );
		$ends     = $at + 14;
		$starts   = $ends + 2 * $segments + 2;
		$deltas   = $starts + 2 * $segments;
		$offsets  = $deltas + 2 * $segments;
		$ranges   = array();
		for ( $i = 0; $i < $segments; $i++ ) {
			$end   = self::u16( $font, $ends + 2 * $i );
			$start = self::u16( $font, $starts + 2 * $i );
			$delta = self::u16( $font, $deltas + 2 * $i );
			$range = self::u16( $font, $offsets + 2 * $i );
			if ( null === $end || null === $start || null === $delta || null === $range ) {
				break;
			}
			for ( $code = $start; $code <= $end && 0xFFFF !== $code; $code++ ) {
				$glyph = 0 === $range ? ( $code + $delta ) & 0xFFFF : self::glyph_at( $font, $offsets + 2 * $i + $range + 2 * ( $code - $start ), $delta );
				if ( 0 === $glyph ) {
					continue;
				}
				$count = count( $ranges );
				if ( $count > 0 && $ranges[ $count - 1 ][1] === $code - 1 ) {
					$prev     = array_pop( $ranges );
					$ranges[] = array( $prev[0], $code );
				} else {
					$ranges[] = array( $code, $code );
				}
			}
		}
		return $ranges;
	}

	private static function glyph_at( string $font, int $at, int $delta ): int {
		$glyph = self::u16( $font, $at );
		return null === $glyph || 0 === $glyph ? 0 : ( $glyph + $delta ) & 0xFFFF;
	}

	private static function u16( string $font, int $offset ): ?int {
		if ( $offset < 0 || $offset + 2 > strlen( $font ) ) {
			return null;
		}
		$u = unpack( 'n', $font, $offset );
		return is_array( $u ) && is_int( $u[1] ?? null ) ? $u[1] : null;
	}

	private static function u32( string $font, int $offset ): ?int {
		if ( $offset < 0 || $offset + 4 > strlen( $font ) ) {
			return null;
		}
		$u = unpack( 'N', $font, $offset );
		return is_array( $u ) && is_int( $u[1] ?? null ) ? $u[1] : null;
	}
}
