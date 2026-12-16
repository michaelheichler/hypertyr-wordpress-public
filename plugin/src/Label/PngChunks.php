<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Inspection\ExifStrings;

final class PngChunks {

	public const MAX_CHUNKS   = 5000;
	private const SIGNATURE   = "\x89PNG\r\n\x1a\n";
	private const XMP_KEYWORD = 'XML:com.adobe.xmp';
	private const METADATA    = array( 'iCCP', 'tEXt', 'iTXt', 'zTXt', 'eXIf' );

	/**
	 * @param list<PngChunk> $chunks
	 */
	private function __construct( private array $chunks ) {}

	public static function parse( string $bytes ): self {
		if ( ! str_starts_with( $bytes, self::SIGNATURE ) ) {
			throw self::malformed();
		}
		$chunks = array();
		$offset = 8;
		$length = strlen( $bytes );
		while ( $offset < $length ) {
			if ( $offset + 12 > $length ) {
				throw self::malformed();
			}
			$unpacked = unpack( 'N', substr( $bytes, $offset, 4 ) );
			$size     = is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : null;
			if ( null === $size || $size > $length - $offset - 12 || count( $chunks ) >= self::MAX_CHUNKS ) {
				throw self::malformed();
			}
			$chunk    = new PngChunk( substr( $bytes, $offset + 4, 4 ), substr( $bytes, $offset + 8, $size ) );
			$chunks[] = $chunk;
			$offset  += 12 + $size;
			if ( 'IEND' === $chunk->type ) {
				break;
			}
		}
		if ( ! $chunks || 'IHDR' !== $chunks[0]->type || 'IEND' !== end( $chunks )->type ) {
			throw self::malformed();
		}
		return new self( $chunks );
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
		$kept = array_values( array_filter( $this->chunks, static fn ( PngChunk $chunk ): bool => ! in_array( $chunk->type, self::METADATA, true ) ) );
		array_splice( $kept, 1, 0, $metadata );
		$this->chunks = $kept;
	}

	/**
	 * @param list<int> $tags
	 */
	public function blank_exif( array $tags ): void {
		$this->chunks = array_map(
			static fn ( PngChunk $chunk ): PngChunk => 'eXIf' === $chunk->type ? new PngChunk( 'eXIf', ExifStrings::blank( $chunk->data, $tags ) ) : $chunk,
			$this->chunks
		);
	}

	public function reset_exif_orientation(): void {
		$this->chunks = array_map(
			static fn ( PngChunk $chunk ): PngChunk => 'eXIf' === $chunk->type ? new PngChunk( 'eXIf', ExifStrings::reset_orientation( $chunk->data ) ) : $chunk,
			$this->chunks
		);
	}

	public function xmp(): ?string {
		foreach ( $this->chunks as $chunk ) {
			if ( ! $chunk->is_xmp( self::XMP_KEYWORD ) ) {
				continue;
			}
			$pos = strlen( self::XMP_KEYWORD ) + 1;
			if ( strlen( $chunk->data ) < $pos + 2 ) {
				continue;
			}
			$compressed = ord( $chunk->data[ $pos ] );
			$pos       += 2;
			$lang_end   = strpos( $chunk->data, "\0", $pos );
			if ( false === $lang_end ) {
				continue;
			}
			$trans_end = strpos( $chunk->data, "\0", $lang_end + 1 );
			if ( false === $trans_end ) {
				continue;
			}
			$text = substr( $chunk->data, $trans_end + 1 );
			if ( 1 === $compressed ) {
				$decoded = @zlib_decode( $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return is_string( $decoded ) ? $decoded : null;
			}
			return $text;
		}
		return null;
	}

	public function set_xmp( string $packet ): void {
		$others = array_values( array_filter( $this->metadata(), static fn ( PngChunk $chunk ): bool => ! $chunk->is_xmp( self::XMP_KEYWORD ) ) );
		$this->replace_metadata( array_merge( $others, array( new PngChunk( 'iTXt', self::XMP_KEYWORD . "\0\0\0\0\0" . $packet ) ) ) );
	}

	public function bytes(): string {
		$out = self::SIGNATURE;
		foreach ( $this->chunks as $chunk ) {
			$out .= pack( 'N', strlen( $chunk->data ) ) . $chunk->type . $chunk->data . pack( 'N', crc32( $chunk->type . $chunk->data ) );
		}
		return $out;
	}

	private static function malformed(): LabelError {
		return new LabelError( 'malformed_image', __( 'The PNG file is damaged or incomplete.', 'hypertyr' ) );
	}
}
