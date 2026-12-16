<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ReleaseStager {

	public function __construct(
		private readonly int $site_id,
		private readonly StageWriter $staging_writer,
		private readonly StoragePathPolicy $policy,
		private readonly ReleaseVerifier $release_verifier
	) {}

	public function write_staged_release( string $stage_dir, VerifiedPack|VerifiedBundle $verified, ReleasePointer $pointer ): string {
		$pack       = $verified instanceof VerifiedBundle ? $verified->pack : $verified;
		$lockups    = $verified instanceof VerifiedBundle ? $verified->lockups : null;
		$stage_real = $this->policy->ensure_private_dir( $stage_dir );
		$this->staging_writer->write( $pack, $stage_real . DIRECTORY_SEPARATOR . 'assets' );
		PrivateFileOps::atomic_write_file( $stage_real . DIRECTORY_SEPARATOR . ReleaseVerifier::MANIFEST_FILE, $pack->manifest->manifest_bytes );
		PrivateFileOps::atomic_write_file( $stage_real . DIRECTORY_SEPARATOR . ReleaseVerifier::SIGNATURE_FILE, $pack->manifest->signature );
		if ( null !== $lockups ) {
			PrivateFileOps::atomic_write_file( $stage_real . DIRECTORY_SEPARATOR . ReleaseVerifier::LOCKUPS_FILE, $lockups->frame_bytes() );
		}
		$this->write_release_meta_file( $stage_real, $pack->manifest, $pointer );
		$this->verify_staged_release( $stage_real, $pack->manifest, $lockups );
		return $stage_real;
	}

	public function verify_existing_release( string $release_path, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups ): void {
		$this->release_verifier->assert_release_meta_matches( $release_path, $manifest, $lockups );
		$stored_manifest = PrivateFileOps::read_bounded_regular_file( $release_path . DIRECTORY_SEPARATOR . ReleaseVerifier::MANIFEST_FILE, PackLimits::MAX_MANIFEST_BYTES );
		$stored_sig      = PrivateFileOps::read_bounded_regular_file( $release_path . DIRECTORY_SEPARATOR . ReleaseVerifier::SIGNATURE_FILE, PackLimits::SIGNATURE_BYTES );
		if ( ! hash_equals( $manifest->manifest_bytes, $stored_manifest ) || ! hash_equals( $manifest->signature, $stored_sig ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Existing release header does not match verified pack.' );
		}
		if ( null !== $lockups ) {
			$this->release_verifier->verify_staged_lockups( $release_path, $lockups );
		} else {
			$this->release_verifier->assert_no_stray_lockups( $release_path );
		}
		$assets_real = $this->policy->resolve_existing_subdir( $release_path, 'assets' );
		$this->release_verifier->verify_complete_assets_tree( $assets_real, $manifest );
	}

	private function verify_staged_release( string $stage_real, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups ): void {
		$this->release_verifier->verify_complete_assets_tree( $stage_real . DIRECTORY_SEPARATOR . 'assets', $manifest );
		if ( null !== $lockups ) {
			$this->release_verifier->verify_staged_lockups( $stage_real, $lockups );
		}
	}

	private function write_release_meta_file( string $stage_real, VerifiedManifest $manifest, ReleasePointer $pointer ): void {
		$meta = array(
			'schema'          => ReleaseVerifier::RELEASE_META_SCHEMA,
			'owner'           => ReleaseVerifier::RELEASE_OWNER,
			'site_id'         => $this->site_id,
			'release_id'      => $pointer->release_id,
			'serial'          => $manifest->serial,
			'key_id'          => $manifest->key_id,
			'manifest_sha256' => $manifest->manifest_sha256,
			'pack_sha256'     => $manifest->pack_sha256,
			'pack_length'     => $manifest->pack_length,
			'asset_count'     => count( $manifest->assets() ),
			'complete'        => true,
		);
		if ( null !== $pointer->lockup_frame_sha256 ) {
			$meta['lockup_frame_sha256'] = $pointer->lockup_frame_sha256;
		}
		try {
			$json = json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'write_failed', 'Could not encode release metadata.' );
		}
		PrivateFileOps::atomic_write_file( $stage_real . DIRECTORY_SEPARATOR . ReleaseVerifier::RELEASE_META_FILE, $json );
	}
}
