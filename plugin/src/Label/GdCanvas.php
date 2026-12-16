<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class GdCanvas implements Canvas {

	private \GdImage $image;

	public function __construct( string $path, private readonly string $mime ) {
		$image = match ( $mime ) {
			'image/jpeg' => @imagecreatefromjpeg( $path ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'image/png' => @imagecreatefrompng( $path ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'image/webp' => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $path ) : false, // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			default => false,
		};
		if ( ! $image instanceof \GdImage ) {
			throw new LabelError( 'unsupported_format', esc_html__( 'Labels support JPEG, PNG and WebP images.', 'hypertyr' ) );
		}
		if ( 'image/jpeg' === $mime ) {
			$image = self::auto_orient( $image, $path );
		}
		if ( ! imageistruecolor( $image ) ) {
			imagepalettetotruecolor( $image );
		}
		imagealphablending( $image, true );
		imagesavealpha( $image, true );
		$this->image = $image;
	}

	private static function auto_orient( \GdImage $image, string $path ): \GdImage {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $image;
		}
		$exif        = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$orientation = is_array( $exif ) ? (int) ( $exif['Orientation'] ?? 1 ) : 1;
		switch ( $orientation ) {
			case 2:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				return $image;
			case 3:
				$rotated = imagerotate( $image, 180, 0 );
				return $rotated instanceof \GdImage ? $rotated : $image;
			case 4:
				imageflip( $image, IMG_FLIP_VERTICAL );
				return $image;
			case 5:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				$rotated = imagerotate( $image, 90, 0 );
				return $rotated instanceof \GdImage ? $rotated : $image;
			case 6:
				$rotated = imagerotate( $image, -90, 0 );
				return $rotated instanceof \GdImage ? $rotated : $image;
			case 7:
				imageflip( $image, IMG_FLIP_HORIZONTAL );
				$rotated = imagerotate( $image, -90, 0 );
				return $rotated instanceof \GdImage ? $rotated : $image;
			case 8:
				$rotated = imagerotate( $image, 90, 0 );
				return $rotated instanceof \GdImage ? $rotated : $image;
			default:
				return $image;
		}
	}

	public function luminance( Rect $region ): float {
		$sample = imagecreatetruecolor( 8, 8 );
		imagecopyresampled( $sample, $this->image, 0, 0, $region->x, $region->y, 8, 8, $region->width, $region->height );
		$total = 0.0;
		for ( $x = 0; $x < 8; $x++ ) {
			for ( $y = 0; $y < 8; $y++ ) {
				$rgb = imagecolorat( $sample, $x, $y );
				if ( false !== $rgb ) {
					$total += Luminance::of_rgb( $rgb );
				}
			}
		}
		return $total / 64;
	}

	public function overlay( string $png, Rect $region, int $opacity ): void {
		$scaled = self::scaled( $png, $region );
		if ( $opacity < 100 ) {
			self::fade( $scaled, $opacity );
		}
		imagecopy( $this->image, $scaled, $region->x, $region->y, 0, 0, $region->width, $region->height );
	}

	/**
	 * @param list<array{0: string, 1: Rect}> $layers
	 */
	public function overlay_stack( array $layers, int $opacity ): void {
		if ( $opacity >= 100 ) {
			foreach ( $layers as [ $png, $region ] ) {
				$this->overlay( $png, $region, 100 );
			}
			return;
		}
		$bounds = Rect::union( ...array_column( $layers, 1 ) );
		$flat   = self::transparent( $bounds->width, $bounds->height );
		imagealphablending( $flat, true );
		foreach ( $layers as [ $png, $region ] ) {
			imagecopy( $flat, self::scaled( $png, $region ), $region->x - $bounds->x, $region->y - $bounds->y, 0, 0, $region->width, $region->height );
		}
		imagealphablending( $flat, false );
		self::fade( $flat, $opacity );
		imagecopy( $this->image, $flat, $bounds->x, $bounds->y, 0, 0, $bounds->width, $bounds->height );
	}

	private static function scaled( string $png, Rect $region ): \GdImage {
		$label = imagecreatefrompng( $png );
		if ( false === $label ) {
			throw new LabelError( 'missing_artwork', esc_html__( 'The Label artwork is missing from the plugin, and a new installation of the plugin restores it.', 'hypertyr' ) );
		}
		$scaled = self::transparent( $region->width, $region->height );
		imagecopyresampled( $scaled, $label, 0, 0, 0, 0, $region->width, $region->height, imagesx( $label ), imagesy( $label ) );
		return $scaled;
	}

	private static function transparent( int $width, int $height ): \GdImage {
		$image = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );
		imagealphablending( $image, false );
		imagesavealpha( $image, true );
		$clear = imagecolorallocatealpha( $image, 0, 0, 0, 127 );
		if ( false !== $clear ) {
			imagefill( $image, 0, 0, $clear );
		}
		return $image;
	}

	/**
	 * @param list<Rect> $rects
	 */
	public function fill( array $rects, int $rgb ): void {
		$colour = $this->allocate_rgb( $rgb );
		foreach ( $rects as $rect ) {
			imagefilledrectangle( $this->image, $rect->x, $rect->y, $rect->x + $rect->width - 1, $rect->y + $rect->height - 1, $colour );
		}
	}

	public function rounded_rect( Rect $rect, float $radius, string $hex, ?string $ring_hex ): void {
		if ( null !== $ring_hex ) {
			$ring = max( 1, (int) round( $rect->height * 0.06 ) );
			$this->rounded( new Rect( $rect->x - $ring, $rect->y - $ring, $rect->width + 2 * $ring, $rect->height + 2 * $ring ), $radius + $ring, $ring_hex );
		}
		$this->rounded( $rect, $radius, $hex );
	}

	public function text( string $text, int $x, int $baseline, int $px, string $font_path, string $hex ): void {
		imagealphablending( $this->image, true );
		imagettftext( $this->image, $px * 0.75, 0, $x, $baseline, $this->colour( $hex ), $font_path, $text );
	}

	private function rounded( Rect $rect, float $radius, string $hex ): void {
		$colour = $this->colour( $hex );
		$r      = (int) min( round( $radius ), intdiv( $rect->width, 2 ), intdiv( $rect->height, 2 ) );
		$right  = $rect->x + $rect->width - 1;
		$bottom = $rect->y + $rect->height - 1;
		imagefilledrectangle( $this->image, $rect->x + $r, $rect->y, $right - $r, $bottom, $colour );
		imagefilledrectangle( $this->image, $rect->x, $rect->y + $r, $right, $bottom - $r, $colour );
		if ( $r > 0 ) {
			foreach ( array( array( $rect->x + $r, $rect->y + $r ), array( $right - $r, $rect->y + $r ), array( $rect->x + $r, $bottom - $r ), array( $right - $r, $bottom - $r ) ) as [ $cx, $cy ] ) {
				imagefilledellipse( $this->image, $cx, $cy, 2 * $r + 1, 2 * $r + 1, $colour );
			}
		}
	}

	private function colour( string $hex ): int {
		return $this->allocate_rgb( (int) hexdec( ltrim( $hex, '#' ) ) );
	}

	private function allocate_rgb( int $rgb ): int {
		$colour = imagecolorallocate( $this->image, ( $rgb >> 16 ) & 0xFF, ( $rgb >> 8 ) & 0xFF, $rgb & 0xFF );
		if ( false === $colour ) {
			throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
		}
		return $colour;
	}

	public function save( string $target ): void {
		$saved = match ( $this->mime ) {
			'image/jpeg' => imagejpeg( $this->image, $target, 92 ),
			'image/png' => imagepng( $this->image, $target, 6 ),
			'image/webp' => imagewebp( $this->image, $target, 90 ),
			default => false,
		};
		if ( ! $saved ) {
			throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
		}
	}

	private static function fade( \GdImage $image, int $opacity ): void {
		$width  = imagesx( $image );
		$height = imagesy( $image );
		for ( $x = 0; $x < $width; $x++ ) {
			for ( $y = 0; $y < $height; $y++ ) {
				$rgba  = imagecolorat( $image, $x, $y );
				$alpha = 127 - (int) round( ( 127 - ( ( $rgba >> 24 ) & 0x7F ) ) * $opacity / 100 );
				imagesetpixel( $image, $x, $y, ( $alpha << 24 ) | ( $rgba & 0xFFFFFF ) );
			}
		}
	}
}
