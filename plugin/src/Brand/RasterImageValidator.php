<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class RasterImageValidator {

	private const JPEG_SOF = array(
		0xC0,
		0xC1,
		0xC2,
		0xC3,
		0xC5,
		0xC6,
		0xC7,
		0xC9,
		0xCA,
		0xCB,
		0xCD,
		0xCE,
		0xCF,
	);

	private readonly PngChunkInspector $png_inspector;

	public function __construct( ?PngChunkInspector $png_inspector = null ) {
		$this->png_inspector = $png_inspector ?? new PngChunkInspector();
	}

	public function validate_png( string $bytes ): void {
		$dims = $this->png_inspector->inspect( $bytes );
		$this->assert_php_image_info( $bytes, IMAGETYPE_PNG, $dims );
		$this->decode_verified_pixels( $bytes, IMAGETYPE_PNG, $dims );
	}

	public function validate_jpeg( string $bytes ): void {
		$total = strlen( $bytes );
		if ( $total < 16 || ! str_starts_with( $bytes, "\xFF\xD8" ) ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG start-of-image marker is invalid.' );
		}
		$dims = $this->walk_jpeg_markers( $bytes, $total );
		$this->assert_php_image_info( $bytes, IMAGETYPE_JPEG, $dims );
		$this->decode_verified_pixels( $bytes, IMAGETYPE_JPEG, $dims );
	}

	/**
	 * @return array{int, int}
	 */
	public static function assert_dimensions( int $width, int $height ): array {
		if ( $width < 1
			|| $height < 1
			|| $width > PackLimits::MAX_IMAGE_AXIS
			|| $height > PackLimits::MAX_IMAGE_AXIS
			|| ( $width * $height ) > PackLimits::MAX_IMAGE_PIXELS ) {
			throw new BrandVerificationException( 'invalid_image', 'Image dimensions exceed protocol bounds.' );
		}
		return array( $width, $height );
	}

	/**
	 * @return array{int, int}
	 */
	private function walk_jpeg_markers( string $bytes, int $total ): array {
		$offset  = 2;
		$dims    = null;
		$has_sos = false;
		$has_eoi = false;
		while ( $offset < $total ) {
			list( $marker, $offset ) = $this->read_jpeg_marker( $bytes, $offset, $total );
			if ( 0xD9 === $marker ) {
				$has_eoi = true;
				break;
			}
			if ( 0x01 === $marker ) {
				continue;
			}
			$seg_len = $this->read_jpeg_segment_length( $bytes, $offset, $total );
			if ( in_array( $marker, self::JPEG_SOF, true ) ) {
				$dims = $this->parse_unique_jpeg_sof( $dims, substr( $bytes, $offset + 2, $seg_len - 2 ) );
			}
			$offset += $seg_len;
			if ( 0xDA === $marker ) {
				$offset  = $this->enter_jpeg_scan( $bytes, $offset, $dims );
				$has_sos = true;
			}
		}
		if ( ! $has_eoi || $offset !== $total || null === $dims || ! $has_sos ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG is truncated, missing frame/scan data, or has trailing bytes.' );
		}
		return $dims;
	}

	/**
	 * @param array{int, int}|null $dims
	 */
	private function enter_jpeg_scan( string $bytes, int $offset, ?array $dims ): int {
		if ( null === $dims ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG start-of-scan appeared before start-of-frame.' );
		}
		return $this->skip_jpeg_entropy( $bytes, $offset, strlen( $bytes ) );
	}

	/**
	 * @param array{int, int}|null $existing
	 * @return array{int, int}
	 */
	private function parse_unique_jpeg_sof( ?array $existing, string $body ): array {
		if ( null !== $existing ) {
			throw new BrandVerificationException( 'invalid_image', 'Duplicate JPEG start-of-frame marker is not allowed.' );
		}
		if ( strlen( $body ) < 6 ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG start-of-frame header is truncated.' );
		}
		$sof        = unpack( 'Cprecision/nheight/nwidth/Ccomponents', substr( $body, 0, 6 ) );
		$components = is_array( $sof ) ? (int) $sof['components'] : 0;
		if ( ! is_array( $sof ) || 0 === (int) $sof['precision'] || 0 === $components || strlen( $body ) !== 6 + ( 3 * $components ) ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG start-of-frame metadata is invalid.' );
		}
		return self::assert_dimensions( (int) $sof['width'], (int) $sof['height'] );
	}

	/**
	 * @return array{int, int}
	 */
	private function read_jpeg_marker( string $bytes, int $offset, int $total ): array {
		if ( 0xFF !== ord( $bytes[ $offset ] ) ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG marker alignment is invalid.' );
		}
		while ( $offset < $total && 0xFF === ord( $bytes[ $offset ] ) ) {
			++$offset;
		}
		if ( $offset >= $total ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG ended unexpectedly in marker prefix.' );
		}
		$marker = ord( $bytes[ $offset ] );
		++$offset;
		if ( 0x00 === $marker || 0xD8 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG contains an invalid, nested, or out-of-scan marker.' );
		}
		return array( $marker, $offset );
	}

	private function read_jpeg_segment_length( string $bytes, int $offset, int $total ): int {
		if ( $offset + 2 > $total ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG segment length is truncated.' );
		}
		$info   = unpack( 'nlen', substr( $bytes, $offset, 2 ) );
		$length = is_array( $info ) ? (int) $info['len'] : 0;
		if ( $length < 2 || $offset + $length > $total ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG segment length is outside file bounds.' );
		}
		return $length;
	}

	private function skip_jpeg_entropy( string $bytes, int $offset, int $total ): int {
		while ( $offset < $total ) {
			$pos = strpos( $bytes, "\xFF", $offset );
			if ( false === $pos || $pos + 1 >= $total ) {
				throw new BrandVerificationException( 'invalid_image', 'JPEG entropy scan has no terminating marker.' );
			}
			list( $next_offset, $done ) = $this->step_jpeg_entropy_marker( $bytes, $pos, $total );
			if ( $done ) {
				return $next_offset;
			}
			$offset = $next_offset;
		}
		throw new BrandVerificationException( 'invalid_image', 'JPEG entropy scan terminated unexpectedly.' );
	}

	/**
	 * @return array{int, bool}
	 */
	private function step_jpeg_entropy_marker( string $bytes, int $pos, int $total ): array {
		if ( 0x00 === ord( $bytes[ $pos + 1 ] ) ) {
			return array( $pos + 2, false );
		}
		$marker_pos = $pos + 1;
		while ( $marker_pos < $total && 0xFF === ord( $bytes[ $marker_pos ] ) ) {
			++$marker_pos;
		}
		if ( $marker_pos >= $total ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG entropy scan ended in marker padding.' );
		}
		$next = ord( $bytes[ $marker_pos ] );
		if ( 0x00 === $next ) {
			throw new BrandVerificationException( 'invalid_image', 'JPEG entropy scan contains invalid multi-byte stuffing.' );
		}
		if ( $next >= 0xD0 && $next <= 0xD7 ) {
			return array( $marker_pos + 1, false );
		}
		return array( $marker_pos - 1, true );
	}

	/**
	 * @param array{int, int} $dims
	 */
	private function assert_php_image_info( string $bytes, int $expected_type, array $dims ): void {
		$info = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $info )
			|| $expected_type !== (int) $info[2]
			|| $dims[0] !== (int) $info[0]
			|| $dims[1] !== (int) $info[1] ) {
			throw new BrandVerificationException( 'invalid_image', 'Image content failed type or dimension cross-check.' );
		}
	}

	/**
	 * @param array{int, int} $dims
	 */
	private function decode_verified_pixels( string $bytes, int $expected_type, array $dims ): void {
		$gd_loader = IMAGETYPE_JPEG === $expected_type ? 'imagecreatefromjpeg' : 'imagecreatefromstring';
		if ( function_exists( $gd_loader ) && function_exists( 'imagesx' ) && function_exists( 'imagesy' ) ) {
			$this->decode_with_gd( $bytes, $expected_type, $dims );
			return;
		}
		if ( class_exists( '\Imagick' ) ) {
			$this->decode_with_imagick( $bytes, $expected_type, $dims );
			return;
		}
		throw new BrandVerificationException( 'decoder_unavailable', 'Raster image decoding requires the GD or Imagick extension.' );
	}

	/**
	 * @param array{int, int} $dims
	 */
	private function decode_with_gd( string $bytes, int $expected_type, array $dims ): void {
		$warned = false;
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
			static function () use ( &$warned ): bool {
				$warned = true;
				return true;
			}
		);
		try {
			$image = IMAGETYPE_JPEG === $expected_type
				? $this->decode_jpeg_with_gd( $bytes )
				: imagecreatefromstring( $bytes );
		} finally {
			restore_error_handler();
		}
		if ( $warned || false === $image ) {
			throw new BrandVerificationException( 'invalid_image', 'Raster image pixel stream could not be decoded.' );
		}
		$this->assert_gd_dimensions( $image, $dims );
	}

	private function decode_jpeg_with_gd( string $bytes ): \GdImage|false {
		$temp = StagingWriter::run_quiet( static fn (): string|false => tempnam( sys_get_temp_dir(), 'hypertyr-jpg-' ) );
		if ( false === $temp || '' === $temp ) {
			throw new BrandVerificationException( 'decoder_unavailable', 'Could not create temporary file for strict JPEG verification.' );
		}
		try {
			$chmod   = StagingWriter::run_quiet( static fn (): bool => ! is_link( $temp ) && chmod( $temp, 0600 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			$written = $chmod ? StagingWriter::run_quiet( static fn (): int|false => file_put_contents( $temp, $bytes, LOCK_EX ) ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( ! $chmod || strlen( $bytes ) !== $written ) {
				throw new BrandVerificationException( 'decoder_unavailable', 'Could not write temporary file for strict JPEG verification.' );
			}
			return $this->read_strict_jpeg( $temp );
		} finally {
			StagingWriter::run_quiet( static fn (): bool => unlink( $temp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	// GD may return pixels for a truncated scan. Treat decoder warnings as failures.
	private function read_strict_jpeg( string $path ): \GdImage|false {
		$setting  = 'gd.jpeg_ignore_warning';
		$previous = function_exists( 'ini_get' ) ? ini_get( $setting ) : false;
		if ( '0' === $previous || '' === $previous ) {
			return imagecreatefromjpeg( $path );
		}
		if ( false === $previous || ! function_exists( 'ini_set' ) || false === ini_set( $setting, '0' ) ) { // phpcs:ignore WordPress.PHP.IniSet.Risky
			throw new BrandVerificationException( 'decoder_unavailable', 'Strict JPEG decoding is unavailable.' );
		}
		try {
			return imagecreatefromjpeg( $path );
		} finally {
			if ( false === ini_set( $setting, $previous ) ) { // phpcs:ignore WordPress.PHP.IniSet.Risky
				throw new BrandVerificationException( 'decoder_unavailable', 'Could not restore the JPEG decoder setting.' );
			}
		}
	}

	/**
	 * @param array{int, int} $dims
	 */
	private function assert_gd_dimensions( \GdImage $image, array $dims ): void {
		$width  = imagesx( $image );
		$height = imagesy( $image );
		unset( $image );
		if ( $dims[0] !== $width || $dims[1] !== $height ) {
			throw new BrandVerificationException( 'invalid_image', 'Decoded raster dimensions do not match header dimensions.' );
		}
	}

	/**
	 * @param array{int, int} $dims
	 */
	private function decode_with_imagick( string $bytes, int $expected_type, array $dims ): void {
		$expected_format = IMAGETYPE_PNG === $expected_type ? 'PNG' : 'JPEG';
		$imagick         = new \Imagick();
		try {
			$imagick->readImageBlob( $bytes );
			$frames = $imagick->getNumberImages();
			$format = strtoupper( (string) $imagick->getImageFormat() );
			$width  = (int) $imagick->getImageWidth();
			$height = (int) $imagick->getImageHeight();
		} catch ( \Throwable ) {
			throw new BrandVerificationException( 'invalid_image', 'Raster image pixel stream could not be decoded.' );
		} finally {
			$imagick->clear();
		}
		if ( 1 !== $frames || $expected_format !== $format || $dims[0] !== $width || $dims[1] !== $height ) {
			throw new BrandVerificationException( 'invalid_image', 'Decoded raster image is animated, mismatched, or malformed.' );
		}
	}
}
