<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class QrMatrix {

	private const MAX_MODULES = 57;

	/**
	 * @param list<string> $rows
	 */
	private function __construct( public readonly array $rows ) {}

	/**
	 * @param array<int|string, mixed> $rows
	 */
	public static function from_rows( array $rows ): ?self {
		$clean = array();
		foreach ( $rows as $row ) {
			if ( ! is_string( $row ) ) {
				return null;
			}
			$clean[] = $row;
		}
		$count = count( $clean );
		if ( $count < 21 || $count > self::MAX_MODULES ) {
			return null;
		}
		foreach ( $clean as $row ) {
			if ( strlen( $row ) !== $count || ! preg_match( '/^[01]+$/', $row ) ) {
				return null;
			}
		}
		return new self( $clean );
	}

	public function size(): int {
		return count( $this->rows );
	}

	/**
	 * @return list<Rect>
	 */
	// Because a scanner needs modules of one size, each module takes whole pixels.
	public function modules_in( Rect $cell, float $padding ): array {
		$module = max( 1, (int) floor( $cell->width * ( 1 - 2 * $padding ) / $this->size() ) );
		$inset  = (int) floor( ( $cell->width - $module * $this->size() ) / 2 );
		$rects  = array();
		foreach ( $this->dark_modules() as [ $x, $y ] ) {
			$rects[] = new Rect( $cell->x + $inset + $x * $module, $cell->y + $inset + $y * $module, $module, $module );
		}
		return $rects;
	}

	public function cell_width_for( int $module_pixels, float $padding ): int {
		return (int) ceil( $this->size() * $module_pixels / ( 1 - 2 * $padding ) );
	}

	/**
	 * @return list<array{0: int, 1: int}>
	 */
	private function dark_modules(): array {
		$dark = array();
		foreach ( $this->rows as $y => $row ) {
			foreach ( array_keys( str_split( $row ), '1', true ) as $x ) {
				$dark[] = array( $x, $y );
			}
		}
		return $dark;
	}
}
