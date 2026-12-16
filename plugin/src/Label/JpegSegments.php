<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Inspection\ExifStrings;

final class JpegSegments {

	public const XMP_HEADER      = "http://ns.adobe.com/xap/1.0/\0";
	public const MAX_SEGMENT     = 65533;
	public const MAX_SEGMENTS    = 5000;
	private const EMPTY_EXIF     = "Exif\0\0II*\0\x08\0\0\0\0\0\0\0\0\0";
	private const SOS            = 0xDA;
	private const STANDALONE_MIN = 0xD0;
	private const STANDALONE_MAX = 0xD7;

	/**
	 * @param list<JpegSegment> $segments
	 */
	private function __construct( private array $segments, private readonly string $scan ) {}

	public static function parse( string $bytes ): self {
		if ( ! str_starts_with( $bytes, "\xFF\xD8" ) ) {
			throw self::malformed();
		}
		$segments = array();
		$offset   = 2;
		$length   = strlen( $bytes );
		while ( true ) {
			if ( $offset + 2 > $length || "\xFF" !== $bytes[ $offset ] ) {
				throw self::malformed();
			}
			// Skip 0xFF fill bytes because ISO/IEC 10918-1 allows padding before markers.
			while ( $offset + 1 < $length && "\xFF" === $bytes[ $offset + 1 ] ) {
				++$offset;
			}
			if ( $offset + 2 > $length ) {
				throw self::malformed();
			}
			$marker = ord( $bytes[ $offset + 1 ] );
			if ( self::SOS === $marker ) {
				break;
			}
			if ( 0x01 === $marker || ( $marker >= self::STANDALONE_MIN && $marker <= self::STANDALONE_MAX ) ) {
				$offset += 2;
				continue;
			}
			if ( $offset + 4 > $length ) {
				throw self::malformed();
			}
			$unpacked = unpack( 'n', substr( $bytes, $offset + 2, 2 ) );
			$size     = is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : 0;
			if ( $size < 2 || $offset + 2 + $size > $length || count( $segments ) >= self::MAX_SEGMENTS ) {
				throw self::malformed();
			}
			$segments[] = new JpegSegment( $marker, substr( $bytes, $offset + 4, $size - 2 ) );
			$offset    += 2 + $size;
		}
		return new self( $segments, substr( $bytes, $offset ) );
	}

	/**
	 * @return list<JpegSegment>
	 */
	public function metadata(): array {
		return array_values( array_filter( $this->segments, static fn ( JpegSegment $segment ): bool => $segment->is_metadata() ) );
	}

	/**
	 * @param list<JpegSegment> $metadata
	 */
	public function replace_metadata( array $metadata ): void {
		$kept     = array_values( array_filter( $this->segments, static fn ( JpegSegment $segment ): bool => ! $segment->is_metadata() && ! $segment->is_picture_index() ) );
		$position = ( $kept && JpegSegment::APP0 === $kept[0]->marker ) ? 1 : 0;
		array_splice( $kept, $position, 0, $metadata );
		$this->segments = $kept;
	}

	/**
	 * @param list<int> $tags
	 */
	public function blank_exif( array $tags ): void {
		$this->segments = array_map(
			static fn ( JpegSegment $segment ): JpegSegment => JpegSegment::APP1 === $segment->marker && str_starts_with( $segment->data, "Exif\0\0" )
				? new JpegSegment( JpegSegment::APP1, "Exif\0\0" . ExifStrings::blank( substr( $segment->data, 6 ), $tags ) )
				: $segment,
			$this->segments
		);
	}

	public function reset_exif_orientation(): void {
		$this->segments = array_map(
			static fn ( JpegSegment $segment ): JpegSegment => JpegSegment::APP1 === $segment->marker && str_starts_with( $segment->data, "Exif\0\0" )
				? new JpegSegment( JpegSegment::APP1, "Exif\0\0" . ExifStrings::reset_orientation( substr( $segment->data, 6 ) ) )
				: $segment,
			$this->segments
		);
	}

	public function xmp(): ?string {
		foreach ( $this->segments as $segment ) {
			if ( $segment->is_xmp() ) {
				return substr( $segment->data, strlen( self::XMP_HEADER ) );
			}
		}
		return null;
	}

	public function set_xmp( string $packet ): void {
		$data = self::XMP_HEADER . $packet;
		if ( strlen( $data ) > self::MAX_SEGMENT ) {
			throw new LabelError( 'xmp_too_large', esc_html__( 'The existing XMP metadata is too large to extend.', 'hypertyr' ) );
		}
		$others = array_values( array_filter( $this->metadata(), static fn ( JpegSegment $segment ): bool => ! $segment->is_xmp() ) );
		$exif   = array_filter( $others, static fn ( JpegSegment $segment ): bool => JpegSegment::APP1 === $segment->marker && str_starts_with( $segment->data, "Exif\0\0" ) );
		if ( ! $exif ) {
			array_unshift( $others, new JpegSegment( JpegSegment::APP1, self::EMPTY_EXIF ) );
		}
		$this->replace_metadata( array_merge( $others, array( new JpegSegment( JpegSegment::APP1, $data ) ) ) );
	}

	public function bytes(): string {
		$out = "\xFF\xD8";
		foreach ( $this->segments as $segment ) {
			$out .= "\xFF" . chr( $segment->marker ) . pack( 'n', strlen( $segment->data ) + 2 ) . $segment->data;
		}
		return $out . $this->scan;
	}

	private static function malformed(): LabelError {
		return new LabelError( 'malformed_image', __( 'The JPEG file is damaged or incomplete.', 'hypertyr' ) );
	}
}
