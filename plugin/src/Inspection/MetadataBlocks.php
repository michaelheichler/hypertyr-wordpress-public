<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\JpegSegments;
use Hypertyr\Label\PngChunks;

// Because uploads reach tens of megabytes, only the metadata blocks are read.
final class MetadataBlocks {

	public const MAX_BLOCK      = 1048576;
	public const MAX_C2PA_BYTES = 4194304;
	private const EXIF_HEADER   = "Exif\0\0";
	private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";
	private const XMP_KEYWORD   = "XML:com.adobe.xmp\0";
	private const APP1          = 0xE1;
	private const APP11         = 0xEB;
	private const SOS           = 0xDA;
	private const EOI           = 0xD9;
	private const TEM           = 0x01;

	private string $tiff = '';
	private string $xmp  = '';
	private string $c2pa = '';
	/**
	 * @var array<int, array<int, string>>
	 */
	private array $app11_parts = array();

	/**
	 * @param resource $handle
	 */
	private function __construct( private $handle, private readonly bool $want_c2pa ) {}

	// Yield empty blocks on errors because hostile uploads must never warn.
	/**
	 * @return array{0: string, 1: string}
	 */
	public static function of_file( string $path ): array {
		[ $tiff, $xmp ] = self::of_file_with_c2pa( $path, false );
		return array( $tiff, $xmp );
	}

