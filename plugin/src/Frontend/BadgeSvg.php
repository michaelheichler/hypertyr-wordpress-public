<?php

declare(strict_types=1);

namespace Hypertyr\Frontend;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Label\LabelKind;

/**
 * @phpstan-type BadgeLayers array{metadata?: bool, c2pa?: bool, watermark?: bool}
 * @phpstan-type LitArcs array{0: bool, 1: bool, 2: bool}
 */
final class BadgeSvg {

	private const TONE_COLORS = array(
		'authentic'         => array(
			'ring' => '#10707C',
			'pill' => '#10707C',
		),
		'leaning_authentic' => array(
			'ring' => '#3E97A0',
			'pill' => '#2E7178',
		),
		'diffuse'           => array(
			'ring' => '#7A8280',
			'pill' => '#636968',
		),
		'leaning_synthetic' => array(
			'ring' => '#7C6BB0',
			'pill' => '#6F5CA8',
		),
		'synthetic'         => array(
			'ring' => '#53409B',
			'pill' => '#53409B',
		),
	);

	private const CAPSULE_WIDTHS = array(
		'HUMAN'   => 316,
		'AI'      => 172,
		'AI EDIT' => 356,
	);

	public static function word_for( LabelKind $kind ): string {
		return match ( $kind ) {
			LabelKind::HumanGenerated => 'HUMAN',
			LabelKind::AiGenerated    => 'AI',
			LabelKind::AiModified     => 'AI EDIT',
		};
	}

	public static function normalize_tone( string $tone ): string {
		if ( 'inconclusive' === $tone ) {
			return 'diffuse';
		}
		return isset( self::TONE_COLORS[ $tone ] ) ? $tone : 'declared';
	}

	/** @var list<string> */
	private readonly array $polygons;

	public function __construct( ?DisplayArtwork $artwork = null ) {
		$mark           = ( $artwork ?? DisplayArtwork::for_current_site() )->bytes( DisplayArtwork::MARK );
		$this->polygons = null !== $mark && 5 === preg_match_all( '/<polygon points="([0-9., ]+)"\/>/', $mark, $matches ) ? $matches[1] : array();
	}

	/** @param BadgeLayers $layers */
	public static function render( LabelKind $kind, string $tone, string $variant, array $layers = array(), ?DisplayArtwork $artwork = null ): string {
		return ( new self( $artwork ) )->medal( $kind, $tone, $variant, $layers );
	}

	/** @param BadgeLayers $layers */
	public function medal( LabelKind $kind, string $tone, string $variant, array $layers ): string {
		if ( ! $this->polygons ) {
			return '';
		}
		$word       = self::word_for( $kind );
		$normalized = self::normalize_tone( $tone );
		$dark       = ! str_starts_with( $variant, 'white' );
		$lit        = array(
			! empty( $layers['metadata'] ),
			! empty( $layers['c2pa'] ),
			! empty( $layers['watermark'] ),
		);
		return self::svg( $word, $normalized, $dark, $lit, $this->polygons );
	}

	public static function detect_lockup_svg( ?DisplayArtwork $artwork = null ): string {
		$artwork ??= DisplayArtwork::for_current_site();
		$logo      = $artwork->bytes( DisplayArtwork::LOGO );
		$detect    = $artwork->bytes( DisplayArtwork::DETECT );
		$inline    = $artwork->statement_letter();
		if ( null === $logo || null === $detect || null === $inline ) {
			return '';
		}
		$letters = explode( '<g id="letters">', $logo, 2 )[1] ?? '';
		if ( 11 !== preg_match_all( '/<(polygon|path|rect) fill="#[0-9A-F]{6}" (points="[0-9., ]+"|d="[a-zA-Z0-9., -]+"|x="[0-9.]+" y="[0-9.]+" width="[0-9.]+" height="[0-9.]+")\/>/', $letters, $shapes ) ) {
			return '';
		}
		if ( 6 !== preg_match_all( '/<path d="([^"]+)"\/>/', $detect, $paths ) ) {
			return '';
		}
		$paths[1][4] = $inline;
		$svg         = '<svg class="hypertyr-detect-lockup" xmlns="http://www.w3.org/2000/svg" viewBox="583 252 2265 108" aria-hidden="true" focusable="false"><g fill="currentColor">';
		foreach ( $shapes[1] as $index => $tag ) {
			if ( 7 === $index ) {
				$svg .= '</g><g class="hypertyr-tyr">';
			}
			$svg .= '<' . $tag . ' ' . $shapes[2][ $index ] . '/>';
		}
		$svg .= '</g><g fill="currentColor" fill-rule="evenodd" transform="translate(1955 252.44)">';
		foreach ( $paths[1] as $path ) {
			$svg .= '<path d="' . esc_attr( $path ) . '"/>';
		}
		return $svg . '</g></svg>';
	}

	public static function chevron_svg(): string {
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 12 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4.5 2.5L8 6L4.5 9.5"/></svg>';
	}

