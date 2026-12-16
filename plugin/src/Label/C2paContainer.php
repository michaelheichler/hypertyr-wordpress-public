<?php

declare(strict_types=1);

namespace Hypertyr\Label;

/**
 * @phpstan-type Range array{0: int, 1: int}
 * @phpstan-type Inspection array{status: string, mime: ?string, raw_store: string, c2pa_ranges: list<Range>}
 */
final class C2paContainer {

	public const STATUS_ABSENT    = 'absent';
	public const STATUS_VALID     = 'valid';
	public const STATUS_OVERSIZED = 'oversized';
	public const STATUS_MALFORMED = 'malformed';

	private const MAX_ITEMS = 5000;

	public static function mime_of( string $head ): ?string {
		if ( strlen( $head ) < 12 ) {
			return null;
		}
		if ( "\xFF\xD8" === substr( $head, 0, 2 ) ) {
			return 'image/jpeg';
		}
		if ( "\x89PNG\r\n\x1A\n" === substr( $head, 0, 8 ) ) {
			return 'image/png';
		}
		return 'RIFF' === substr( $head, 0, 4 ) && 'WEBP' === substr( $head, 8, 4 ) ? 'image/webp' : null;
	}

	public static function asset_hash_of( string $bytes, string $mime ): string {
		if ( 'image/webp' !== $mime ) {
			return hash( 'sha256', $bytes );
		}
		$padded = ( 0 !== strlen( $bytes ) % 2 ) ? $bytes . "\x00" : $bytes;
		return hash( 'sha256', substr( $padded, 0, 4 ) . substr( $padded, 8 ) );
	}

	/**
	 * @return Inspection
	 */
	public static function inspect_file( string $path, int $max_bytes = C2paManifestExtractor::MAX_STORE_BYTES ): array {
		$size = is_file( $path ) && is_readable( $path ) ? filesize( $path ) : false;
		if ( false === $size || $size < 12 ) {
			return self::fail_result( null );
		}
		try {
			return self::inspect_stream( new \SplFileObject( $path, 'rb' ), $size, $max_bytes );
		} catch ( \RuntimeException ) {
			return self::fail_result( null );
		}
	}

	/**
	 * @return Inspection
	 */
	public static function inspect_bytes( string $raw, ?string $mime = null, int $max_bytes = C2paManifestExtractor::MAX_STORE_BYTES ): array {
		$detected = self::mime_of( $raw );
		if ( null === $detected || ( null !== $mime && $mime !== $detected ) ) {
			return self::fail_result( null );
		}
		$stream = new \SplTempFileObject( 2097152 );
		$stream->fwrite( $raw );
		$stream->rewind();
		return self::inspect_stream( $stream, strlen( $raw ), $max_bytes );
	}

