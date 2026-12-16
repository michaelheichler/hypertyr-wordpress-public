<?php

declare(strict_types=1);

namespace Hypertyr\Label;

/**
 * @phpstan-type Range array{0: int, 1: int}
 * @phpstan-type Inspection array{status: string, mime: ?string, raw_store: string, c2pa_ranges: list<Range>}
 * @phpstan-type App11Group array{en: int, parts: array<int, string>, ranges: list<Range>, total: int, oversized: bool, bad_seq: bool, first: string}
 */
final class C2paJpegApp11 {

	private const JPEG_C2PA_EN = 0x0211;
	private const MAX_ITEMS    = 5000;

	/**
	 * @return Inspection
	 */
	public static function inspect( \SplFileObject $file, int $size, int $max_bytes ): array {
		$file->fseek( 2 );
		$pos    = 2;
		$groups = array();
		for ( $count = 0; $count < self::MAX_ITEMS && $pos < $size; $count++ ) {
			$start  = $pos;
			$marker = self::read_marker( $file, $pos, $size );
			if ( null === $marker ) {
				return C2paContainer::fail_result( 'image/jpeg' );
			}
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				return self::finalize( $groups, $max_bytes );
			}
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}
			$next_pos = self::consume_segment( $file, $groups, array( $marker, $start, $pos, $size, $max_bytes ) );
			if ( null === $next_pos ) {
				return C2paContainer::fail_result( 'image/jpeg' );
			}
			$pos = $next_pos;
		}
		return C2paContainer::fail_result( 'image/jpeg' );
	}

	/**
	 * @param array<int, list<App11Group>>                  $groups
	 * @param array{0: int, 1: int, 2: int, 3: int, 4: int} $meta
	 */
	private static function consume_segment( \SplFileObject $file, array &$groups, array $meta ): ?int {
		[ $marker, $start, $pos, $size, $max_bytes ] = $meta;
		$seg_len                                     = $pos + 2 <= $size ? C2paContainer::unpack_int( 'n', (string) $file->fread( 2 ) ) : null;
		if ( null === $seg_len || $seg_len < 2 || $pos + $seg_len > $size ) {
			return null;
		}
		$seg_end = $pos + $seg_len;
		if ( 0xEB !== $marker || $seg_len < 18 ) {
			$file->fseek( $seg_end );
			return $seg_end;
		}
		$body = $file->fread( $seg_len - 2 );
		if ( ! is_string( $body ) || strlen( $body ) !== $seg_len - 2 ) {
			return null;
		}
		$groups = self::collect( $groups, $body, array( $start, $seg_end, $max_bytes ) );
		return $seg_end;
	}

	private static function read_marker( \SplFileObject $file, int &$pos, int $size ): ?int {
		if ( "\xFF" !== $file->fread( 1 ) ) {
			return null;
		}
		++$pos;
		while ( $pos < $size ) {
			$next = $file->fread( 1 );
			++$pos;
			if ( ! is_string( $next ) || '' === $next ) {
				return null;
			}
			if ( "\xFF" !== $next ) {
				return ord( $next );
			}
		}
		return null;
	}

	/**
	 * @param array<int, list<App11Group>>  $groups
	 * @param array{0: int, 1: int, 2: int} $span
	 * @return array<int, list<App11Group>>
	 */
	private static function collect( array $groups, string $body, array $span ): array {
		if ( 'JP' !== substr( $body, 0, 2 ) || 'jumb' !== substr( $body, 12, 4 ) ) {
			return $groups;
		}
		$en  = C2paContainer::unpack_int( 'n', substr( $body, 2, 2 ) );
		$seq = C2paContainer::unpack_int( 'N', substr( $body, 4, 4 ) );
		if ( null === $en || null === $seq ) {
			return $groups;
		}
		$list = $groups[ $en ] ?? array();
		$idx  = count( $list ) - 1;
		if ( $idx < 0 || ( 1 === $seq && isset( $list[ $idx ]['parts'][1] ) ) ) {
			$list[] = self::empty_group( $en );
			$idx    = count( $list ) - 1;
		}
		$list[ $idx ]  = self::append_packet( $list[ $idx ], $body, array( $seq, $span[0], $span[1], $span[2] ) );
		$groups[ $en ] = $list;
		return $groups;
	}

	/**
	 * @return App11Group
	 */
	private static function empty_group( int $en ): array {
		return array(
			'en'        => $en,
			'parts'     => array(),
			'ranges'    => array(),
			'total'     => 0,
			'oversized' => false,
			'bad_seq'   => false,
			'first'     => '',
		);
	}

	/**
	 * @param App11Group                         $group
	 * @param array{0: int, 1: int, 2: int, 3: int} $meta
	 * @return App11Group
	 */
	private static function append_packet( array $group, string $body, array $meta ): array {
		[ $seq, $start, $end, $max_bytes ] = $meta;
		if ( $seq < 1 || isset( $group['parts'][ $seq ] ) ) {
			$group['bad_seq'] = true;
			return $group;
		}
		$slice             = 1 === $seq ? substr( $body, 8 ) : substr( $body, 16 );
		$group['ranges'][] = array( $start, $end );
		$group['total']   += strlen( $slice );
		$group['first']    = 1 === $seq ? substr( $slice, 0, 64 ) : $group['first'];
		if ( $group['total'] > $max_bytes ) {
			$group['oversized'] = true;
			$group['parts']     = array();
			return $group;
		}
		if ( ! $group['oversized'] ) {
			$group['parts'][ $seq ] = $slice;
		}
		return $group;
	}

	/**
	 * @param array<int, list<App11Group>> $groups
	 * @return Inspection
	 */
	private static function finalize( array $groups, int $max_bytes ): array {
		$flat  = array();
		$found = null;
		foreach ( $groups as $list ) {
			array_push( $flat, ...$list );
		}
		foreach ( $flat as $group ) {
			$eval = self::evaluate( $group, $max_bytes );
			if ( null === $eval ) {
				continue;
			}
			if ( C2paContainer::STATUS_VALID !== $eval['status'] || null !== $found ) {
				return C2paContainer::STATUS_VALID !== $eval['status'] ? $eval : C2paContainer::fail_result( 'image/jpeg' );
			}
			$found = $eval;
		}
		return $found ?? C2paContainer::fail_result( 'image/jpeg', C2paContainer::STATUS_ABSENT );
	}

	/**
	 * @param App11Group $group
	 * @return Inspection|null
	 */
	private static function evaluate( array $group, int $max_bytes ): ?array {
		if ( ! self::is_c2pa_candidate( $group['first'], $group['en'] ) ) {
			return null;
		}
		if ( $group['oversized'] ) {
			return C2paContainer::fail_result( 'image/jpeg', C2paContainer::STATUS_OVERSIZED );
		}
		$parts = $group['parts'];
		ksort( $parts );
		if ( $group['bad_seq'] || array() === $parts || array_keys( $parts ) !== range( 1, count( $parts ) ) ) {
			return C2paContainer::fail_result( 'image/jpeg' );
		}
		$assembled = implode( '', $parts );
		if ( strlen( $assembled ) > $max_bytes ) {
			return C2paContainer::fail_result( 'image/jpeg', C2paContainer::STATUS_OVERSIZED );
		}
		return C2paContainer::verify_payload( 'image/jpeg', $assembled, $group['ranges'] );
	}

	private static function is_c2pa_candidate( string $first, int $en ): bool {
		if ( '' === $first ) {
			return self::JPEG_C2PA_EN === $en;
		}
		if ( strlen( $first ) < 8 || 'jumb' !== substr( $first, 4, 4 ) ) {
			return false;
		}
		$inner = 1 === C2paContainer::unpack_int( 'N', substr( $first, 0, 4 ) ) ? 16 : 8;
		if ( strlen( $first ) >= $inner + 12 && 'jumd' === substr( $first, $inner + 4, 4 ) ) {
			$uuid = $inner + ( 1 === C2paContainer::unpack_int( 'N', substr( $first, $inner, 4 ) ) ? 16 : 8 );
			return strlen( $first ) >= $uuid + 4 ? 'c2pa' === substr( $first, $uuid, 4 ) : self::JPEG_C2PA_EN === $en;
		}
		return self::JPEG_C2PA_EN === $en;
	}
}
