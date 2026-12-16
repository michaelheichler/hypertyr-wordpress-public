<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

final class CborDecoder {

	private const MAX_DEPTH = 32;
	private const MAX_ITEMS = 4096;

	private int $offset = 0;
	private int $length;

	private function __construct( private readonly string $bytes ) {
		$this->length = strlen( $bytes );
	}

	public static function decode( string $bytes ): mixed {
		if ( '' === $bytes ) {
			return null;
		}
		$decoder = new self( $bytes );
		try {
			return $decoder->read_item( 0 );
		} catch ( \RuntimeException ) {
			return null;
		}
	}

	private function read_item( int $depth ): mixed {
		if ( $depth > self::MAX_DEPTH || $this->offset >= $this->length ) {
			throw new \RuntimeException( 'cbor_eof' );
		}
		$initial = ord( $this->bytes[ $this->offset++ ] );
		$major   = $initial >> 5;
		$info    = $initial & 0x1F;

		return match ( $major ) {
			0 => $this->read_uint( $info ),
			1 => -1 - $this->read_uint( $info ),
			2 => $this->read_bytes_value( $info, 2 ),
			3 => $this->read_bytes_value( $info, 3 ),
			4 => $this->read_array( $info, $depth + 1 ),
			5 => $this->read_map( $info, $depth + 1 ),
			6 => $this->read_tagged( $info, $depth + 1 ),
			default => $this->read_simple( $info ),
		};
	}

	private function read_uint( int $info ): int {
		if ( $info < 24 ) {
			return $info;
		}
		if ( 24 === $info ) {
			return ord( $this->take( 1 ) );
		}
		if ( 25 === $info ) {
			return $this->unpack_int( 'n', $this->take( 2 ) );
		}
		if ( 26 === $info ) {
			return $this->unpack_int( 'N', $this->take( 4 ) );
		}
		if ( 27 === $info ) {
			return $this->unpack_int( 'J', $this->take( 8 ) );
		}
		throw new \RuntimeException( 'cbor_invalid_uint' );
	}

	private function read_bytes_value( int $info, int $expected_major ): string {
		if ( 31 === $info ) {
			$out   = '';
			$count = 0;
			while ( $this->offset < $this->length && 0xFF !== ord( $this->bytes[ $this->offset ] ) ) {
				if ( ++$count > self::MAX_ITEMS ) {
					throw new \RuntimeException( 'cbor_limit' );
				}
				$chunk_initial = ord( $this->bytes[ $this->offset++ ] );
				if ( ( $chunk_initial >> 5 ) !== $expected_major ) {
					throw new \RuntimeException( 'cbor_chunk_mismatch' );
				}
				$len  = $this->read_uint( $chunk_initial & 0x1F );
				$out .= $this->take( $len );
			}
			if ( $this->offset >= $this->length ) {
				throw new \RuntimeException( 'cbor_unterminated' );
			}
			++$this->offset;
			return $out;
		}
		$len = $this->read_uint( $info );
		return $this->take( $len );
	}

	/**
	 * @return list<mixed>
	 */
	private function read_array( int $info, int $depth ): array {
		$out = array();
		if ( 31 === $info ) {
			while ( $this->offset < $this->length && 0xFF !== ord( $this->bytes[ $this->offset ] ) ) {
				if ( count( $out ) >= self::MAX_ITEMS ) {
					throw new \RuntimeException( 'cbor_limit' );
				}
				$out[] = $this->read_item( $depth );
			}
			if ( $this->offset >= $this->length ) {
				throw new \RuntimeException( 'cbor_unterminated' );
			}
			++$this->offset;
			return $out;
		}
		$count = $this->read_uint( $info );
		if ( $count > self::MAX_ITEMS ) {
			throw new \RuntimeException( 'cbor_limit' );
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$out[] = $this->read_item( $depth );
		}
		return $out;
	}

	/**
	 * @return array<int|string, mixed>
	 */
	private function read_map( int $info, int $depth ): array {
		$out = array();
		if ( 31 === $info ) {
			while ( $this->offset < $this->length && 0xFF !== ord( $this->bytes[ $this->offset ] ) ) {
				if ( count( $out ) >= self::MAX_ITEMS ) {
					throw new \RuntimeException( 'cbor_limit' );
				}
				$key = $this->read_item( $depth );
				$val = $this->read_item( $depth );
				$out[ is_int( $key ) || is_string( $key ) ? $key : '' ] = $val;
			}
			if ( $this->offset >= $this->length ) {
				throw new \RuntimeException( 'cbor_unterminated' );
			}
			++$this->offset;
			return $out;
		}
		$count = $this->read_uint( $info );
		if ( $count > self::MAX_ITEMS ) {
			throw new \RuntimeException( 'cbor_limit' );
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->read_item( $depth );
			$val = $this->read_item( $depth );
			if ( is_int( $key ) || is_string( $key ) ) {
				$out[ $key ] = $val;
			}
		}
		return $out;
	}

	private function read_tagged( int $info, int $depth ): mixed {
		$this->read_uint( $info );
		return $this->read_item( $depth );
	}

	private function read_simple( int $info ): mixed {
		return match ( $info ) {
			20 => false,
			21 => true,
			22, 23 => null,
			24 => ord( $this->take( 1 ) ),
			25 => $this->read_float16(),
			26 => $this->unpack_float( 'G', $this->take( 4 ) ),
			27 => $this->unpack_float( 'E', $this->take( 8 ) ),
			default => null,
		};
	}

	private function read_float16(): float {
		$half = $this->unpack_int( 'n', $this->take( 2 ) );
		$exp  = ( $half >> 10 ) & 0x1F;
		$mant = $half & 0x3FF;
		$sign = ( $half & 0x8000 ) ? -1.0 : 1.0;
		if ( 0 === $exp ) {
			return $sign * ( $mant / 1024.0 ) * ( 2 ** -14 );
		}
		if ( 31 === $exp ) {
			return 0 === $mant ? $sign * INF : NAN;
		}
		return $sign * ( 1.0 + $mant / 1024.0 ) * ( 2 ** ( $exp - 15 ) );
	}

	private function take( int $n ): string {
		if ( $n < 0 || $this->offset + $n > $this->length ) {
			throw new \RuntimeException( 'cbor_eof' );
		}
		$slice         = substr( $this->bytes, $this->offset, $n );
		$this->offset += $n;
		return $slice;
	}

	private function unpack_int( string $format, string $bytes ): int {
		$unpacked = unpack( $format, $bytes );
		if ( ! is_array( $unpacked ) || ! isset( $unpacked[1] ) || ! is_int( $unpacked[1] ) ) {
			throw new \RuntimeException( 'cbor_unpack_failed' );
		}
		return $unpacked[1];
	}

	private function unpack_float( string $format, string $bytes ): float {
		$unpacked = unpack( $format, $bytes );
		if ( ! is_array( $unpacked ) || ! isset( $unpacked[1] ) || ! is_float( $unpacked[1] ) ) {
			throw new \RuntimeException( 'cbor_unpack_failed' );
		}
		return $unpacked[1];
	}
}