	public static function strip_bytes( string $raw, ?string $mime = null, int $max_bytes = C2paManifestExtractor::MAX_STORE_BYTES ): ?string {
		$info = self::inspect_bytes( $raw, $mime, $max_bytes );
		if ( self::STATUS_ABSENT === $info['status'] ) {
			return $raw;
		}
		if ( self::STATUS_VALID !== $info['status'] || array() === $info['c2pa_ranges'] ) {
			return null;
		}
		$ranges = $info['c2pa_ranges'];
		usort( $ranges, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		$out    = '';
		$cursor = 0;
		$len    = strlen( $raw );
		foreach ( $ranges as [ $start, $end ] ) {
			if ( $start < $cursor || $end > $len || $end < $start ) {
				return null;
			}
			$out   .= substr( $raw, $cursor, $start - $cursor );
			$cursor = $end;
		}
		$out .= substr( $raw, $cursor );
		return 'image/webp' === $info['mime']
			? ( strlen( $out ) >= 12 ? 'RIFF' . pack( 'V', strlen( $out ) - 8 ) . substr( $out, 8 ) : null )
			: $out;
	}

	public static function validate_embeddable( string $mime, string $embeddable ): bool {
		if ( '' === $embeddable ) {
			return false;
		}
		$wrapped = match ( $mime ) {
			'image/jpeg' => array( "\xFF\xD8" . $embeddable . "\xFF\xD9", 2 ),
			'image/png'  => array( "\x89PNG\r\n\x1A\n" . pack( 'N', 13 ) . 'IHDR' . str_repeat( "\x00", 13 ) . pack( 'N', crc32( 'IHDR' . str_repeat( "\x00", 13 ) ) ) . $embeddable . pack( 'N', 0 ) . 'IEND' . pack( 'N', crc32( 'IEND' ) ), 33 ),
			'image/webp' => array( 'RIFF' . pack( 'V', 16 + strlen( $embeddable ) ) . 'WEBPVP8 ' . pack( 'V', 4 ) . "\x00\x00\x00\x00" . $embeddable, 24 ),
			default      => null,
		};
		if ( null === $wrapped ) {
			return false;
		}
		$info = self::inspect_bytes( $wrapped[0], $mime );
		return self::STATUS_VALID === $info['status'] && self::covers_exact( $info['c2pa_ranges'], $wrapped[1], $wrapped[1] + strlen( $embeddable ) );
	}

	/**
	 * @param list<Range> $ranges
	 * @return Inspection
	 */
	public static function verify_payload( string $mime, string $payload, array $ranges ): array {
		if ( null === C2paStore::parse_store_strict( $payload, false ) ) {
			return self::fail_result( $mime );
		}
		return array(
			'status'      => self::STATUS_VALID,
			'mime'        => $mime,
			'raw_store'   => $payload,
			'c2pa_ranges' => $ranges,
		);
	}

	/**
	 * @return Inspection
	 */
	public static function fail_result( ?string $mime, string $status = self::STATUS_MALFORMED ): array {
		return array(
			'status'      => $status,
			'mime'        => $mime,
			'raw_store'   => '',
			'c2pa_ranges' => array(),
		);
	}

	public static function unpack_int( string $format, string $bytes ): ?int {
		$unpacked = unpack( $format, $bytes );
		return is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : null;
	}

	/**
	 * @return Inspection
	 */
	private static function inspect_stream( \SplFileObject $file, int $size, int $max_bytes ): array {
		$head = $file->fread( 12 );
		return match ( is_string( $head ) ? self::mime_of( $head ) : null ) {
			'image/jpeg' => C2paJpegApp11::inspect( $file, $size, $max_bytes ),
			'image/png'  => self::inspect_png( $file, $size, $max_bytes ),
			'image/webp' => self::inspect_webp( $file, $size, $max_bytes ),
			default      => self::fail_result( null ),
		};
	}

	/**
	 * @return Inspection
	 */
	private static function inspect_png( \SplFileObject $file, int $size, int $max_bytes ): array {
		$file->fseek( 8 );
		$pos   = 8;
		$found = null;
		for ( $count = 0; $count < self::MAX_ITEMS && $pos + 12 <= $size; $count++ ) {
			$hdr  = $file->fread( 8 );
			$len  = is_string( $hdr ) && 8 === strlen( $hdr ) ? self::unpack_int( 'N', substr( $hdr, 0, 4 ) ) : null;
			$type = is_string( $hdr ) && 8 === strlen( $hdr ) ? substr( $hdr, 4, 4 ) : '';
			if ( null === $len || $len > $size - $pos - 12 || ( 0 === $count && ( 'IHDR' !== $type || $len < 13 ) ) ) {
				return self::fail_result( 'image/png' );
			}
			$end = $pos + 12 + $len;
			if ( 'caBX' === $type ) {
				$cabx = self::read_png_cabx( $file, array( $pos, $len, $max_bytes ) );
				if ( self::STATUS_VALID !== $cabx['status'] || null !== $found ) {
					return self::STATUS_VALID !== $cabx['status'] ? $cabx : self::fail_result( 'image/png' );
				}
				$found = $cabx;
			} else {
				$file->fseek( $end );
			}
			$pos = $end;
			if ( 'IEND' === $type ) {
				return $found ?? self::fail_result( 'image/png', self::STATUS_ABSENT );
			}
		}
		return self::fail_result( 'image/png' );
	}

	/**
	 * @param array{0: int, 1: int, 2: int} $meta
	 * @return Inspection
	 */
	private static function read_png_cabx( \SplFileObject $file, array $meta ): array {
		[ $pos, $len, $max_bytes ] = $meta;
		if ( $len > $max_bytes ) {
			return self::fail_result( 'image/png', self::STATUS_OVERSIZED );
		}
		$payload = $len > 0 ? $file->fread( $len ) : '';
		$crc     = $file->fread( 4 );
		if ( ! is_string( $payload ) || strlen( $payload ) !== $len || pack( 'N', crc32( 'caBX' . $payload ) ) !== $crc ) {
			return self::fail_result( 'image/png' );
		}
		return self::verify_payload( 'image/png', $payload, array( array( $pos, $pos + 12 + $len ) ) );
	}

	/**
	 * @return Inspection
	 */
	private static function inspect_webp( \SplFileObject $file, int $size, int $max_bytes ): array {
		$file->fseek( 4 );
		$riff = self::unpack_int( 'V', (string) $file->fread( 4 ) );
		if ( null === $riff || $riff < 4 || 8 + $riff > $size ) {
			return self::fail_result( 'image/webp' );
		}
		$end   = 8 + $riff;
		$pos   = 12;
		$found = null;
		$file->fseek( 12 );
		for ( $count = 0; $count < self::MAX_ITEMS && $pos < $end; $count++ ) {
			$hdr  = $pos + 8 <= $end ? $file->fread( 8 ) : false;
			$type = is_string( $hdr ) && 8 === strlen( $hdr ) ? substr( $hdr, 0, 4 ) : '';
			$len  = is_string( $hdr ) && 8 === strlen( $hdr ) ? self::unpack_int( 'V', substr( $hdr, 4, 4 ) ) : null;
			if ( null === $len || $len > $end - $pos - 8 ) {
				return self::fail_result( 'image/webp' );
			}
			$padded    = $pos + 8 + $len + ( $len % 2 );
			$chunk_end = $padded <= $end ? $padded : $pos + 8 + $len;
			if ( 'C2PA' === $type ) {
				$c2pa = self::read_webp_c2pa( $file, array( $pos, $len, $chunk_end, $max_bytes ) );
				if ( self::STATUS_VALID !== $c2pa['status'] || null !== $found ) {
					return self::STATUS_VALID !== $c2pa['status'] ? $c2pa : self::fail_result( 'image/webp' );
				}
				$found = $c2pa;
			}
			$file->fseek( $chunk_end );
			$pos = $chunk_end;
		}
		return $pos === $end && $pos > 12 ? ( $found ?? self::fail_result( 'image/webp', self::STATUS_ABSENT ) ) : self::fail_result( 'image/webp' );
	}

	/**
	 * @param array{0: int, 1: int, 2: int, 3: int} $meta
	 * @return Inspection
	 */
	private static function read_webp_c2pa( \SplFileObject $file, array $meta ): array {
		[ $pos, $len, $chunk_end, $max_bytes ] = $meta;
		if ( $len > $max_bytes ) {
			return self::fail_result( 'image/webp', self::STATUS_OVERSIZED );
		}
		$payload = $len > 0 ? $file->fread( $len ) : '';
		if ( ! is_string( $payload ) || strlen( $payload ) !== $len ) {
			return self::fail_result( 'image/webp' );
		}
		return self::verify_payload( 'image/webp', $payload, array( array( $pos, $chunk_end ) ) );
	}

	/**
	 * @param list<Range> $ranges
	 */
	private static function covers_exact( array $ranges, int $start, int $end ): bool {
		if ( array() === $ranges ) {
			return false;
		}
		usort( $ranges, static fn ( array $a, array $b ): int => $a[0] <=> $b[0] );
		$cursor = $start;
		foreach ( $ranges as [ $a, $b ] ) {
			if ( $a !== $cursor || $b <= $a ) {
				return false;
			}
			$cursor = $b;
		}
		return $cursor === $end;
	}
}
