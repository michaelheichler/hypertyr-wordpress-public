<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupFrame {

	private function __construct(
		public readonly string $frame_bytes,
		public readonly string $json_bytes,
		public readonly string $signature
	) {}

	public static function from_bytes( string $frame_bytes ): self {
		$length = strlen( $frame_bytes );
		if ( $length < ProductLockupLimits::MIN_FRAME_BYTES || $length > ProductLockupLimits::MAX_FRAME_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Product lockup companion frame length is outside allowed bounds.' );
		}
		$json_length     = self::read_json_length( substr( $frame_bytes, 0, PackLimits::HEADER_LENGTH_BYTES ) );
		$expected_length = PackLimits::HEADER_LENGTH_BYTES + $json_length + PackLimits::SIGNATURE_BYTES;
		if ( $length !== $expected_length ) {
			throw new BrandVerificationException( 'invalid_header', 'Product lockup companion frame length does not match declared JSON byte count.' );
		}
		$json_bytes = substr( $frame_bytes, PackLimits::HEADER_LENGTH_BYTES, $json_length );
		$signature  = substr( $frame_bytes, PackLimits::HEADER_LENGTH_BYTES + $json_length, PackLimits::SIGNATURE_BYTES );
		return new self( $frame_bytes, $json_bytes, $signature );
	}

	public static function read_json_length( string $prefix ): int {
		if ( PackLimits::HEADER_LENGTH_BYTES !== strlen( $prefix ) ) {
			throw new BrandVerificationException( 'invalid_header', 'Product lockup companion length prefix is truncated.' );
		}
		$unpacked = unpack( 'Nlength', $prefix );
		$length   = is_array( $unpacked ) ? (int) $unpacked['length'] : 0;
		if ( $length < ProductLockupLimits::MIN_JSON_BYTES || $length > ProductLockupLimits::MAX_JSON_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Declared product lockup companion JSON length is outside allowed bounds.' );
		}
		return $length;
	}

	/**
	 * @param resource $stream
	 */
	public static function read_from_stream( $stream ): self {
		if ( ! is_resource( $stream ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Product lockup companion stream is not a readable resource.' );
		}
		$prefix      = self::read_exact_frame_bytes( $stream, PackLimits::HEADER_LENGTH_BYTES );
		$json_length = self::read_json_length( $prefix );
		$json_bytes  = self::read_exact_frame_bytes( $stream, $json_length );
		$signature   = self::read_exact_frame_bytes( $stream, PackLimits::SIGNATURE_BYTES );
		return new self( $prefix . $json_bytes . $signature, $json_bytes, $signature );
	}

	/**
	 * @param resource $stream
	 */
	private static function read_exact_frame_bytes( $stream, int $expected_length ): string {
		try {
			return PackVerifier::read_exact_bytes( $stream, $expected_length );
		} catch ( BrandVerificationException ) {
			throw new BrandVerificationException( 'invalid_header', 'Unexpected end of stream while reading product lockup companion frame.' );
		}
	}
}
