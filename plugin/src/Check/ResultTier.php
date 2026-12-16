<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Label\LabelKind;

enum ResultTier: string {

	public const VERIFIED_PILL    = 'verified_badge';
	public const VARIANT_VERIFIED = 'verified';
	public const VARIANT_HYPERTYR = 'hypertyr';
	public const VARIANT_CREATOR  = 'creator';

	case Synthetic        = 'synthetic';
	case LeaningSynthetic = 'leaning_synthetic';
	case Diffuse          = 'diffuse';
	case LeaningAuthentic = 'leaning_authentic';
	case Authentic        = 'authentic';

	public static function from_backend( string $raw ): ?self {
		$normalized = strtolower( trim( $raw ) );
		if ( in_array( $normalized, array( 'diffuse', 'inconclusive', 'uncertain' ), true ) ) {
			return self::Diffuse;
		}
		return self::tryFrom( $normalized );
	}

	public function verdict(): CheckVerdict {
		return match ( $this ) {
			self::Authentic, self::LeaningAuthentic => CheckVerdict::Authentic,
			self::Synthetic, self::LeaningSynthetic => CheckVerdict::Synthetic,
			self::Diffuse => CheckVerdict::Diffuse,
		};
	}

	public function is_diffuse(): bool {
		return self::Diffuse === $this;
	}

	// Default missing band to leaning because older backends sent weak verdicts.
	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function of( array $test ): ?self {
		$raw_tier = $test['result_tier'] ?? ( $test['tier'] ?? null );
		$tier     = is_string( $raw_tier ) ? self::from_backend( $raw_tier ) : null;
		if ( null !== $tier ) {
			return $tier;
		}
		$leaning = 'clear' !== ( $test['band'] ?? null );
		return match ( CheckVerdict::of( $test ) ) {
			CheckVerdict::Authentic => $leaning ? self::LeaningAuthentic : self::Authentic,
			CheckVerdict::Synthetic => $leaning ? self::LeaningSynthetic : self::Synthetic,
			CheckVerdict::Diffuse   => self::Diffuse,
			null                    => null,
		};
	}

	/**
	 * @return list<string>
	 */
	public function choices(): array {
		return match ( $this ) {
			self::Authentic        => array( self::VERIFIED_PILL ),
			self::Synthetic        => array( LabelKind::AiGenerated->value ),
			self::LeaningSynthetic => array( LabelKind::AiModified->value ),
			self::LeaningAuthentic => array( LabelKind::HumanGenerated->value ),
			self::Diffuse          => array_map( static fn ( LabelKind $kind ): string => $kind->value, LabelKind::cases() ),
		};
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return list<string>
	 */
	public static function choices_for( array $test ): array {
		$expected = self::of( $test )?->choices() ?? array();
		$choices  = $test['choices'] ?? null;
		if ( ! is_array( $choices ) || count( $choices ) !== count( $expected ) ) {
			return $expected;
		}
		$clean = array();
		foreach ( $choices as $choice ) {
			if ( ! is_string( $choice ) || ! in_array( $choice, $expected, true ) ) {
				return $expected;
			}
			$clean[] = $choice;
		}
		return count( array_unique( $clean ) ) === count( $expected ) ? $clean : $expected;
	}

	public function offers( string $choice ): bool {
		return in_array( $choice, $this->choices(), true );
	}

	// Because a stored variant counts only when it matches its tier, the tier decides.
	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function label_variant_for( array $test ): ?string {
		return self::of( $test )?->label_variant();
	}

	public function label_variant(): string {
		return match ( $this ) {
			self::Authentic => self::VARIANT_VERIFIED,
			self::Diffuse   => self::VARIANT_CREATOR,
			default         => self::VARIANT_HYPERTYR,
		};
	}

	public function certainty(): ?string {
		return match ( $this ) {
			self::Authentic, self::Synthetic               => 'high',
			self::LeaningAuthentic, self::LeaningSynthetic => 'medium',
			self::Diffuse                                  => null,
		};
	}
}
