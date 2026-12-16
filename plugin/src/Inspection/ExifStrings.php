<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

final class ExifStrings {

	public const MAKE         = 0x010F;
	public const MODEL        = 0x0110;
	public const ORIENTATION  = 0x0112;
	public const SOFTWARE     = 0x0131;
	public const ARTIST       = 0x013B;
	public const COPYRIGHT    = 0x8298;
	private const ASCII       = 2;
	private const SHORT       = 3;
	private const READ        = array( self::MAKE, self::MODEL, self::SOFTWARE, self::ARTIST, self::COPYRIGHT );
	private const MAX_ENTRIES = 512;

	private function __construct(
		private readonly string $tiff,
		private readonly bool $little
	) {}

	// Because a broken or foreign TIFF block must yield no strings, never an error.
	/**
	 * @return array<int, string>
	 */
	public static function ifd0( string $tiff ): array {
		$order = substr( $tiff, 0, 2 );
		if ( strlen( $tiff ) < 8 || ! in_array( $order, array( 'II', 'MM' ), true ) ) {
			return array();
		}
		$exif = new self( $tiff, 'II' === $order );
		$ifd  = $exif->long( 4 );
		if ( 42 !== $exif->short( 2 ) || $ifd + 2 > strlen( $tiff ) ) {
			return array();
		}
		return $exif->strings_at( $ifd );
	}

	// Because an owner credit must replace the camera name, never sit beside it.
	/**
	 * @param array<int, int> $tags
	 */
	public static function blank( string $tiff, array $tags ): string {
		$order = substr( $tiff, 0, 2 );
		if ( strlen( $tiff ) < 8 || ! in_array( $order, array( 'II', 'MM' ), true ) ) {
			return $tiff;
		}
		$exif = new self( $tiff, 'II' === $order );
		$ifd  = $exif->long( 4 );
		if ( 42 !== $exif->short( 2 ) || $ifd + 2 > strlen( $tiff ) ) {
			return $tiff;
		}
		foreach ( $exif->ascii_entries( $ifd, $tags ) as [ $start, $size ] ) {
			$tiff = substr_replace( $tiff, str_repeat( "\0", $size ), $start, $size );
		}
		return $tiff;
	}

	// Because burned download copies are already rotated to visual upright orientation.
	public static function reset_orientation( string $tiff ): string {
		$order = substr( $tiff, 0, 2 );
		if ( strlen( $tiff ) < 8 || ! in_array( $order, array( 'II', 'MM' ), true ) ) {
			return $tiff;
		}
		$little = 'II' === $order;
		$exif   = new self( $tiff, $little );
		$ifd    = $exif->long( 4 );
		if ( 42 !== $exif->short( 2 ) || $ifd + 2 > strlen( $tiff ) ) {
			return $tiff;
		}
		foreach ( $exif->entries( $ifd ) as $entry ) {
			if ( self::ORIENTATION === $exif->short( $entry ) && self::SHORT === $exif->short( $entry + 2 ) && 1 === $exif->long( $entry + 4 ) ) {
				$tiff = substr_replace( $tiff, pack( $little ? 'v' : 'n', 1 ), $entry + 8, 2 );
			}
		}
		return $tiff;
	}

	/**
	 * @return array<int, string>
	 */
	private function strings_at( int $ifd ): array {
		$strings = array();
		foreach ( $this->entries( $ifd ) as $entry ) {
			$tag = $this->short( $entry );
			if ( self::ASCII === $this->short( $entry + 2 ) && in_array( $tag, self::READ, true ) ) {
				$strings[ $tag ] = $this->ascii( $entry );
			}
		}
		return $strings;
	}

	/**
	 * @param array<int, int> $tags
	 * @return list<array{0: int, 1: int}>
	 */
	private function ascii_entries( int $ifd, array $tags ): array {
		$spans = array();
		foreach ( $this->entries( $ifd ) as $entry ) {
			if ( self::ASCII !== $this->short( $entry + 2 ) || ! in_array( $this->short( $entry ), $tags, true ) ) {
				continue;
			}
			$size  = $this->long( $entry + 4 );
			$start = $size <= 4 ? $entry + 8 : $this->long( $entry + 8 );
			if ( $size >= 1 && $start + $size <= strlen( $this->tiff ) ) {
				$spans[] = array( $start, $size );
			}
		}
		return $spans;
	}

	/**
	 * @return list<int>
	 */
	private function entries( int $ifd ): array {
		$entries = array();
		$count   = min( $this->short( $ifd ), self::MAX_ENTRIES );
		for ( $index = 0; $index < $count; $index++ ) {
			$entry = $ifd + 2 + 12 * $index;
			if ( $entry + 12 > strlen( $this->tiff ) ) {
				break;
			}
			$entries[] = $entry;
		}
		return $entries;
	}

	private function ascii( int $entry ): string {
		$size  = $this->long( $entry + 4 );
		$start = $size <= 4 ? $entry + 8 : $this->long( $entry + 8 );
		if ( $size < 1 || $start + $size > strlen( $this->tiff ) ) {
			return '';
		}
		return trim( substr( $this->tiff, $start, $size ), "\0 " );
	}

	private function short( int $at ): int {
		if ( $at < 0 || $at + 2 > strlen( $this->tiff ) ) {
			return 0;
		}
		$unpacked = unpack( $this->little ? 'v' : 'n', substr( $this->tiff, $at, 2 ) );
		return is_array( $unpacked ) && isset( $unpacked[1] ) && is_int( $unpacked[1] ) ? $unpacked[1] : 0;
	}

	private function long( int $at ): int {
		if ( $at < 0 || $at + 4 > strlen( $this->tiff ) ) {
			return 0;
		}
		$unpacked = unpack( $this->little ? 'V' : 'N', substr( $this->tiff, $at, 4 ) );
		return is_array( $unpacked ) && isset( $unpacked[1] ) && is_int( $unpacked[1] ) ? $unpacked[1] : 0;
	}
}
