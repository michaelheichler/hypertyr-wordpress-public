<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Credit;
use Hypertyr\Support\PluginInfo;

final class Compositor {

	public const RASTER_HEIGHTS = RasterArtwork::HEIGHTS;

	public const MIN_HEIGHT    = 22;
	public const ARTWORK_BLEED = 1.04;
	public const MARGIN_SHARE  = 0.4;
	public const MAX_BOX_SHARE = 0.9;

	private const QR_MODULE_PIXELS           = 3;
	private const WCAG_BLACK_WHITE_CROSSOVER = 0.179;
	// Because panoramas are short, a width-based pill would cover a third of one.
	public const MAX_HEIGHT_SHARE = 0.2;

	private readonly RasterArtwork $artwork;
	private readonly BadgePainter $badge_painter;

	public function __construct(
		string $raster_dir,
		private readonly string $locale,
		private readonly ImageIo $io = new ImageIo(),
		private readonly CreditPainter $painter = new CreditPainter(),
		private readonly BadgeChooser $chooser = new BadgeChooser(),
		?RenderArtwork $render = null
	) {
		$this->artwork       = new RasterArtwork( $raster_dir, $io, $render );
		$this->badge_painter = new BadgePainter( $this->artwork );
	}

	public static function create( ?RenderArtwork $artwork = null, ?string $locale = null ): self {
		return new self( dirname( PluginInfo::file() ) . '/assets/labels/raster', $locale ?? get_locale(), render: $artwork );
	}

	public function burn( string $source, string $target, Placement $placement, ?Credit $credit = null ): Burned {
		[ $canvas, $rect, $placement ] = $this->prepare( $source, $placement );
		$half_alpha                    = str_ends_with( $placement->variant, '-50' );
		$base                          = $half_alpha ? $placement->with_variant( substr( $placement->variant, 0, -3 ) ) : $placement;
		$opacity                       = null === $placement->verified_pill
			? ( $half_alpha ? (int) round( $placement->opacity * 0.5 ) : $placement->opacity )
			: 100;
		$raster                        = $this->raster( $base, $rect->pill );
		$canvas->overlay( $raster, $rect, $opacity );
		[ $width, $height ] = $this->io->dimensions( $source );
		$burned             = new Burned( $placement, $rect, new Rect( 0, 0, $width, $height ) );
		$burned             = $burned->with_credit( $this->painter->place( $canvas, $burned, $credit, $this->artwork->visible( $raster, $rect ) ) );
		$canvas->save( $target );
		return $burned;
	}

	/**
	 * @param array<string, bool> $badge_layers
	 */
	public function burn_rendition( string $source, string $target, Placement $placement, ?Credit $credit, Rect $original, float $scale, array $badge_layers ): Burned {
		$choice = $this->choose_rendition( $source, $placement, $original, $scale );
		if ( Burned::PILL === $choice['form'] ) {
			return $this->burn( $source, $target, $placement, $credit );
		}
		return $this->burn_badge( $source, $target, $placement, $choice['form'], $choice['diameter'], $badge_layers );
	}

	/**
	 * @param array{form: string, diameter: float} $step
	 * @param array<string, bool>                  $badge_layers
	 */
	public function burn_badge_step( string $source, string $target, Placement $placement, array $step, array $badge_layers ): Burned {
		return $this->burn_badge( $source, $target, $placement, $step['form'], $step['diameter'], $badge_layers );
	}

	/**
	 * @param array{form: string, diameter: float} $step
	 */
	public function measure_badge_step( string $source, Placement $placement, array $step ): Burned {
		[ $width, $height ] = $this->io->dimensions( $source );
		return $this->badge_painter->measure( new Rect( 0, 0, $width, $height ), $placement, $step['form'], $step['diameter'] );
	}

	/**
	 * @return array{form: string, diameter: float}
	 */
	private function choose_rendition( string $source, Placement $placement, Rect $original, float $scale ): array {
		[ $width, $height ] = $this->io->dimensions( $source );
		return $this->chooser->choose(
			array(
				'imageWidth'   => $original->width,
				'imageHeight'  => $original->height,
				'size'         => $placement->size,
				'aspect'       => $this->aspect( $placement ),
				'scale'        => $scale,
				'windowWidth'  => $width,
				'windowHeight' => $height,
				'target'       => 'rendition',
			)
		);
	}

