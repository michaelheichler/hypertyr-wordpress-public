<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PngChunkInspector {

	private const PNG_SIGNATURE   = "\x89PNG\r\n\x1a\n";
	private const PNG_TYPE_RE     = '/\A[A-Za-z]{4}\z/';
	private const PNG_ANIM_CHUNKS = array( 'acTL', 'fcTL', 'fdAT' );
	private const PNG_DEPTHS      = array(
		0 => array( 1, 2, 4, 8, 16 ),
		2 => array( 8, 16 ),
		3 => array( 1, 2, 4, 8 ),
		4 => array( 8, 16 ),
		6 => array( 8, 16 ),
	);

	/**
	 * @return array{int, int}
	 */
	public function inspect( string $bytes ): array {
		$total = strlen( $bytes );
		if ( $total < 33 || ! str_starts_with( $bytes, self::PNG_SIGNATURE ) ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG header signature is invalid.' );
		}
		$state  = self::initial_state();
		$offset = 8;
		while ( $offset < $total ) {
			if ( $state['has_iend'] ) {
				throw new BrandVerificationException( 'invalid_image', 'PNG contains trailing data after IEND.' );
			}
			list( $type, $data, $offset ) = $this->read_chunk( $bytes, $offset, $total );
			$state                        = $this->apply_chunk( $state, $type, $data );
		}
		return $this->finalize_state( $state );
	}

	/**
	 * @return array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool}
	 */
	private static function initial_state(): array {
		return array(
			'dims'           => null,
			'color_type'     => -1,
			'bit_depth'      => 0,
			'has_plte'       => false,
			'seen_idat'      => false,
			'has_idat_bytes' => false,
			'idat_closed'    => false,
			'has_iend'       => false,
		);
	}

	/**
	 * @param array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool} $state
	 * @return array{int, int}
	 */
	private function finalize_state( array $state ): array {
		if ( null === $state['dims'] || ! $state['has_idat_bytes'] || ! $state['has_iend'] ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG is missing required IHDR, IDAT, or IEND chunks.' );
		}
		if ( 3 === $state['color_type'] && ! $state['has_plte'] ) {
			throw new BrandVerificationException( 'invalid_image', 'Indexed PNG requires a PLTE chunk before IDAT.' );
		}
		return $state['dims'];
	}

	/**
	 * @return array{string, string, int}
	 */
	private function read_chunk( string $bytes, int $offset, int $total ): array {
		if ( $offset + 12 > $total ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG chunk header is truncated.' );
		}
		$len_info = unpack( 'Nlen', substr( $bytes, $offset, 4 ) );
		$length   = is_array( $len_info ) ? (int) $len_info['len'] : -1;
		if ( $length < 0 || $length > $total - $offset - 12 ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG chunk length exceeds file bounds.' );
		}
		$type = substr( $bytes, $offset + 4, 4 );
		if ( 1 !== preg_match( self::PNG_TYPE_RE, $type ) ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG chunk type is invalid.' );
		}
		$data = substr( $bytes, $offset + 8, $length );
		$crc  = substr( $bytes, $offset + 8 + $length, 4 );
		if ( ! hash_equals( $crc, hash( 'crc32b', $type . $data, true ) ) ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG chunk CRC mismatch.' );
		}
		return array( $type, $data, $offset + 12 + $length );
	}

	/**
	 * @param array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool} $state
	 * @return array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool}
	 */
	private function apply_chunk( array $state, string $type, string $data ): array {
		if ( in_array( $type, self::PNG_ANIM_CHUNKS, true ) ) {
			throw new BrandVerificationException( 'invalid_image', 'Animated PNG chunks are not allowed.' );
		}
		if ( null === $state['dims'] ) {
			list( $state['dims'], $state['color_type'], $state['bit_depth'] ) = $this->parse_ihdr( $type, $data );
			return $state;
		}
		if ( 'IHDR' === $type ) {
			throw new BrandVerificationException( 'invalid_image', 'Duplicate PNG IHDR chunk is not allowed.' );
		}
		if ( 'PLTE' === $type ) {
			return $this->apply_plte( $state, $data );
		}
		if ( 'IDAT' === $type ) {
			return $this->apply_idat( $state, $data );
		}
		$state['idat_closed'] = $state['idat_closed'] || $state['seen_idat'];
		if ( 'IEND' === $type ) {
			return $this->apply_iend( $state, $data );
		}
		return $state;
	}

	/**
	 * @param array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool} $state
	 * @return array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool}
	 */
	private function apply_plte( array $state, string $data ): array {
		if ( $state['has_plte'] || $state['seen_idat'] ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG PLTE chunk is duplicate or appears after IDAT.' );
		}
		if ( in_array( $state['color_type'], array( 0, 4 ), true ) ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG PLTE chunk is not allowed for grayscale images.' );
		}
		$this->assert_plte_length( $state['color_type'], $state['bit_depth'], strlen( $data ) );
		$state['has_plte'] = true;
		return $state;
	}

	private function assert_plte_length( int $color_type, int $bit_depth, int $length ): void {
		$max_bytes = 3 === $color_type ? 3 * ( 1 << $bit_depth ) : 768;
		if ( $length < 3 || $length > $max_bytes || 0 !== $length % 3 ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG PLTE chunk length is invalid.' );
		}
	}

	/**
	 * @param array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool} $state
	 * @return array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool}
	 */
	private function apply_idat( array $state, string $data ): array {
		if ( $state['idat_closed'] ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG IDAT chunks must be consecutive.' );
		}
		$state['seen_idat']      = true;
		$state['has_idat_bytes'] = $state['has_idat_bytes'] || '' !== $data;
		return $state;
	}

	/**
	 * @param array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool} $state
	 * @return array{dims: array{int, int}|null, color_type: int, bit_depth: int, has_plte: bool, seen_idat: bool, has_idat_bytes: bool, idat_closed: bool, has_iend: bool}
	 */
	private function apply_iend( array $state, string $data ): array {
		if ( '' !== $data ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG IEND chunk must be empty.' );
		}
		$state['has_iend'] = true;
		return $state;
	}

	/**
	 * @return array{array{int, int}, int, int}
	 */
	private function parse_ihdr( string $type, string $data ): array {
		if ( 'IHDR' !== $type || 13 !== strlen( $data ) ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG must begin with a 13-byte IHDR chunk.' );
		}
		$header = unpack( 'Nwidth/Nheight/Cdepth/Ccolor/Ccompression/Cfilter/Cinterlace', $data );
		if ( ! is_array( $header ) ) {
			throw new BrandVerificationException( 'invalid_image', 'Unable to decode PNG IHDR fields.' );
		}
		$color   = (int) $header['color'];
		$depth   = (int) $header['depth'];
		$allowed = self::PNG_DEPTHS[ $color ] ?? array();
		if ( ! in_array( $depth, $allowed, true )
			|| 0 !== (int) $header['compression']
			|| 0 !== (int) $header['filter']
			|| (int) $header['interlace'] > 1 ) {
			throw new BrandVerificationException( 'invalid_image', 'PNG IHDR color, depth, or filter settings are invalid.' );
		}
		$dims = RasterImageValidator::assert_dimensions( (int) $header['width'], (int) $header['height'] );
		return array( $dims, $color, $depth );
	}
}
