<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class OfflineLockupBundleFrame {

	private function __construct(
		public readonly ProductLockupFrame $companion_frame,
		public readonly string $pack_bytes
	) {}

	public static function from_bytes( string $bundle_bytes ): self {
		$total = strlen( $bundle_bytes );
		if ( $total < ProductLockupLimits::MIN_BUNDLE_BYTES || $total > ProductLockupLimits::MAX_BUNDLE_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Offline lockup bundle byte length is outside allowed bounds.' );
		}
		$json_length  = ProductLockupFrame::read_json_length( substr( $bundle_bytes, 0, PackLimits::HEADER_LENGTH_BYTES ) );
		$frame_length = PackLimits::HEADER_LENGTH_BYTES + $json_length + PackLimits::SIGNATURE_BYTES;
		$pack_length  = $total - $frame_length;
		self::assert_pack_bounds( $pack_length );
		$companion_frame = ProductLockupFrame::from_bytes( substr( $bundle_bytes, 0, $frame_length ) );
		$pack_bytes      = substr( $bundle_bytes, $frame_length );
		return new self( $companion_frame, $pack_bytes );
	}

	/**
	 * @param resource $stream
	 */
	public static function read_companion_from_bundle_stream( $stream, int $bundle_size ): ProductLockupFrame {
		if ( $bundle_size < ProductLockupLimits::MIN_BUNDLE_BYTES || $bundle_size > ProductLockupLimits::MAX_BUNDLE_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Offline lockup bundle size is outside allowed bounds.' );
		}
		$companion_frame = ProductLockupFrame::read_from_stream( $stream );
		$pack_length     = $bundle_size - strlen( $companion_frame->frame_bytes );
		self::assert_pack_bounds( $pack_length );
		return $companion_frame;
	}

	public function companion_frame_bytes(): string {
		return $this->companion_frame->frame_bytes;
	}

	public function pack_length(): int {
		return strlen( $this->pack_bytes );
	}

	private static function assert_pack_bounds( int $pack_length ): void {
		if ( $pack_length < PackLimits::MIN_HEADER_BYTES || $pack_length > PackLimits::MAX_FILE_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Offline lockup bundle primary pack slice is outside allowed bounds.' );
		}
	}
}
