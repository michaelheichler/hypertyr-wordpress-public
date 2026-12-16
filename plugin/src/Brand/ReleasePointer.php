<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ReleasePointer {

	public const RELEASE_ID_PATTERN = '/\Ahypertyr-rel-s[1-9][0-9]{0,9}-[0-9a-f]{16}-[0-9a-f]{16}(?:-[0-9a-f]{16})?\z/';
	public const PAIRED_ID_PATTERN  = '/\Ahypertyr-rel-s[1-9][0-9]{0,9}-[0-9a-f]{16}-[0-9a-f]{16}-[0-9a-f]{16}\z/';
	private const KEY_ID_PATTERN    = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
	private const SHA256_PATTERN    = '/\A[0-9a-f]{64}\z/';

	public function __construct(
		public readonly string $release_id,
		public readonly int $serial,
		public readonly string $key_id,
		public readonly string $manifest_sha256,
		public readonly string $pack_sha256,
		public readonly int $pack_length,
		public readonly string $plugin_min,
		public readonly string $plugin_max,
		public readonly int $activated_at,
		public readonly ?string $lockup_frame_sha256 = null
	) {
		$this->assert_valid();
		$this->assert_lockup_binding();
	}

	public static function from_manifest( VerifiedManifest $manifest, int $activated_at ): self {
		$release_id = self::build_release_id( $manifest, null );
		return new self(
			$release_id,
			$manifest->serial,
			$manifest->key_id,
			$manifest->manifest_sha256,
			$manifest->pack_sha256,
			$manifest->pack_length,
			$manifest->plugin_min,
			$manifest->plugin_max,
			$activated_at
		);
	}

	public static function from_bundle( VerifiedBundle $bundle, int $activated_at ): self {
		$manifest   = $bundle->pack->manifest;
		$lockup_sha = $bundle->lockups->frame_sha256;
		return new self(
			self::build_release_id( $manifest, $lockup_sha ),
			$manifest->serial,
			$manifest->key_id,
			$manifest->manifest_sha256,
			$manifest->pack_sha256,
			$manifest->pack_length,
			$manifest->plugin_min,
			$manifest->plugin_max,
			$activated_at,
			$lockup_sha
		);
	}

	public static function from_array( mixed $raw ): self {
		if ( ! is_array( $raw ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer record must be an associative array.' );
		}
		return new self(
			self::string_field( $raw, 'release_id' ),
			self::int_field( $raw, 'serial' ),
			self::string_field( $raw, 'key_id' ),
			self::string_field( $raw, 'manifest_sha256' ),
			self::string_field( $raw, 'pack_sha256' ),
			self::int_field( $raw, 'pack_length' ),
			self::string_field( $raw, 'plugin_min' ),
			self::string_field( $raw, 'plugin_max' ),
			self::int_field( $raw, 'activated_at' ),
			self::optional_string_field( $raw, 'lockup_frame_sha256' )
		);
	}

	/**
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		$encoded = array(
			'release_id'      => $this->release_id,
			'serial'          => $this->serial,
			'key_id'          => $this->key_id,
			'manifest_sha256' => $this->manifest_sha256,
			'pack_sha256'     => $this->pack_sha256,
			'pack_length'     => $this->pack_length,
			'plugin_min'      => $this->plugin_min,
			'plugin_max'      => $this->plugin_max,
			'activated_at'    => $this->activated_at,
		);
		if ( null !== $this->lockup_frame_sha256 ) {
			$encoded['lockup_frame_sha256'] = $this->lockup_frame_sha256;
		}
		return $encoded;
	}

	public static function has_matching_lockup_binding( string $release_id, ?string $lockup_frame_sha256 ): bool {
		$is_paired = 1 === preg_match( self::PAIRED_ID_PATTERN, $release_id );
		if ( null === $lockup_frame_sha256 ) {
			return ! $is_paired;
		}
		return $is_paired
			&& 1 === preg_match( self::SHA256_PATTERN, $lockup_frame_sha256 )
			&& str_ends_with( $release_id, '-' . substr( $lockup_frame_sha256, 0, 16 ) );
	}

	private static function build_release_id( VerifiedManifest $manifest, ?string $lockup_sha ): string {
		$base = sprintf(
			'hypertyr-rel-s%d-%s-%s',
			$manifest->serial,
			substr( $manifest->manifest_sha256, 0, 16 ),
			substr( $manifest->pack_sha256, 0, 16 )
		);
		return null === $lockup_sha ? $base : $base . '-' . substr( $lockup_sha, 0, 16 );
	}

	private function assert_valid(): void {
		$valid_versions = null !== TrustProfile::parse_version_triple( $this->plugin_min )
			&& null !== TrustProfile::parse_version_triple( $this->plugin_max );
		$valid          = 1 === preg_match( self::RELEASE_ID_PATTERN, $this->release_id )
			&& $this->serial >= PackLimits::MIN_SERIAL
			&& $this->serial <= PackLimits::MAX_SERIAL
			&& 1 === preg_match( self::KEY_ID_PATTERN, $this->key_id )
			&& 1 === preg_match( self::SHA256_PATTERN, $this->manifest_sha256 )
			&& 1 === preg_match( self::SHA256_PATTERN, $this->pack_sha256 )
			&& $this->pack_length >= PackLimits::MIN_PACK_BYTES
			&& $this->pack_length <= PackLimits::MAX_PACK_BYTES
			&& $valid_versions
			&& $this->activated_at >= 0;
		if ( ! $valid ) {
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer fields failed integrity validation.' );
		}
	}

	private function assert_lockup_binding(): void {
		if ( ! self::has_matching_lockup_binding( $this->release_id, $this->lockup_frame_sha256 ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer lockup binding failed integrity validation.' );
		}
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function string_field( array $raw, string $key ): string {
		$value = $raw[ $key ] ?? null;
		if ( ! is_string( $value ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer string field is missing or invalid.' );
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
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer optional string field is invalid.' );
		}
		return $raw[ $key ];
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function int_field( array $raw, string $key ): int {
		$value = $raw[ $key ] ?? null;
		if ( ! is_int( $value ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Release pointer integer field is missing or invalid.' );
		}
		return $value;
	}
}
