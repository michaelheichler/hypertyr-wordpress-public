<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class ImagickCanvas implements Canvas {

	private \Imagick $image;

	public function __construct( string $path ) {
		try {
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_MEMORY, 256 * MB_IN_BYTES );
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_MAP, 512 * MB_IN_BYTES );
			\Imagick::setResourceLimit( \Imagick::RESOURCETYPE_AREA, ImageIo::MAX_PIXELS );
		} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Ignore failures because strict ImageMagick policies block limit changes.
		}
		try {
			$this->image = new \Imagick( $path );
			$this->image->autoOrient();
		} catch ( \ImagickException ) {
			throw new LabelError( 'unsupported_format', esc_html__( 'Labels support JPEG, PNG and WebP images.', 'hypertyr' ) );
		}
		// Because a one-channel JPEG would burn the Signal Green as black.
		if ( \Imagick::COLORSPACE_GRAY === $this->image->getImageColorspace() ) {
			$this->image->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
			$this->image->setImageType( \Imagick::IMGTYPE_TRUECOLOR );
		}
	}

	public function luminance( Rect $region ): float {
		$sample = $this->image->getImageRegion( $region->width, $region->height, $region->x, $region->y );
		$sample->transformImageColorspace( \Imagick::COLORSPACE_SRGB );
		$sample->resizeImage( 8, 8, \Imagick::FILTER_BOX, 1 );
		$total = 0.0;
		foreach ( $sample->getPixelIterator() as $row ) {
			if ( ! is_iterable( $row ) ) {
				continue;
			}
			foreach ( $row as $pixel ) {
				if ( ! $pixel instanceof \ImagickPixel ) {
					continue;
				}
				$rgb    = $pixel->getColor();
				$total += Luminance::of_channels( $rgb['r'], $rgb['g'], $rgb['b'] );
			}
		}
		return $total / 64;
	}

	public function overlay( string $png, Rect $region, int $opacity ): void {
		$label = self::scaled( $png, $region );
		if ( $opacity < 100 ) {
			$label->evaluateImage( \Imagick::EVALUATE_MULTIPLY, $opacity / 100, \Imagick::CHANNEL_ALPHA );
		}
		$this->image->compositeImage( $label, \Imagick::COMPOSITE_OVER, $region->x, $region->y );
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
		$flat   = new \Imagick();
		$flat->newImage( $bounds->width, $bounds->height, new \ImagickPixel( 'transparent' ), 'png' );
		foreach ( $layers as [ $png, $region ] ) {
			$flat->compositeImage( self::scaled( $png, $region ), \Imagick::COMPOSITE_OVER, $region->x - $bounds->x, $region->y - $bounds->y );
		}
		$flat->evaluateImage( \Imagick::EVALUATE_MULTIPLY, $opacity / 100, \Imagick::CHANNEL_ALPHA );
		$this->image->compositeImage( $flat, \Imagick::COMPOSITE_OVER, $bounds->x, $bounds->y );
	}

	private static function scaled( string $png, Rect $region ): \Imagick {
		$label = new \Imagick();
		if ( ImageIo::is_png_blob( $png ) ) {
			$label->readImageBlob( $png );
		} else {
			$label->readImage( $png );
		}
		$label->resizeImage( $region->width, $region->height, \Imagick::FILTER_LANCZOS, 1 );
		return $label;
	}

	/**
	 * @param list<Rect> $rects
	 */
	public function fill( array $rects, int $rgb ): void {
		$draw = new \ImagickDraw();
		$draw->setFillColor( new \ImagickPixel( sprintf( '#%06X', $rgb ) ) );
		foreach ( $rects as $rect ) {
			$draw->rectangle( $rect->x, $rect->y, $rect->x + $rect->width - 1, $rect->y + $rect->height - 1 );
		}
		$this->image->drawImage( $draw );
	}

	public function rounded_rect( Rect $rect, float $radius, string $hex, ?string $ring_hex ): void {
		$draw = new \ImagickDraw();
		$r    = min( $radius, $rect->width / 2, $rect->height / 2 );
		if ( null !== $ring_hex ) {
			$ring = max( 1, (int) round( $rect->height * 0.06 ) );
			$draw->setFillColor( new \ImagickPixel( $ring_hex ) );
			$draw->roundRectangle( $rect->x - $ring, $rect->y - $ring, $rect->x + $rect->width - 1 + $ring, $rect->y + $rect->height - 1 + $ring, $r + $ring, $r + $ring );
		}
		$draw->setFillColor( new \ImagickPixel( $hex ) );
		$draw->roundRectangle( $rect->x, $rect->y, $rect->x + $rect->width - 1, $rect->y + $rect->height - 1, $r, $r );
		$this->image->drawImage( $draw );
	}

	public function text( string $text, int $x, int $baseline, int $px, string $font_path, string $hex ): void {
		$draw = new \ImagickDraw();
		$draw->setFont( $font_path );
		$draw->setFontSize( $px );
		$draw->setFillColor( new \ImagickPixel( $hex ) );
		$draw->setTextAntialias( true );
		$this->image->annotateImage( $draw, $x, $baseline, 0, $text );
	}

	public function save( string $target ): void {
		if ( 'JPEG' === $this->image->getImageFormat() ) {
			$this->image->setImageCompressionQuality( max( 90, $this->image->getImageCompressionQuality() ) );
		}
		if ( ! $this->image->writeImage( $target ) ) {
			throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
		}
	}
}
