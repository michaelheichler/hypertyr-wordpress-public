<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Inspection\ExifStrings;

final class WebpChunks {

	public const MAX_CHUNKS  = 5000;
	private const METADATA   = array( 'ICCP', 'EXIF', 'XMP ' );
	private const FLAG_ICC   = 0x20;
	private const FLAG_ALPHA = 0x10;
	private const FLAG_EXIF  = 0x08;
	private const FLAG_XMP   = 0x04;
	private const FLAG_ANIM  = 0x02;

	/**
	 * @param list<PngChunk> $chunks
	 */
	private function __construct( private array $chunks, private readonly int $width, private readonly int $height ) {}

	public static function parse( string $bytes ): self {
		if ( strlen( $bytes ) < 12 || 'RIFF' !== substr( $bytes, 0, 4 ) || 'WEBP' !== substr( $bytes, 8, 4 ) ) {
			throw self::malformed();
		}
		$riff_size = self::read_u32_le( $bytes, 4 );
		if ( null === $riff_size ) {
			throw self::malformed();
		}
		$chunks = array();
		$offset = 12;
		$length = min( strlen( $bytes ), 8 + $riff_size );
		while ( $offset + 8 <= $length ) {
			$size = self::read_u32_le( $bytes, $offset + 4 );
			if ( null === $size || $size > $length - $offset - 8 || count( $chunks ) >= self::MAX_CHUNKS ) {
				throw self::malformed();
			}
			$chunks[] = new PngChunk( substr( $bytes, $offset, 4 ), substr( $bytes, $offset + 8, $size ) );
			$offset  += 8 + $size + ( $size % 2 );
		}
		$size = getimagesizefromstring( $bytes );
		if ( ! $chunks || false === $size ) {
			throw self::malformed();
		}
		return new self( $chunks, (int) $size[0], (int) $size[1] );
	}

	/**
	 * @return list<PngChunk>
	 */
	public function metadata(): array {
		return array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => in_array( $chunk->type, self::METADATA, true ) ) );
	}

	/**
	 * @param list<PngChunk> $metadata
	 */
	public function replace_metadata( array $metadata ): void {
		$kept         = array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => ! in_array( $chunk->type, self::METADATA, true ) ) );
		$this->chunks = array_merge( $kept, $metadata );
	}

	/**
	 * @param list<int> $tags
	 */
	public function blank_exif( array $tags ): void {
		$this->chunks = array_map(
			static function ( PngChunk $chunk ) use ( $tags ): PngChunk {
				if ( 'EXIF' !== $chunk->type ) {
					return $chunk;
				}
				$prefix = str_starts_with( $chunk->data, "Exif\0\0" ) ? "Exif\0\0" : '';
				return new PngChunk( 'EXIF', $prefix . ExifStrings::blank( substr( $chunk->data, strlen( $prefix ) ), $tags ) );
			},
			$this->chunks
		);
	}

	public function reset_exif_orientation(): void {
		$this->chunks = array_map(
			static function ( PngChunk $chunk ): PngChunk {
				if ( 'EXIF' !== $chunk->type ) {
					return $chunk;
				}
				$prefix = str_starts_with( $chunk->data, "Exif\0\0" ) ? "Exif\0\0" : '';
				return new PngChunk( 'EXIF', $prefix . ExifStrings::reset_orientation( substr( $chunk->data, strlen( $prefix ) ) ) );
			},
			$this->chunks
		);
	}

	public function xmp(): ?string {
		foreach ( $this->chunks as $chunk ) {
			if ( 'XMP ' === $chunk->type ) {
				return $chunk->data;
			}
		}
		return null;
	}

	public function set_xmp( string $packet ): void {
		$others = array_values( array_filter( $this->metadata(), static fn ( PngChunk $chunk ): bool => 'XMP ' !== $chunk->type ) );
		$this->replace_metadata( array_merge( $others, array( new PngChunk( 'XMP ', $packet ) ) ) );
	}

	// Because WebP readers honour metadata only behind a VP8X header.
	public function bytes(): string {
		$types  = array_map( static fn ( PngChunk $chunk ): string => $chunk->type, $this->chunks );
		$icc    = array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => 'ICCP' === $chunk->type ) );
		$image  = array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => ! in_array( $chunk->type, array( 'VP8X', 'ICCP', 'EXIF', 'XMP ' ), true ) ) );
		$tail   = array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => in_array( $chunk->type, array( 'EXIF', 'XMP ' ), true ) ) );
		$flags  = ( $icc ? self::FLAG_ICC : 0 )
			| ( $this->has_alpha() ? self::FLAG_ALPHA : 0 )
			| ( in_array( 'EXIF', $types, true ) ? self::FLAG_EXIF : 0 )
			| ( in_array( 'XMP ', $types, true ) ? self::FLAG_XMP : 0 )
			| ( $this->existing_flags() & self::FLAG_ANIM );
		$header = chr( $flags ) . "\0\0\0" . substr( pack( 'V', $this->width - 1 ), 0, 3 ) . substr( pack( 'V', $this->height - 1 ), 0, 3 );
		$body   = 'WEBP';
		foreach ( array_merge( array( new PngChunk( 'VP8X', $header ) ), $icc, $image, $tail ) as $chunk ) {
			$body .= $chunk->type . pack( 'V', strlen( $chunk->data ) ) . $chunk->data . ( strlen( $chunk->data ) % 2 ? "\0" : '' );
		}
		return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
	}

	private function existing_flags(): int {
		foreach ( $this->chunks as $chunk ) {
			if ( 'VP8X' === $chunk->type && '' !== $chunk->data ) {
				return ord( $chunk->data[0] );
			}
		}
		return 0;
	}

	private function has_alpha(): bool {
		if ( $this->existing_flags() & self::FLAG_ALPHA ) {
			return true;
		}
		foreach ( $this->chunks as $chunk ) {
			if ( 'ALPH' === $chunk->type ) {
				return true;
			}
			if ( 'VP8L' === $chunk->type && strlen( $chunk->data ) >= 5 ) {
				$vp8l = self::read_u32_le( $chunk->data, 1 );
				return null !== $vp8l && 1 === ( ( $vp8l >> 28 ) & 1 );
			}
		}
		return false;
	}

	private static function read_u32_le( string $bytes, int $offset ): ?int {
		$unpacked = unpack( 'V', substr( $bytes, $offset, 4 ) );
		return is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : null;
	}

	private static function malformed(): LabelError {
		return new LabelError( 'malformed_image', __( 'The WebP file is damaged or incomplete.', 'hypertyr' ) );
	}
}
