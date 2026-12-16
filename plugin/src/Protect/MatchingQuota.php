<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingQuota {

	public const SERVER_MAX_CANDIDATES = 64;
	private const CACHE_PREFIX         = 'hypertyr_matching_quota_';
	private const CACHE_TTL            = 300;
	private const ISO_UTC_RE           = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)$/';

	public function __construct(
		public readonly int $limit,
		public readonly int $remaining,
		public readonly ?string $reset_at,
		public readonly int $max_candidates,
		public readonly int $fingerprint_cost,
		public readonly int $compare_cost
	) {}

	/** @param array<mixed> $raw */
	public static function from_array( array $raw ): self {
		$limit            = self::non_negative_int( $raw, 'limit' );
		$remaining        = self::non_negative_int( $raw, 'remaining' );
		$max_candidates   = min( self::positive_int( $raw, 'max_candidates' ), self::SERVER_MAX_CANDIDATES );
		$fingerprint_cost = self::non_negative_int( $raw, 'fingerprint_cost' );
		$compare_cost     = self::non_negative_int( $raw, 'compare_cost' );
		$reset_at         = self::utc_iso_or_null( $raw );
		return new self( $limit, $remaining, $reset_at, $max_candidates, $fingerprint_cost, $compare_cost );
	}

	/** @return array<string, int|string|null> */
	public function to_array(): array {
		return array(
			'limit'            => $this->limit,
			'remaining'        => $this->remaining,
			'reset_at'         => $this->reset_at,
			'max_candidates'   => $this->max_candidates,
			'fingerprint_cost' => $this->fingerprint_cost,
			'compare_cost'     => $this->compare_cost,
		);
	}

	public function can_afford( int $cost ): bool {
		return $cost <= 0 || $this->remaining >= $cost;
	}

	public function cache_save( string $site_id ): void {
		if ( '' === $site_id || ! function_exists( 'set_transient' ) ) {
			return;
		}
		set_transient( self::cache_key( $site_id ), $this->to_array(), self::CACHE_TTL );
	}

	public static function cache_read( string $site_id ): ?self {
		if ( '' === $site_id || ! function_exists( 'get_transient' ) ) {
			return null;
		}
		$cached = get_transient( self::cache_key( $site_id ) );
		if ( ! is_array( $cached ) ) {
			return null;
		}
		try {
			return self::from_array( $cached );
		} catch ( MatchingError ) {
			return null;
		}
	}

	private static function cache_key( string $site_id ): string {
		return self::CACHE_PREFIX . substr( hash( 'sha256', $site_id ), 0, 16 );
	}

	/** @param array<mixed> $raw */
	private static function non_negative_int( array $raw, string $key ): int {
		if ( ! array_key_exists( $key, $raw ) || ! is_int( $raw[ $key ] ) || $raw[ $key ] < 0 ) {
			throw self::invalid_response();
		}
		return $raw[ $key ];
	}

	/** @param array<mixed> $raw */
	private static function positive_int( array $raw, string $key ): int {
		if ( ! array_key_exists( $key, $raw ) || ! is_int( $raw[ $key ] ) || $raw[ $key ] <= 0 ) {
			throw self::invalid_response();
		}
		return $raw[ $key ];
	}

	/** @param array<mixed> $raw */
	private static function utc_iso_or_null( array $raw ): ?string {
		if ( ! array_key_exists( 'reset_at', $raw ) || null === $raw['reset_at'] ) {
			return null;
		}
		if ( ! is_string( $raw['reset_at'] ) ) {
			throw self::invalid_response();
		}
		$value = trim( $raw['reset_at'] );
		if ( '' === $value || 1 !== preg_match( self::ISO_UTC_RE, $value ) ) {
			throw self::invalid_response();
		}
		$normalized = str_replace( 'Z', '+00:00', preg_replace( '/\.\d+(?=Z|\+00:00$)/', '', $value ) ?? $value );
		if ( false === \DateTimeImmutable::createFromFormat( \DateTimeInterface::ATOM, $normalized ) ) {
			throw self::invalid_response();
		}
		return $value;
	}

	private static function invalid_response(): MatchingError {
		return new MatchingError(
			esc_html( MatchingError::MATCHING_UNAVAILABLE ),
			esc_html__( 'The hypertyr matching service returned an invalid quota response.', 'hypertyr' ),
			503
		);
	}
}
