<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Support\PluginInfo;

final class TrustProfile {

	public const RELEASE_ASSET_COUNT         = 254;
	public const RELEASE_PAYLOAD_BYTES       = 6315373;
	public const RELEASE_PAYLOAD_SHA256      = '640ba650394fdd8f1e8da64ceaa5a4e4a804fc1b85929b41155f12fbcf516bb8';
	public const RELEASE_ASSETS_ARRAY_BYTES  = 47403;
	public const RELEASE_ASSETS_ARRAY_SHA256 = 'be66d8ba160ba9cec78db73ebaa9bed18addeb49f11b994d0b8920fa4a8a5237';

	private const SHA256_PATTERN  = '/\A[0-9a-f]{64}\z/';
	private const VERSION_PATTERN = '/\A(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\.(0|[1-9][0-9]{0,4})\z/';

	/**
	 * @param array{int, int, int}       $plugin_version_triple
	 * @param array<string, string>|null $expected_digests
	 */
	private function __construct(
		private readonly Keyring $keyring,
		private readonly array $plugin_version_triple,
		private readonly ?array $expected_digests,
		private readonly ?ProductLockupTrust $lockup_trust = null,
		public readonly bool $paid_only = false
	) {}

	public static function release( Keyring $keyring, string $plugin_version = PluginInfo::VERSION ): self {
		return self::pinned( $keyring, $plugin_version, false );
	}

	public static function paid( Keyring $keyring, string $plugin_version = PluginInfo::VERSION ): self {
		return self::pinned( $keyring, $plugin_version, true );
	}

	private static function pinned( Keyring $keyring, string $plugin_version, bool $paid_only ): self {
		$triple = self::parse_version_triple( $plugin_version );
		if ( null === $triple ) {
			throw new \InvalidArgumentException( 'Plugin version must use numeric major.minor.patch form.' );
		}
		return new self( $keyring, $triple, null, ProductLockupTrust::release(), $paid_only );
	}

	/**
	 * @param array<string, string> $expected_digests
	 */
	public static function from_runtime_map(
		Keyring $keyring,
		array $expected_digests,
		string $plugin_version = PluginInfo::VERSION
	): self {
		$triple = self::parse_version_triple( $plugin_version );
		if ( null === $triple ) {
			throw new \InvalidArgumentException( 'Plugin version must use numeric major.minor.patch form.' );
		}
		$count = count( $expected_digests );
		if ( $count < PackLimits::MIN_ASSETS || $count > PackLimits::MAX_ASSETS ) {
			throw new \InvalidArgumentException( 'Expected asset map count is outside protocol bounds.' );
		}
		$validated = array();
		foreach ( $expected_digests as $id => $sha256 ) {
			AssetPathRules::assert_valid_id( $id );
			if ( 1 !== preg_match( self::SHA256_PATTERN, $sha256 ) ) {
				throw new \InvalidArgumentException( 'Expected asset digest must be 64 lowercase hex characters.' );
			}
			$validated[ $id ] = $sha256;
		}
		return new self( $keyring, $triple, $validated );
	}

	public function keyring(): Keyring {
		return $this->keyring;
	}

	public function is_release(): bool {
		return null === $this->expected_digests;
	}

	public function requires_product_lockups(): bool {
		return null !== $this->lockup_trust;
	}

	public function product_lockup_trust(): ?ProductLockupTrust {
		return $this->lockup_trust;
	}

	public function with_product_lockup_trust( ProductLockupTrust $lockup_trust ): self {
		if ( $this->is_release() ) {
			throw new \LogicException( 'Release trust profile lockup digest cannot be overridden.' );
		}
		return new self( $this->keyring, $this->plugin_version_triple, $this->expected_digests, $lockup_trust );
	}

	public function assert_matches_manifest( VerifiedManifest $manifest ): void {
		$this->assert_compatible_version( $manifest->plugin_min, $manifest->plugin_max );
		if ( $this->paid_only ) {
			PaidArtwork::assert_manifest( $manifest );
			return;
		}
		if ( null === $this->expected_digests ) {
			$this->assert_matches_release_reference( $manifest );
			return;
		}
		$this->assert_matches_runtime_map( $manifest, $this->expected_digests );
	}

	/**
	 * @return array{int, int, int}|null
	 */
	public static function parse_version_triple( string $version ): ?array {
		if ( 1 !== preg_match( self::VERSION_PATTERN, $version, $matches ) ) {
			return null;
		}
		$major = (int) $matches[1];
		$minor = (int) $matches[2];
		$patch = (int) $matches[3];
		if ( $major > PackLimits::MAX_VERSION_PART || $minor > PackLimits::MAX_VERSION_PART || $patch > PackLimits::MAX_VERSION_PART ) {
			return null;
		}
		return array( $major, $minor, $patch );
	}

	/**
	 * @param array{int, int, int} $left
	 * @param array{int, int, int} $right
	 */
	public static function compare_versions( array $left, array $right ): int {
		return $left <=> $right;
	}

	private function assert_compatible_version( string $plugin_min, string $plugin_max ): void {
		$min = self::parse_version_triple( $plugin_min );
		$max = self::parse_version_triple( $plugin_max );
		if ( null === $min || null === $max ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest plugin version range is invalid.' );
		}
		if ( self::compare_versions( $this->plugin_version_triple, $min ) < 0
			|| self::compare_versions( $this->plugin_version_triple, $max ) > 0 ) {
			throw new BrandVerificationException( 'incompatible_plugin', 'Pack compatibility range does not include this plugin version.' );
		}
	}

	private function assert_matches_release_reference( VerifiedManifest $manifest ): void {
		$assets_json = $manifest->canonical_assets_json();
		$matches     = self::RELEASE_ASSET_COUNT === count( $manifest->assets() )
			&& self::RELEASE_PAYLOAD_BYTES === $manifest->pack_length
			&& hash_equals( self::RELEASE_PAYLOAD_SHA256, $manifest->pack_sha256 )
			&& self::RELEASE_ASSETS_ARRAY_BYTES === strlen( $assets_json )
			&& hash_equals( self::RELEASE_ASSETS_ARRAY_SHA256, hash( 'sha256', $assets_json ) );
		if ( ! $matches ) {
			throw new BrandVerificationException( 'incomplete_pack', 'Manifest does not match the pinned release asset reference.' );
		}
	}

	/**
	 * @param array<string, string> $expected
	 */
	private function assert_matches_runtime_map( VerifiedManifest $manifest, array $expected ): void {
		$assets = $manifest->assets();
		if ( count( $assets ) !== count( $expected ) ) {
			throw new BrandVerificationException( 'incomplete_pack', 'Manifest asset set is incomplete or contains unlisted assets.' );
		}
		foreach ( $assets as $asset ) {
			$expected_sha = $expected[ $asset->id ] ?? null;
			if ( null === $expected_sha || ! hash_equals( $expected_sha, $asset->sha256 ) ) {
				throw new BrandVerificationException( 'incomplete_pack', 'Manifest asset digest or path does not match the trusted map.' );
			}
		}
	}
}
