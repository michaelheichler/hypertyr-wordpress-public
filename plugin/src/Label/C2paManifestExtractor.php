<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Inspection\MetadataBlocks;

/**
 * @phpstan-type ExtractedManifest array{raw_store: string, orig_jumd: string, orig_manifests: array<int, string>, orig_prefix_length: int, active_manifest_label: string, active_manifest_payload_sha256: string, sanitized_store: string, thumbnails_stripped: int, oversized: bool}
 */
final class C2paManifestExtractor {

	public const MAX_STORE_BYTES = MetadataBlocks::MAX_C2PA_BYTES;
	private const MAX_DEPTH      = 16;
	// Reserve 8 or 16 bytes from 65533 because ISO/IEC 18477-3 adds headers.
	private const JPEG_FIRST_MAX = 65525;
	private const JPEG_CONT_MAX  = 65517;

	/**
	 * Extract the untouched C2PA JUMBF store from an image file and build its
	 * thumbnail-stripped copy (D110: every thumbnail `bidb` payload replaced by SHA-256).
	 *
	 * @return ExtractedManifest|null
	 */
	public static function extract_from_file( string $path, int $max_bytes = self::MAX_STORE_BYTES ): ?array {
		[ , , $raw ] = MetadataBlocks::of_file_with_c2pa( $path, true );
		if ( '' === $raw ) {
			return null;
		}
		if ( strlen( $raw ) > $max_bytes ) {
			return array(
				'raw_store'                      => '',
				'orig_jumd'                      => '',
				'orig_manifests'                 => array(),
				'orig_prefix_length'             => 0,
				'active_manifest_label'          => '',
				'active_manifest_payload_sha256' => '',
				'sanitized_store'                => '',
				'thumbnails_stripped'            => 0,
				'oversized'                      => true,
			);
		}
		return self::extract_from_bytes( $raw );
	}

	/**
	 * Parse a raw JUMBF `c2pa` superbox and produce its D110 thumbnail-stripped counterpart.
	 *
	 * @return ExtractedManifest|null
	 */
	public static function extract_from_bytes( string $raw ): ?array {
		$parsed = self::parse_superbox( $raw );
		if ( null === $parsed || '' === $parsed['jumd'] || array() === $parsed['children'] ) {
			return null;
		}
		$manifests = $parsed['children'];
		$active    = $manifests[ count( $manifests ) - 1 ];
		$label     = self::superbox_label( $active );
		$payload   = self::box_payload( $active );
		if ( '' === $label || '' === $payload ) {
			return null;
		}

		$stripped_count = 0;
		$sanitized      = self::strip_thumbnails( $raw, 0, $stripped_count );
		$prefix_len     = strlen( $parsed['jumd'] );
		foreach ( $manifests as $box ) {
			$prefix_len += strlen( $box );
		}

		return array(
			'raw_store'                      => $raw,
			'orig_jumd'                      => $parsed['jumd'],
			'orig_manifests'                 => $manifests,
			'orig_prefix_length'             => $prefix_len,
			'active_manifest_label'          => $label,
			'active_manifest_payload_sha256' => hash( 'sha256', $payload ),
			'sanitized_store'                => $sanitized,
			'thumbnails_stripped'            => $stripped_count,
			'oversized'                      => false,
		);
	}

	/**
	 * Combine untouched original manifest boxes + hypertyr's newly signed manifest box
	 * into a single valid JUMBF `c2pa` manifest store superbox.
	 *
	 * @param array<int, string> $orig_manifests
	 */
	public static function combine_store( string $orig_jumd, array $orig_manifests, string $hypertyr_manifest_box ): string {
		$inner = $orig_jumd . implode( '', $orig_manifests ) . $hypertyr_manifest_box;
		return self::wrap_box( 'jumb', $inner );
	}