	/**
	 * Bespoke Sealed Certificate Sheet icon for checked/certified single-row badges (zero generic checkmark).
	 */
	public static function certified_symbol_svg(): string {
		return '<svg class="hypertyr-badge-wing__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. '<rect x="2" y="2.5" width="12" height="9.2" rx="1.6"/>'
			. '<path d="M4.6 5.8h4.2M4.6 8.4h2.6"/>'
			. '<circle cx="11.4" cy="9.2" r="2.2" fill="currentColor" stroke="var(--badge-bg, #181611)" stroke-width="1.1"/>'
			. '<path d="M10.5 11.4l-.4 2.7 1.3-.8 1.3.8-.4-2.7" fill="currentColor" stroke="none"/>'
			. '</svg>';
	}

	/**
	 * @param LitArcs $lit
	 * @param list<string> $points
	 */
	private static function svg( string $word, string $tone, bool $dark, array $lit, array $points ): string {
		$fill     = $dark ? '#181611' : '#FFFDF7';
		$fg       = $dark ? '#FFFDF7' : '#181611';
		$green    = $dark ? '#04C654' : '#039640';
		$dim      = $dark ? 'rgba(255,253,247,0.24)' : 'rgba(24,22,17,0.18)';
		$edge_rim = $dark ? 'rgba(255,253,247,0.22)' : 'rgba(24,22,17,0.16)';

		$r_outer = 133.5;
		$r_ring  = 121.48;
		$sw      = 24.03;

		if ( 'declared' !== $tone ) {
			$ring = sprintf(
				'<circle cx="133.5" cy="133.5" r="%.2f" fill="none" stroke="%s" stroke-width="%.2f"/>',
				$r_ring,
				self::TONE_COLORS[ $tone ]['ring'],
				$sw
			);
		} else {
			$c    = 2.0 * M_PI * $r_ring;
			$gap  = $c * 0.04;
			$arc  = $c / 3.0 - $gap;
			$ring = '';
			for ( $i = 0; $i < 3; $i++ ) {
				$offset = -( $i * $c / 3.0 ) + $c / 4.0 - $gap / 2.0;
				$stroke = $lit[ $i ] ? $green : $dim;
				$ring  .= sprintf(
					'<circle cx="133.5" cy="133.5" r="%.2f" fill="none" stroke="%s" stroke-width="%.2f" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f"/>',
					$r_ring,
					$stroke,
					$sw,
					$arc,
					$c - $arc,
					$offset
				);
			}
		}

		$plate_w    = self::CAPSULE_WIDTHS[ $word ] ?? 316;
		$plate_h    = 90.78;
		$plate_x    = 133.5 - $plate_w / 2.0;
		$plate_y    = 184.23;
		$plate_fill = 'declared' === $tone ? $fg : self::TONE_COLORS[ $tone ]['pill'];
		$plate_text = 'declared' === $tone ? $fill : '#FFFDF7';

		return '<svg class="hypertyr-badge-svg hypertyr-badge-svg--full" xmlns="http://www.w3.org/2000/svg" viewBox="-6 -6 279 279" aria-hidden="true" focusable="false">'
			. sprintf( '<circle cx="133.5" cy="133.5" r="%.1f" fill="%s" stroke="%s" stroke-width="4"/>', $r_outer, $fill, $edge_rim )
			. $ring
			. '<g class="hypertyr-badge-mark">'
			. self::mark_group( 56.07, 0.1068, $green, $fg, $points )
			. '</g>'
			. '<g class="hypertyr-badge-capsule">'
			. sprintf(
				'<rect x="%.2f" y="%.2f" width="%d" height="%.2f" rx="45.39" ry="45.39" fill="%s" stroke="%s" stroke-width="6.8"/>',
				$plate_x,
				$plate_y,
				$plate_w,
				$plate_h,
				$plate_fill,
				$fill
			)
			. sprintf(
				'<text x="133.5" y="246.5" text-anchor="middle" font-family="Fira Sans, system-ui, sans-serif" font-weight="800" font-size="56" letter-spacing="3.2" fill="%s">%s</text>',
				$plate_text,
				esc_html( $word )
			)
			. '</g>'
			. '</svg>';
	}

	/** @param list<string> $polygons */
	private static function mark_group( float $ty, float $scale, string $green, string $fg, array $polygons ): string {
		$tx = 133.5 - 520.0 * $scale;
		$g  = sprintf( '<g transform="translate(%.2f,%.2f) scale(%.5f) translate(-480,-450)">', $tx, $ty, $scale );
		$g .= '<g fill="' . $green . '">';
		foreach ( $polygons as $index => $points ) {
			if ( 3 === $index ) {
				$g .= '</g><g fill="' . $fg . '">';
			}
			$g .= '<polygon points="' . esc_attr( $points ) . '"/>';
		}
		return $g . '</g></g>';
	}
}
