<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Check\CheckVerdict;

final class Placement {

	public const CORNERS        = array( 'top-right', 'top-left', 'bottom-right', 'bottom-left' );
	public const VARIANTS       = array( 'auto', 'black', 'white', 'black-50', 'white-50' );
	public const SIZE_MIN       = 3;
	public const SIZE_MAX       = 14;
	public const SIZE_DEFAULT   = 5;
	public const CORNER_DEFAULT = 'bottom-right';
	public const OPACITY_MIN    = 50;
	public const LABEL_WORDS    = 'label';
	// Because the public badge is a button, its pixel size must stay usable on compact tiles.
	public const BADGE_HEIGHTS = array(
		3  => 30,
		4  => 33,
		5  => 36,
		6  => 44,
		7  => 46,
		8  => 48,
		9  => 50,
		10 => 52,
		11 => 54,
		12 => 56,
		13 => 58,
		14 => 60,
	);
	// Because each wording of a checked pill has its own artwork, by slug infix.
	public const WORDINGS = array(
		self::LABEL_WORDS => '-label',
		'result'          => '',
	);

	private function __construct(
		public readonly LabelKind $kind,
		public readonly string $corner,
		public readonly int $size,
		public readonly int $opacity,
		public readonly string $variant,
		public readonly bool $watermark,
		public readonly ?CheckVerdict $verified_pill = null,
		public readonly bool $detect = false,
		public readonly string $wording = self::LABEL_WORDS
	) {}

	/**
	 * @param array<int|string, mixed> $raw
	 */
	public static function from_array( array $raw ): self {
		$raw_kind = $raw['kind'] ?? null;
		$kind     = LabelKind::from( is_string( $raw_kind ) ? $raw_kind : '' );
		$size     = self::int_val( $raw['size'] ?? null, self::SIZE_DEFAULT );
		$opacity  = self::int_val( $raw['opacity'] ?? null, 100 );
		$corner   = is_string( $raw['corner'] ?? null ) && in_array( $raw['corner'], self::CORNERS, true ) ? $raw['corner'] : self::CORNER_DEFAULT;
		$variant  = is_string( $raw['variant'] ?? null ) && in_array( $raw['variant'], self::VARIANTS, true ) ? $raw['variant'] : 'auto';
		return new self(
			$kind,
			$corner,
			max( self::SIZE_MIN, min( self::SIZE_MAX, $size ) ),
			max( self::OPACITY_MIN, min( 100, $opacity ) ),
			$variant,
			! empty( $raw['watermark'] ),
			self::verified_pill_of( $raw['verified_pill'] ?? null ),
			! empty( $raw['detect'] ) && empty( $raw['verified_pill'] ),
			self::wording_of( $raw )
		);
	}

	/**
	 * @param array<int|string, mixed> $raw
	 */
	// Because the popover must name the words that sit on the burned pill.
	public static function wording_of( array $raw ): string {
		$wording = $raw['wording'] ?? null;
		return is_string( $wording ) && isset( self::WORDINGS[ $wording ] ) ? $wording : self::LABEL_WORDS;
	}

	public function reads_label_words(): bool {
		return ! $this->is_checked() || self::LABEL_WORDS === $this->wording;
	}

	// Because a Verified pill in Label words names the Label of its Result.
	public function worded_kind(): LabelKind {
		return null === $this->verified_pill ? $this->kind : LabelKind::for_verdict( $this->verified_pill );
	}

	public function with_verified_pill( ?CheckVerdict $verdict ): self {
		return self::from_array( array_merge( $this->to_array(), array( 'verified_pill' => $verdict?->value ) ) );
	}

	public function verified_pill_key( string $locale ): string {
		return VerifiedPillArtwork::key( (string) $this->verified_pill?->value, $locale, $this->wording );
	}

	public function verified_pill_slug( bool $qr, string $locale ): string {
		return VerifiedPillArtwork::slug( $this->verified_pill_key( $locale ), $qr );
	}

	public function is_checked(): bool {
		return null !== $this->verified_pill || $this->detect;
	}

	// Because only a checked pill has a Certificate for the QR code to open.
	public function qr_slug( string $locale ): ?string {
		return $this->is_checked() ? $this->artwork_slug( $locale ) . '-qr' : null;
	}

	private static function verified_pill_of( mixed $raw ): ?CheckVerdict {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$verdict = CheckVerdict::tryFrom( $raw );
		return null !== $verdict && $verdict->is_public() ? $verdict : null;
	}

	private static function int_val( mixed $value, int $fallback ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		return is_numeric( $value ) ? (int) $value : $fallback;
	}

	public function with_variant( string $variant ): self {
		return self::from_array( array_merge( $this->to_array(), array( 'variant' => $variant ) ) );
	}

	public function artwork_slug( string $locale ): string {
		if ( null !== $this->verified_pill ) {
			return $this->verified_pill_slug( false, $locale );
		}
		$suffix = $this->detect ? '-detect' . self::WORDINGS[ $this->wording ] . ( str_starts_with( $locale, 'de' ) ? '-de' : '' ) : '';
		return str_replace( '_', '-', $this->kind->value ) . '-' . $this->variant . $suffix;
	}

	/**
	 * @return array{kind: string, corner: string, size: int, opacity: int, variant: string, watermark: bool, verified_pill: ?string, detect: bool, wording: string}
	 */
	public function to_array(): array {
		return array(
			'kind'          => $this->kind->value,
			'corner'        => $this->corner,
			'size'          => $this->size,
			'opacity'       => $this->opacity,
			'variant'       => $this->variant,
			'watermark'     => $this->watermark,
			'verified_pill' => $this->verified_pill?->value,
			'detect'        => $this->detect,
			'wording'       => $this->wording,
		);
	}
}
