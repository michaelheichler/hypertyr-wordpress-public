<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Brand\UserLabelFiles;

final class RasterArtwork {

	public const HEIGHTS = array( 48, 96, 192, 384 );
	// Because a raster drawn at 1.5 times the burned height keeps its edges sharp.
	private const SHARPNESS = 1.5;
	// Because GD alpha 127 is clear, a column under 64 shows more pill than photo.
	private const VISIBLE_ALPHA = 64;

	/**
	 * @var array<string, array{0: int, 1: int, 2: int}|null>
	 */
	private array $columns    = array();
	private ?bool $multi_size = null;
	private readonly ?RenderArtwork $render;

	public function __construct(
		private readonly string $raster_dir,
		private readonly ImageIo $io,
		?RenderArtwork $render = null
	) {
		$this->render = $render ?? ( function_exists( 'get_current_blog_id' ) ? new RenderArtwork() : null );
	}

	public function path( string $slug, float $height ): string {
		if ( $this->render?->requires_download( $slug ) ) {
			$asset = $this->render->asset( "labels/raster/{$slug}@192.png" );
			return '' === $asset->path ? $asset->bytes : $asset->path;
		}
		$selected = 192;
		if ( $this->multi_size() ) {
			foreach ( self::HEIGHTS as $candidate ) {
				$selected = $candidate;
				if ( $candidate >= $height * self::SHARPNESS ) {
					break;
				}
			}
		}
		return $this->verified_path( $slug, $selected );
	}

	private function verified_path( string $slug, int $height ): string {
		// The ZIP uses directory-safe filenames. The inventory keeps the original asset IDs.
		$separator = UserLabelFiles::packaged() ? '-h' : '@';
		$path      = "{$this->raster_dir}/{$slug}{$separator}{$height}.png";
		PrivateArtwork::verify( $path, $slug, $height );
		return $path;
	}

	private function multi_size(): bool {
		if ( UserLabelFiles::packaged() ) {
			return true;
		}
		if ( null === $this->multi_size ) {
			$files            = glob( $this->raster_dir . DIRECTORY_SEPARATOR . '*.png' );
			$this->multi_size = is_array( $files ) && (bool) preg_grep( '/@(48|96|384)\.png$/', $files );
		}
		return $this->multi_size;
	}

	public function require_slug( string $slug ): void {
		if ( $this->render?->requires_download( $slug ) || ! $this->multi_size() ) {
			$this->path( $slug, 1 );
			return;
		}
		foreach ( self::HEIGHTS as $height ) {
			$this->verified_path( $slug, $height );
		}
	}

	public function qr_cells(): QrCell {
		$bytes    = $this->render?->requires_download( 'qr-cell.json' )
			? $this->render->asset( 'labels/qr-cell.json' )->bytes
			: PrivateArtwork::verify( dirname( $this->raster_dir ) . '/qr-cell.json', 'qr-cell.json', '' );
		$geometry = json_decode( $bytes, true );
		if ( ! is_array( $geometry ) ) {
			throw RenderArtwork::missing();
		}
		return new QrCell( $geometry );
	}

	public function aspect( string $slug, float $height = 1.0 ): float {
		[ $width, $tall ] = $this->io->dimensions( $this->path( $slug, $height ) );
		return $width / max( 1, $tall );
	}

	// Because the artwork bleed is clear, the visible pill starts inside the box.
	public function visible( string $path, Rect $box ): Rect {
		$columns = $this->visible_columns( $path );
		if ( null === $columns ) {
			return $box;
		}
		[ $first, $end, $width ] = $columns;
		$scale                   = $box->width / $width;
		$left                    = $box->x + (int) round( $first * $scale );
		$right                   = $box->x + (int) round( $end * $scale );
		return new Rect( $left, $box->y, $right - $left, $box->height, $box->pill );
	}

	/**
	 * @return array{0: int, 1: int, 2: int}|null
	 */
	private function visible_columns( string $path ): ?array {
		if ( array_key_exists( $path, $this->columns ) ) {
			return $this->columns[ $path ];
		}
		$raster = function_exists( 'imagecreatefrompng' ) && $this->io->readable( $path ) ? @ImageIo::read_png( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $raster ) {
			$this->columns[ $path ] = null;
			return null;
		}
		$middle                 = intdiv( imagesy( $raster ), 2 );
		$shown                  = array_values( array_filter( range( 0, imagesx( $raster ) - 1 ), static fn ( int $x ): bool => ( ( imagecolorat( $raster, $x, $middle ) >> 24 ) & 0x7F ) < self::VISIBLE_ALPHA ) );
		$this->columns[ $path ] = array() === $shown ? null : array( $shown[0], end( $shown ) + 1, imagesx( $raster ) );
		return $this->columns[ $path ];
	}
}
