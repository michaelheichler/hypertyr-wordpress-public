<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Support\LocalFiles;

final class ImageIo {

	public const MAX_PIXELS = 50_000_000;

	/**
	 * @return array{0: int, 1: int, 2: string}
	 */
	public function dimensions( string $path ): array {
		$info = wp_getimagesize( $path );
		if ( ! $info ) {
			throw new LabelError( 'unreadable', esc_html__( 'WordPress cannot read this image.', 'hypertyr' ) );
		}
		$width  = (int) $info[0];
		$height = (int) $info[1];
		$mime   = (string) $info['mime'];
		if ( $width * $height > self::MAX_PIXELS ) {
			throw new LabelError( 'too_large', esc_html__( 'This image has more than 50 megapixels, so only a scaled-down version can get a Label.', 'hypertyr' ) );
		}
		if ( 'image/jpeg' === $mime && function_exists( 'exif_read_data' ) ) {
			$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $exif ) && in_array( (int) ( $exif['Orientation'] ?? 1 ), array( 5, 6, 7, 8 ), true ) ) {
				return array( $height, $width, $mime );
			}
		}
		return array( $width, $height, $mime );
	}

	public function readable( string $path ): bool {
		return is_readable( $path );
	}

	/**
	 * @return array<int|string, mixed>
	 */
	public function json( string $path ): array {
		$data = $this->readable( $path ) ? json_decode( (string) LocalFiles::read( $path ), true ) : null;
		return is_array( $data ) ? $data : array();
	}

	public function canvas( string $path ): Canvas {
		$mime = $this->dimensions( $path )[2];
		if ( ! self::imagick_available() ) {
			return new GdCanvas( $path, $mime );
		}
		try {
			return new ImagickCanvas( $path );
		} catch ( LabelError ) {
			return new GdCanvas( $path, $mime );
		}
	}

	public static function imagick_available(): bool {
		return extension_loaded( 'imagick' ) && class_exists( \Imagick::class ) && (bool) apply_filters( 'hypertyr_use_imagick', true );
	}
}
