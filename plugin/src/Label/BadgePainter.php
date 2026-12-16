<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class BadgePainter {

	public const WORD = 'badge';
	public const MARK = 'badge-mark';
	// Because the Medal fit keeps 0.3 of the diameter free on both corner edges.
	public const CORNER_MARGIN_SHARE = 0.3;
	// Because the capsule centred on 0.86 d and 0.34 d tall ends at 1.03 d.
	public const WORD_BOX_HEIGHT_SHARE = 1.03;
	private const CAPSULE_CENTRE_SHARE = 0.86;
	private const CAPSULE_HEIGHT_SHARE = 0.34;
	// Because the generator floors it at 0.62 d, only a wider word widens the box.
	private const CAPSULE_MIN_WIDTH_SHARE = 0.62;
	// Because the capsule stroke of 0.025 d straddles its outline.
	private const CAPSULE_STROKE_SHARE = 0.025;
	// Because Rect rounding moves each box edge by up to half a pixel.
	private const ROUNDING_PX = 1.0;
	// Because the generator draws 0.02 d of bleed around disc and capsule.
	private const ARTWORK_BLEED_SHARE = 0.02;
	private const DECLARED_TONE       = 'declared';
	// Because the Verified pill artwork draws its Badge on the Ink Band.
	private const VERIFIED_SCHEME = 'black';
	private const RING_LAYERS     = array( 'metadata', 'watermark', 'c2pa' );

	public function __construct( private readonly RasterArtwork $artwork ) {}

	/**
	 * @param array<string, bool> $badge_layers
	 */
	public function burn( Canvas $canvas, Rect $image, Placement $placement, string $form, float $diameter, \Closure $variant_for, array $badge_layers ): Burned {
		[ $artwork, $hit, $ring ] = $this->placed( $image, $placement, $form, $diameter );
		if ( 'auto' === $placement->variant ) {
			$placement = $placement->with_variant( $variant_for( $canvas->luminance( $hit ) ) );
		}
		$opacity = null === $placement->verified_pill ? $placement->opacity : 100;
		$stack   = array();
		foreach ( $this->layers( $placement, $form, $badge_layers ) as [ $slug, $on_ring ] ) {
			$stack[] = array( $this->artwork->path( $slug, $diameter ), $on_ring ? $ring : $artwork );
		}
		$canvas->overlay_stack( $stack, $opacity );
		return new Burned( $placement, $hit, $image, null, $form );
	}

	// Because the Badge box never depends on the variant, a step is measured unburned.
	public function measure( Rect $image, Placement $placement, string $form, float $diameter ): Burned {
		return new Burned( $placement, $this->placed( $image, $placement, $form, $diameter )[1], $image, null, $form );
	}

	/**
	 * @return array{0: Rect, 1: Rect, 2: Rect}
	 */
	private function placed( Rect $image, Placement $placement, string $form, float $diameter ): array {
		return $this->geometry( $image, $placement->corner, $form, $diameter, $this->artwork->aspect( $this->slug( $placement->with_variant( 'black' ), $form ), (float) max( RasterArtwork::HEIGHTS ) ) );
	}

	public function slug( Placement $placement, string $form ): string {
		if ( null !== $placement->verified_pill ) {
			$verdict = $placement->verified_pill->value;
			return self::MARK === $form ? "badge-mark-{$verdict}-" . self::VERIFIED_SCHEME : "badge-verified-{$verdict}";
		}
		$tone = str_replace( '_', '-', $placement->detect ? $placement->kind->detect_tone() : self::DECLARED_TONE );
		$face = self::MARK === $form ? 'mark' : str_replace( '_', '-', $placement->kind->value );
		return "badge-{$face}-{$tone}-{$placement->variant}";
	}

	/**
	 * @param array<string, bool> $badge_layers
	 * @return list<array{0: string, 1: bool}>
	 */
	private function layers( Placement $placement, string $form, array $badge_layers ): array {
		if ( null !== $placement->verified_pill || $placement->detect ) {
			return array( array( $this->slug( $placement, $form ), false ) );
		}
		$face   = str_replace( '_', '-', $placement->kind->value ) . '-' . self::DECLARED_TONE . "-{$placement->variant}";
		$word   = self::MARK !== $form;
		$layers = array( array( $word ? "badge-base-{$face}" : $this->slug( $placement, $form ), false ) );
		foreach ( self::RING_LAYERS as $index => $layer ) {
			$state    = empty( $badge_layers[ $layer ] ) ? 'dim' : 'lit';
			$layers[] = array( 'badge-arc-' . ( $index + 1 ) . "-{$state}-{$placement->variant}", true );
		}
		if ( $word ) {
			$layers[] = array( "badge-capsule-{$face}", false );
		}
		return $layers;
	}

	/**
	 * @return array{0: float, 1: float, 2: float, 3: float}
	 */
	public static function disc_ring( string $form, float $box_width, float $box_height ): array {
		$diameter = self::MARK === $form ? $box_height : $box_height / self::WORD_BOX_HEIGHT_SHARE;
		return array(
			round( 50 * ( $box_width - $diameter ) / max( 1.0, $box_width ), 3 ),
			0.0,
			round( 100 * $diameter / max( 1.0, $box_width ), 3 ),
			round( 100 * $diameter / max( 1.0, $box_height ), 3 ),
		);
	}

	/**
	 * @return array{0: float, 1: float, 2: float, 3: float}|null
	 */
	public static function capsule( string $form, float $box_width, float $box_height ): ?array {
		if ( self::MARK === $form ) {
			return null;
		}
		$diameter = $box_height / self::WORD_BOX_HEIGHT_SHARE;
		$outline  = $box_width > $diameter + self::ROUNDING_PX ? $box_width : self::CAPSULE_MIN_WIDTH_SHARE * $diameter;
		$stroke   = self::CAPSULE_STROKE_SHARE * $diameter;
		$top      = ( self::CAPSULE_CENTRE_SHARE - self::CAPSULE_HEIGHT_SHARE / 2 ) * $diameter - $stroke / 2;
		return array(
			round( 50 * ( $box_width - $outline - $stroke ) / max( 1.0, $box_width ), 3 ),
			round( 100 * $top / max( 1.0, $box_height ), 3 ),
			round( 100 * ( $outline + $stroke ) / max( 1.0, $box_width ), 3 ),
			round( 100 * ( self::CAPSULE_HEIGHT_SHARE * $diameter + $stroke ) / max( 1.0, $box_height ), 3 ),
		);
	}

	/**
	 * @return array{0: Rect, 1: Rect, 2: Rect}
	 */
	private function geometry( Rect $image, string $corner, string $form, float $diameter, float $aspect ): array {
		$bleed      = self::ARTWORK_BLEED_SHARE * $diameter;
		$box_height = ( self::MARK === $form ? 1.0 : self::WORD_BOX_HEIGHT_SHARE ) * $diameter;
		$art_height = $box_height + 2 * $bleed;
		$box_width  = max( $diameter, $art_height * $aspect - 2 * $bleed );
		$margin     = self::CORNER_MARGIN_SHARE * $diameter;
		$left       = str_ends_with( $corner, 'right' ) ? $image->width - $margin - $box_width : $margin;
		$top        = str_starts_with( $corner, 'bottom' ) ? $image->height - $margin - $box_height : $margin;
		$disc_left  = $left + ( $box_width - $diameter ) / 2;
		return array(
			self::rect( $left - $bleed, $top - $bleed, $box_width + 2 * $bleed, $art_height ),
			self::rect( $left, $top, $box_width, $box_height ),
			self::rect( $disc_left - $bleed, $top - $bleed, $diameter + 2 * $bleed, $diameter + 2 * $bleed ),
		);
	}

	private static function rect( float $left, float $top, float $width, float $height ): Rect {
		$x = (int) round( $left );
		$y = (int) round( $top );
		return new Rect( $x, $y, max( 1, (int) round( $left + $width ) - $x ), max( 1, (int) round( $top + $height ) - $y ) );
	}
}
