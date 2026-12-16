<?php

declare(strict_types=1);

namespace Hypertyr\Check;

enum CheckVerdict: string {

	case Authentic = 'authentic';
	case Synthetic = 'synthetic';
	case Diffuse   = 'diffuse';

	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function of( array $test ): ?self {
		$verdict = $test['verdict'] ?? null;
		$raw     = is_string( $verdict ) ? strtolower( trim( $verdict ) ) : '';
		if ( '' === $raw ) {
			return null;
		}
		if ( in_array( $raw, array( 'diffuse', 'inconclusive', 'uncertain' ), true ) ) {
			return self::Diffuse;
		}
		return self::tryFrom( $raw );
	}

	public static function from_backend( string $verdict ): self {
		return match ( strtolower( trim( $verdict ) ) ) {
			'authentic', 'leaning_authentic', 'camera_original', 'aut' => self::Authentic,
			'synthetic', 'leaning_synthetic', 'ai_generated', 'syn'    => self::Synthetic,
			default                               => self::Diffuse,
		};
	}

	public function is_public(): bool {
		return self::Diffuse !== $this;
	}
}