	/**
	 * @param array<string, bool> $badge_layers
	 */
	private function burn_badge( string $source, string $target, Placement $placement, string $form, float $diameter, array $badge_layers ): Burned {
		[ $width, $height ] = $this->io->dimensions( $source );
		$canvas             = $this->io->canvas( $source );
		$burned             = $this->badge_painter->burn( $canvas, new Rect( 0, 0, $width, $height ), $placement, $form, $diameter, $this->variant_for( ... ), $badge_layers );
		$canvas->save( $target );
		return $burned;
	}

	public function burn_with_qr( string $source, string $target, QrPill $pill, ?Credit $credit = null ): Rect {
		[ $canvas, , $placement ] = $this->prepare( $source, $pill->placement );
		$qr                       = $pill->qr;
		$slug                     = $placement->qr_slug( $this->locale );
		if ( null === $slug ) {
			throw new LabelError( 'no_qr', esc_html__( 'Only a checked Label carries a QR code.', 'hypertyr' ) );
		}
		[ $width, $height ] = $this->io->dimensions( $source );
		$cells              = $this->qr_cells();
		$scannable          = $this->scannable_pill_height( $cells, $slug, $qr );
		// Because the size setting rules every badge, a QR pill never grows to scan.
		$rect = $this->geometry( new Rect( 0, 0, $width, $height ), $placement, $this->artwork->aspect( $slug ) );
		if ( $rect->pill < $scannable ) {
			throw new LabelError( 'no_qr', esc_html__( 'The image is too narrow for a QR code that scans.', 'hypertyr' ) );
		}
		$raster = $this->artwork->path( $slug, $rect->pill );
		$canvas->overlay( $raster, $rect, 100 );
		$cell = $cells->in( $slug, $rect );
		$canvas->fill( $qr->modules_in( $cell, $cells->padding( $slug ) ), 0x000000 );
		$this->painter->place( $canvas, new Burned( $placement, $rect, new Rect( 0, 0, $width, $height ) ), $credit, $this->artwork->visible( $raster, $rect ) );
		$canvas->save( $target );
		return $cell;
	}

	// Because Small keeps the credit Big carries, a credit can lift the floor.
	public function qr_floor_scale( int $width, int $height, QrPill $pill, ?Credit $credit = null ): float {
		$placement = 'auto' === $pill->placement->variant ? $pill->placement->with_variant( 'black' ) : $pill->placement;
		$slug      = $placement->qr_slug( $this->locale );
		if ( null === $slug ) {
			return INF;
		}
		$scannable         = $this->scannable_pill_height( $this->qr_cells(), $slug, $pill->qr );
		$aspect            = $this->artwork->aspect( $slug );
		[ $side, $pixels ] = $this->first_qr_step( new Rect( 0, 0, $width, $height ), $scannable, $aspect, $placement->size );
		$scans             = fn ( Rect $image ): bool => $this->geometry( $image, $placement, $aspect )->pill >= $scannable;
		$floor             = $this->smallest_scale( $width, $height, $side, $pixels, $scans );
		if ( null === $credit || ! is_finite( $floor ) ) {
			return $floor;
		}
		$credited = fn ( Rect $image ): bool => $scans( $image ) && $this->credit_places( $image, $placement, $slug, $aspect, $credit );
		if ( ! $credited( new Rect( 0, 0, $width, $height ) ) ) {
			return $floor;
		}
		return $this->smallest_scale( $width, $height, $side, max( (int) round( $floor * $side ), intdiv( $side, 2 ) ), $credited );
	}

	/**
	 * @return array{0: int, 1: int}
	 */
	// Because geometry rounds the pill, a pill half a pixel short still scans.
	private function first_qr_step( Rect $image, int $scannable, float $aspect, int $size ): array {
		$need      = $scannable - 0.5;
		$by_size   = $need * 100 / max( 1, $size );
		$by_box    = $need * self::ARTWORK_BLEED * $aspect / self::MAX_BOX_SHARE;
		$by_width  = max( $by_size, $by_box ) / max( 1, $image->width );
		$by_height = $need / self::MAX_HEIGHT_SHARE / max( 1, $image->height );
		$side      = max( 1, $by_width >= $by_height ? $image->width : $image->height );
		return array( $side, max( 1, (int) ceil( max( $by_width, $by_height ) * $side ) - 2 ) );
	}

