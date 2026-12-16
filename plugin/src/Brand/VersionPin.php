<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class VersionPin {

	public const PIN_ID_PATTERN = '/\A[0-9a-f]{32}\z/';
	private const OWNER_PATTERN = '/\A[A-Za-z0-9._:@\/-]{1,128}\z/';
	private const SHA256_REGEX  = '/\A[0-9a-f]{64}\z/';

	public function __construct(
		public readonly string $pin_id,
		public readonly string $release_id,
		public readonly int $serial,
		public readonly string $manifest_sha256,
		public readonly string $owner,
		public readonly int $created_at,
		public readonly int $expires_at,
		public readonly ?string $lockup_frame_sha256 = null
	) {
		$this->assert_valid();
		$this->assert_lockup_binding();
	}

	public static function create( ReleasePointer $pointer, string $owner, int $created_at ): self {
		return new self(
			bin2hex( random_bytes( 16 ) ),
			$pointer->release_id,
			$pointer->serial,
			$pointer->manifest_sha256,
			$owner,
			$created_at,
			0,
			$pointer->lockup_frame_sha256
		);
	}

	public function with_ttl( int $ttl_seconds ): self {
		if ( $ttl_seconds < 0 ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Pin TTL must be non-negative.' );
		}
		return new self(
			$this->pin_id,
			$this->release_id,
			$this->serial,
			$this->manifest_sha256,
			$this->owner,
			$this->created_at,
			$ttl_seconds > 0 ? $this->created_at + $ttl_seconds : 0,
			$this->lockup_frame_sha256
		);
	}

	public static function from_array( mixed $raw ): self {
		if ( ! is_array( $raw ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin record must be an associative array.' );
		}
		return new self(
			self::string_field( $raw, 'pin_id' ),
			self::string_field( $raw, 'release_id' ),
			self::int_field( $raw, 'serial' ),
			self::string_field( $raw, 'manifest_sha256' ),
			self::string_field( $raw, 'owner' ),
			self::int_field( $raw, 'created_at' ),
			self::int_field( $raw, 'expires_at' ),
			self::optional_string_field( $raw, 'lockup_frame_sha256' )
		);
	}

	public function is_expired( int $now ): bool {
		return $this->expires_at > 0 && $this->expires_at <= $now;
	}

	/**
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		$encoded = array(
			'pin_id'          => $this->pin_id,
			'release_id'      => $this->release_id,
			'serial'          => $this->serial,
			'manifest_sha256' => $this->manifest_sha256,
			'owner'           => $this->owner,
			'created_at'      => $this->created_at,
			'expires_at'      => $this->expires_at,
		);
		return null === $this->lockup_frame_sha256
			? $encoded
			: array_merge( $encoded, array( 'lockup_frame_sha256' => $this->lockup_frame_sha256 ) );
	}

	private function assert_valid(): void {
		$valid = 1 === preg_match( self::PIN_ID_PATTERN, $this->pin_id )
			&& 1 === preg_match( ReleasePointer::RELEASE_ID_PATTERN, $this->release_id )
			&& $this->serial >= PackLimits::MIN_SERIAL
			&& $this->serial <= PackLimits::MAX_SERIAL
			&& 1 === preg_match( self::SHA256_REGEX, $this->manifest_sha256 )
			&& 1 === preg_match( self::OWNER_PATTERN, $this->owner )
			&& $this->created_at >= 0
			&& ( 0 === $this->expires_at || $this->expires_at > $this->created_at );
		if ( ! $valid ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin fields failed integrity validation.' );
		}
	}

	private function assert_lockup_binding(): void {
		if ( ! ReleasePointer::has_matching_lockup_binding( $this->release_id, $this->lockup_frame_sha256 ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin lockup binding failed integrity validation.' );
		}
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function string_field( array $raw, string $key ): string {
		$value = $raw[ $key ] ?? null;
		if ( ! is_string( $value ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin string field is missing or invalid.' );
		}
		return $value;
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function optional_string_field( array $raw, string $key ): ?string {
		if ( ! array_key_exists( $key, $raw ) || null === $raw[ $key ] ) {
			return null;
		}
		if ( ! is_string( $raw[ $key ] ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin optional string field is invalid.' );
		}
		return $raw[ $key ];
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function int_field( array $raw, string $key ): int {
		$value = $raw[ $key ] ?? null;
		if ( ! is_int( $value ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Version pin integer field is missing or invalid.' );
		}
		return $value;
	}
}