	/**
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function of_file_with_c2pa( string $path, bool $want_c2pa = true ): array {
		$handle = is_file( $path ) && is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return array( '', '', '' );
		}
		$blocks = new self( $handle, $want_c2pa );
		try {
			$blocks->walk( $blocks->read( 12 ) );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$blocks->finalize_app11();
		return array( $blocks->tiff, $blocks->xmp, $blocks->c2pa );
	}

	private function walk( string $head ): void {
		if ( str_starts_with( $head, "\xFF\xD8" ) ) {
			$this->jpeg();
		} elseif ( str_starts_with( $head, self::PNG_SIGNATURE ) ) {
			$this->png();
		} elseif ( str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			$this->webp();
		}
	}

	private function jpeg(): void {
		fseek( $this->handle, 2 );
		for ( $count = 0; $count < JpegSegments::MAX_SEGMENTS; $count++ ) {
			if ( $this->complete() ) {
				return;
			}
			$marker = $this->next_jpeg_marker();
			if ( null === $marker || self::SOS === $marker || self::EOI === $marker ) {
				return;
			}
			if ( self::TEM === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}
			$len_bytes = $this->read( 2 );
			if ( 2 !== strlen( $len_bytes ) ) {
				return;
			}
			$size = ( self::unpack_uint( 'n', $len_bytes ) ?? 1 ) - 2;
			if ( $size < 0 ) {
				return;
			}
			if ( self::APP1 === $marker ) {
				$data = $this->read_block( $size );
				if ( null === $data ) {
					$this->skip( $size );
				} elseif ( str_starts_with( $data, self::EXIF_HEADER ) ) {
					$this->keep_tiff( substr( $data, strlen( self::EXIF_HEADER ) ) );
				} elseif ( str_starts_with( $data, JpegSegments::XMP_HEADER ) ) {
					$this->keep_xmp( substr( $data, strlen( JpegSegments::XMP_HEADER ) ) );
				}
				continue;
			}
			if ( $this->want_c2pa && self::APP11 === $marker ) {
				$data = $this->read_block( $size );
				if ( null === $data ) {
					$this->skip( $size );
				} else {
					$this->collect_app11( $data );
				}
				continue;
			}
			$this->skip( $size );
		}
	}

	// Skip 0xFF fill bytes because ITU-T T.81 permits padding before markers.
	private function next_jpeg_marker(): ?int {
		$byte = $this->read( 1 );
		if ( "\xFF" !== $byte ) {
			return null;
		}
		while ( true ) {
			$next = $this->read( 1 );
			if ( '' === $next ) {
				return null;
			}
			$val = ord( $next );
			if ( 0xFF !== $val ) {
				return $val;
			}
		}
	}

	private function collect_app11( string $data ): void {
		// Slice at 8 or 16 bytes because ISO/IEC 18477-3 repeats box headers.
		if ( strlen( $data ) < 16 || 'JP' !== substr( $data, 0, 2 ) ) {
			return;
		}
		$en  = self::unpack_uint( 'n', substr( $data, 2, 2 ) );
		$seq = self::unpack_uint( 'N', substr( $data, 4, 4 ) );
		if ( null === $en || null === $seq ) {
			return;
		}
		$body = 1 === $seq ? substr( $data, 8 ) : substr( $data, 16 );

		$this->app11_parts[ $en ][ $seq ] = $body;
	}

	private function finalize_app11(): void {
		if ( array() === $this->app11_parts || '' !== $this->c2pa ) {
			return;
		}
		$assembled = '';
		foreach ( $this->app11_parts as $parts ) {
			ksort( $parts );
			$chunk = implode( '', $parts );
			if ( str_contains( $chunk, 'c2pa' ) || str_contains( $chunk, 'jumb' ) ) {
				if ( strlen( $assembled ) + strlen( $chunk ) <= self::MAX_C2PA_BYTES ) {
					$assembled .= $chunk;
				}
			}
		}
		$this->c2pa = $assembled;
	}

	private function png(): void {
		fseek( $this->handle, strlen( self::PNG_SIGNATURE ) );
		for ( $count = 0; $count < PngChunks::MAX_CHUNKS; $count++ ) {
			if ( $this->complete() ) {
				return;
			}
			$header = $this->read( 8 );
			if ( 8 !== strlen( $header ) ) {
				return;
			}
			$size = self::unpack_uint( 'N', substr( $header, 0, 4 ) );
			if ( null === $size ) {
				return;
			}
			$type = substr( $header, 4 );
			if ( 'IEND' === $type ) {
				return;
			}
			if ( 'caBX' === $type && $this->want_c2pa ) {
				$data = $size <= self::MAX_C2PA_BYTES ? $this->read( $size ) : null;
				if ( null === $data ) {
					$this->skip( $size );
				} elseif ( strlen( $this->c2pa ) + strlen( $data ) <= self::MAX_C2PA_BYTES ) {
					$this->c2pa .= $data;
				}
				$this->skip( 4 );
				continue;
			}
			$data = in_array( $type, array( 'eXIf', 'iTXt' ), true ) ? $this->read_block( $size ) : null;
			if ( null === $data ) {
				$this->skip( $size );
			} elseif ( 'eXIf' === $type ) {
				$this->keep_tiff( $data );
			} elseif ( str_starts_with( $data, self::XMP_KEYWORD ) ) {
				$this->keep_xmp( self::parse_itxt_xmp( $data ) );
			}
			$this->skip( 4 );
		}
	}

	// Skip two NUL fields because PNG iTXt stores lang and translated tags.
	public static function parse_itxt_xmp( string $data ): string {
		$pos = strlen( self::XMP_KEYWORD );
		if ( strlen( $data ) < $pos + 4 ) {
			return '';
		}
		$compressed = 1 === ord( $data[ $pos ] );
		$pos       += 2;
		$lang_end   = strpos( $data, "\0", $pos );
		if ( false === $lang_end ) {
			return '';
		}
		$trans_end = strpos( $data, "\0", $lang_end + 1 );
		if ( false === $trans_end ) {
			return '';
		}
		$payload = substr( $data, $trans_end + 1 );
		if ( ! $compressed ) {
			return $payload;
		}
		$inflated = @gzuncompress( $payload ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return is_string( $inflated ) ? $inflated : '';
	}

	private function webp(): void {
		for ( $count = 0; $count < PngChunks::MAX_CHUNKS; $count++ ) {
			if ( $this->complete() ) {
				return;
			}
			$header = $this->read( 8 );
			if ( 8 !== strlen( $header ) ) {
				return;
			}
			$size = self::unpack_uint( 'V', substr( $header, 4 ) );
			if ( null === $size ) {
				return;
			}
			$type = substr( $header, 0, 4 );
			if ( 'C2PA' === $type && $this->want_c2pa ) {
				$data = $size <= self::MAX_C2PA_BYTES ? $this->read( $size ) : null;
				if ( null === $data ) {
					$this->skip( $size );
				} elseif ( strlen( $this->c2pa ) + strlen( $data ) <= self::MAX_C2PA_BYTES ) {
					$this->c2pa .= $data;
				}
				$this->skip( $size % 2 );
				continue;
			}
			$data = in_array( $type, array( 'EXIF', 'XMP ' ), true ) ? $this->read_block( $size ) : null;
			if ( null === $data ) {
				$this->skip( $size );
			} elseif ( 'EXIF' === $type ) {
				$this->keep_tiff( str_starts_with( $data, self::EXIF_HEADER ) ? substr( $data, strlen( self::EXIF_HEADER ) ) : $data );
			} else {
				$this->keep_xmp( $data );
			}
			$this->skip( $size % 2 );
		}
	}

	private function complete(): bool {
		return '' !== $this->tiff && '' !== $this->xmp && ( ! $this->want_c2pa || '' !== $this->c2pa );
	}

	private function keep_tiff( string $tiff ): void {
		$this->tiff = '' === $this->tiff ? $tiff : $this->tiff;
	}

	private function keep_xmp( string $xmp ): void {
		$this->xmp = '' === $this->xmp ? $xmp : $this->xmp;
	}

	private function read_block( int $size ): ?string {
		return $size <= self::MAX_BLOCK ? $this->read( $size ) : null;
	}

	private function read( int $length ): string {
		if ( $length < 1 ) {
			return '';
		}
		$bytes = fread( $this->handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		return false === $bytes ? '' : $bytes;
	}

	private function skip( int $length ): void {
		fseek( $this->handle, $length, SEEK_CUR );
	}

	private static function unpack_uint( string $format, string $bytes ): ?int {
		$unpacked = unpack( $format, $bytes );
		return is_array( $unpacked ) && isset( $unpacked[1] ) && is_int( $unpacked[1] ) ? $unpacked[1] : null;
	}
}