	/**
	 * Format a raw JUMBF `c2pa` superbox into container-native embeddable bytes
	 * for JPEG (APP11), PNG (`caBX`), or WebP (`C2PA`).
	 */
	public static function format_embeddable( string $mime, string $raw_jumbf ): ?string {
		if ( '' === $raw_jumbf ) {
			return null;
		}
		if ( 'image/jpeg' === $mime ) {
			return self::format_jpeg_app11( $raw_jumbf );
		}
		if ( 'image/png' === $mime ) {
			$chunk_type = 'caBX';
			return pack( 'N', strlen( $raw_jumbf ) )
				. $chunk_type
				. $raw_jumbf
				. pack( 'N', crc32( $chunk_type . $raw_jumbf ) );
		}
		if ( 'image/webp' === $mime ) {
			$pad = ( 0 !== strlen( $raw_jumbf ) % 2 ) ? "\x00" : '';
			return 'C2PA' . pack( 'V', strlen( $raw_jumbf ) ) . $raw_jumbf . $pad;
		}
		return null;
	}

	/**
	 * Format ISO/IEC 18477-3 JPEG XT APP11 segments matching c2pa-rs format_embeddable("image/jpeg", ...).
	 */
	private static function format_jpeg_app11( string $raw_jumbf ): ?string {
		$total = strlen( $raw_jumbf );
		if ( $total < 8 ) {
			return null;
		}
		$lbox_tbox = substr( $raw_jumbf, 0, 8 );
		$out       = '';
		$offset    = 0;
		$seq       = 1;
		while ( $offset < $total ) {
			if ( 1 === $seq ) {
				$slice   = substr( $raw_jumbf, $offset, self::JPEG_FIRST_MAX );
				$body    = 'JP' . pack( 'nN', 0x0211, $seq ) . $slice;
				$offset += strlen( $slice );
			} else {
				$slice   = substr( $raw_jumbf, $offset, self::JPEG_CONT_MAX );
				$body    = 'JP' . pack( 'nN', 0x0211, $seq ) . $lbox_tbox . $slice;
				$offset += strlen( $slice );
			}
			$out .= "\xFF\xEB" . pack( 'n', strlen( $body ) + 2 ) . $body;
			++$seq;
		}
		return $out;
	}

	/**
	 * Parse a JUMBF superbox into its `jumd` description box and child boxes.
	 *
	 * @return array{jumd: string, children: array<int, string>}|null
	 */
	public static function parse_superbox( string $box ): ?array {
		$len = strlen( $box );
		if ( $len < 16 ) {
			return null;
		}
		$size = self::read_u32( $box, 0 );
		$type = substr( $box, 4, 4 );
		$pos  = 8;
		if ( null === $size || 'jumb' !== $type ) {
			return null;
		}
		if ( 1 === $size ) {
			$size = self::read_u64( $box, 8 );
			if ( null === $size ) {
				return null;
			}
			$pos = 16;
		} elseif ( 0 === $size ) {
			$size = $len;
		}
		$end      = min( $len, $size );
		$jumd     = '';
		$children = array();
		while ( $pos + 8 <= $end ) {
			$header = self::read_box_header( $box, $pos, $end );
			if ( null === $header ) {
				return null;
			}
			[ $csz, $ctype ] = $header;
			$chunk           = substr( $box, $pos, $csz );
			if ( 'jumd' === $ctype && '' === $jumd ) {
				$jumd = $chunk;
			} else {
				$children[] = $chunk;
			}
			$pos += $csz;
		}
		return array(
			'jumd'     => $jumd,
			'children' => $children,
		);
	}

	/**
	 * Read the null-terminated UTF-8 label from a JUMBF superbox's `jumd` header.
	 */
	public static function superbox_label( string $box ): string {
		$parsed = self::parse_superbox( $box );
		if ( null === $parsed || '' === $parsed['jumd'] ) {
			return '';
		}
		$body = self::box_payload( $parsed['jumd'] );
		if ( strlen( $body ) < 18 ) {
			return '';
		}
		$toggles = ord( $body[16] );
		if ( 0 === ( $toggles & 0x02 ) ) {
			return '';
		}
		$rest = substr( $body, 17 );
		$nul  = strpos( $rest, "\0" );
		return false === $nul ? '' : substr( $rest, 0, $nul );
	}

