<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupVerifier {

	public function __construct(
		private readonly Ed25519Verifier $signature_verifier,
		private readonly ProductLockupParser $parser,
		private readonly ProductLockupTrust $trust
	) {}

	public static function create( ?ProductLockupTrust $trust = null ): self {
		return new self(
			new Ed25519Verifier(),
			new ProductLockupParser(),
			$trust ?? ProductLockupTrust::release()
		);
	}

	public function verify_frame(
		string $frame_bytes,
		VerifiedManifest $manifest,
		TrustProfile $profile
	): VerifiedProductLockups {
		if ( ! $this->signature_verifier->is_available() ) {
			throw new BrandVerificationException( 'crypto_unavailable', 'Ed25519 signature verification is unavailable on this PHP runtime.' );
		}
		$frame      = ProductLockupFrame::from_bytes( $frame_bytes );
		$key_id     = $this->parser->extract_key_id( $frame->json_bytes );
		$public_key = $profile->keyring()->resolve( $key_id );
		$this->signature_verifier->verify( $frame->signature, $frame->json_bytes, $public_key );
		$verified = $this->parser->parse_verified( $frame );
		$profile->assert_matches_manifest( $manifest );
		$this->assert_matches_manifest( $verified, $manifest );
		$this->resolve_trust( $profile )->assert_companion( $verified );
		return $verified;
	}

	public function split_offline_bundle( string $bundle_bytes ): OfflineLockupBundleFrame {
		return OfflineLockupBundleFrame::from_bytes( $bundle_bytes );
	}

	/**
	 * @param resource $stream
	 */
	public function read_offline_bundle_companion( $stream, int $bundle_size ): ProductLockupFrame {
		return OfflineLockupBundleFrame::read_companion_from_bundle_stream( $stream, $bundle_size );
	}

	private function resolve_trust( TrustProfile $profile ): ProductLockupTrust {
		if ( $profile->is_release() ) {
			return ProductLockupTrust::release();
		}
		return $profile->product_lockup_trust() ?? $this->trust;
	}

	private function assert_matches_manifest( VerifiedProductLockups $verified, VerifiedManifest $manifest ): void {
		if ( PackLimits::SCHEMA_VERSION !== $manifest->schema ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Product lockup companion requires a supported primary manifest schema.' );
		}
		if ( ! hash_equals( $manifest->key_id, $verified->key_id ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Product lockup companion key_id does not match the primary manifest.' );
		}
		if ( $verified->serial !== $manifest->serial ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Product lockup companion serial does not match the primary manifest.' );
		}
		$primary_manifest_sha256 = hash( 'sha256', $manifest->manifest_bytes );
		if ( ! hash_equals( $primary_manifest_sha256, $verified->manifest_sha256 )
			|| ! hash_equals( $manifest->manifest_sha256, $verified->manifest_sha256 ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Product lockup companion manifest_sha256 does not match the primary manifest JSON.' );
		}
		if ( ! hash_equals( $manifest->pack_sha256, $verified->pack_sha256 ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Product lockup companion pack_sha256 does not match the primary manifest.' );
		}
	}
}