	// Because copies round to whole pixels, binary search finds the smallest fitting pixel in O(log N).
	private function smallest_scale( int $width, int $height, int $side, int $pixels, callable $fits ): float {
		$lo = max( 1, $pixels );
		$hi = $side;
		if ( $lo > $hi ) {
			return INF;
		}
		$check = static fn ( int $px ): bool => (bool) $fits(
			new Rect( 0, 0, (int) round( $width * ( $px / $side ) ), (int) round( $height * ( $px / $side ) ) )
		);
		if ( $check( $lo ) ) {
			return $lo / $side;
		}
		if ( ! $check( $hi ) ) {
			return INF;
		}
		$found = $hi;
		while ( $lo <= $hi ) {
			$mid = $lo + intdiv( $hi - $lo, 2 );
			if ( $check( $mid ) ) {
				$found = $mid;
				$hi    = $mid - 1;
			} else {
				$lo = $mid + 1;
			}
		}
		// Because rounding can let a smaller pixel fit too, probe two steps back.
		for ( $probe = max( $pixels, $found - 2 ); $probe < $found; $probe++ ) {
			if ( $check( $probe ) ) {
				return $probe / $side;
			}
		}
		return $found / $side;
	}

	private function credit_places( Rect $image, Placement $placement, string $slug, float $aspect, Credit $credit ): bool {
		$rect    = $this->geometry( $image, $placement, $aspect );
		$visible = $this->artwork->visible( $this->artwork->path( $slug, $rect->pill ), $rect );
		return $this->painter->fits( new Burned( $placement, $rect, $image ), $credit, $visible );
	}

	private function qr_cells(): QrCell {
		return $this->artwork->qr_cells();
	}

	// Because a camera reads no module under three pixels.
	private function scannable_pill_height( QrCell $cells, string $slug, QrMatrix $qr ): int {
		return $cells->pill_height_for( $slug, $qr->cell_width_for( self::QR_MODULE_PIXELS, $cells->padding( $slug ) ) );
	}

	public function resolve( string $source, Placement $placement ): Placement {
		$resolved = $this->prepare( $source, $placement )[2];
		$this->preflight( $resolved, false );
		return $resolved;
	}

	public function preflight( Placement $placement, bool $qr ): void {
		$variant = $placement->variant;
		$base    = str_ends_with( $variant, '-50' ) ? $placement->with_variant( substr( $variant, 0, -3 ) ) : $placement;
		$this->artwork->require_slug( $base->artwork_slug( $this->locale ) );
		$slug = $placement->qr_slug( $this->locale );
		if ( $qr && null !== $slug ) {
			$this->artwork->require_slug( $slug );
			$this->qr_cells()->padding( $slug );
		}
	}

	public function geometry( Rect $image, Placement $placement, float $aspect, int $min_height = self::MIN_HEIGHT ): Rect {
		$width       = $image->width;
		$height      = $image->height;
		$chosen      = max( self::MIN_HEIGHT, min( $width * $placement->size / 100, $height * self::MAX_HEIGHT_SHARE ) );
		$box_height  = min( max( $min_height, $chosen ) * self::ARTWORK_BLEED, $width * self::MAX_BOX_SHARE / $aspect, $height * self::MAX_BOX_SHARE );
		$pill_height = $box_height / self::ARTWORK_BLEED;
		$margin      = (int) round( min( $pill_height, $chosen ) * self::MARGIN_SHARE );
		$box_w       = max( 1, (int) round( $box_height * $aspect ) );
		$box_h       = max( 1, (int) round( $box_height ) );
		$gap_x       = min( $margin, intdiv( $width - $box_w, 2 ) );
		$gap_y       = min( $margin, intdiv( $height - $box_h, 2 ) );
		return new Rect(
			str_ends_with( $placement->corner, 'right' ) ? $width - $box_w - $gap_x : $gap_x,
			str_starts_with( $placement->corner, 'bottom' ) ? $height - $box_h - $gap_y : $gap_y,
			$box_w,
			$box_h,
			(int) round( $pill_height )
		);
	}

	public function variant_for( float $luminance ): string {
		return $luminance > self::WCAG_BLACK_WHITE_CROSSOVER ? 'black' : 'white';
	}

	public function raster( Placement $placement, int $pill_height ): string {
		return $this->artwork->path( $placement->artwork_slug( $this->locale ), $pill_height );
	}

	/**
	 * @return array{0: Canvas, 1: Rect, 2: Placement}
	 */
	private function prepare( string $source, Placement $placement ): array {
		[ $width, $height ] = $this->io->dimensions( $source );
		$canvas             = $this->io->canvas( $source );
		$rect               = $this->geometry( new Rect( 0, 0, $width, $height ), $placement, $this->aspect( $placement ) );
		if ( 'auto' === $placement->variant ) {
			$placement = $placement->with_variant( $this->variant_for( $canvas->luminance( $rect ) ) );
		}
		return array( $canvas, $rect, $placement );
	}

	public function aspect( Placement $placement ): float {
		return $this->artwork->aspect( $placement->with_variant( 'black' )->artwork_slug( $this->locale ) );
	}
}