	/**
	 * Return the payload bytes of a JUMBF box after its 8-byte (or 16-byte extended) header.
	 */
	public static function box_payload( string $box ): string {
		if ( strlen( $box ) < 8 ) {
			return '';
		}
		$size = self::read_u32( $box, 0 );
		if ( null === $size ) {
			return '';
		}
		$hdr = 1 === $size ? 16 : 8;
		return strlen( $box ) >= $hdr ? substr( $box, $hdr ) : '';
	}

	/**
	 * Recursively strip embedded thumbnail binary data (`bidb` inside `c2pa.thumbnail.*`),
	 * replacing each thumbnail image payload with its 32-byte SHA-256 digest (D110).
	 */
	private static function strip_thumbnails( string $data, int $depth, int &$count ): string {
		if ( $depth > self::MAX_DEPTH ) {
			return $data;
		}
		$out = '';
		$pos = 0;
		$len = strlen( $data );
		while ( $pos + 8 <= $len ) {
			$header = self::read_box_header( $data, $pos, $len );
			if ( null === $header ) {
				$out .= substr( $data, $pos );
				break;
			}
			[ $sz, $type, $hdr ] = $header;
			$box                 = substr( $data, $pos, $sz );
			if ( 'jumb' === $type ) {
				$inner = substr( $box, $hdr );
				$label = self::superbox_label( $box );
				if ( str_starts_with( $label, 'c2pa.thumbnail.' ) ) {
					$out .= self::replace_thumbnail_bidb( $inner, $count );
				} else {
					$out .= self::wrap_box( 'jumb', self::strip_thumbnails( $inner, $depth + 1, $count ) );
				}
			} else {
				$out .= $box;
			}
			$pos += $sz;
		}
		return $out;
	}

	private static function replace_thumbnail_bidb( string $inner, int &$count ): string {
		$new_inner = '';
		$pos       = 0;
		$len       = strlen( $inner );
		while ( $pos + 8 <= $len ) {
			$header = self::read_box_header( $inner, $pos, $len );
			if ( null === $header ) {
				$new_inner .= substr( $inner, $pos );
				break;
			}
			[ $csz, $ctype, $chdr ] = $header;
			$cbox                   = substr( $inner, $pos, $csz );
			if ( 'bidb' === $ctype ) {
				$digest     = hash( 'sha256', substr( $cbox, $chdr ), true );
				$new_inner .= self::wrap_box( 'bidb', $digest );
				++$count;
			} else {
				$new_inner .= $cbox;
			}
			$pos += $csz;
		}
		return self::wrap_box( 'jumb', $new_inner );
	}

	/**
	 * @return array{0: int, 1: string, 2: int}|null
	 */
	private static function read_box_header( string $bytes, int $pos, int $end ): ?array {
		$sz = self::read_u32( $bytes, $pos );
		if ( null === $sz ) {
			return null;
		}
		$type = substr( $bytes, $pos + 4, 4 );
		$hdr  = 8;
		if ( 1 === $sz ) {
			if ( $pos + 16 > $end ) {
				return null;
			}
			$sz  = self::read_u64( $bytes, $pos + 8 );
			$hdr = 16;
		} elseif ( 0 === $sz ) {
			$sz = $end - $pos;
		}
		if ( null === $sz || $sz < $hdr || $pos + $sz > $end ) {
			return null;
		}
		return array( $sz, $type, $hdr );
	}

	private static function read_u32( string $bytes, int $offset ): ?int {
		$unpacked = unpack( 'N', substr( $bytes, $offset, 4 ) );
		return is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : null;
	}

	private static function read_u64( string $bytes, int $offset ): ?int {
		$unpacked = unpack( 'J', substr( $bytes, $offset, 8 ) );
		return is_array( $unpacked ) && is_int( $unpacked[1] ?? null ) ? $unpacked[1] : null;
	}

	private static function wrap_box( string $type, string $payload ): string {
		$total = 8 + strlen( $payload );
		if ( $total > 0xFFFFFFFF ) {
			return pack( 'N', 1 ) . $type . pack( 'J', 16 + strlen( $payload ) ) . $payload;
		}
		return pack( 'N', $total ) . $type . $payload;
	}
}
