<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ReleaseVerifier {

	public const RELEASE_META_SCHEMA = 1;
	public const RELEASE_OWNER       = 'hypertyr-brand';
	public const RELEASE_META_FILE   = 'release.json';
	public const MANIFEST_FILE       = 'manifest.json';
	public const SIGNATURE_FILE      = 'manifest.sig';
	public const LOCKUPS_FILE        = 'lockups.frame';
	private const MAX_META_BYTES     = 4096;

	private readonly ProductLockupVerifier $lockup_verifier;

	public function __construct(
		private readonly int $site_id,
		private readonly PackVerifier $verifier,
		private readonly StoragePathPolicy $policy = new StoragePathPolicy(),
		?ProductLockupVerifier $lockup_verifier = null
	) {
		$this->lockup_verifier = $lockup_verifier ?? ProductLockupVerifier::create();
	}

	/**
	 * @return array{manifest: VerifiedManifest, lockups: ?VerifiedProductLockups}
	 */
	public function verify_release_headers( string $release_real, TrustProfile $profile, bool $require_lockups = false ): array {
		$manifest_bytes = PrivateFileOps::read_bounded_regular_file( $release_real . DIRECTORY_SEPARATOR . self::MANIFEST_FILE, PackLimits::MAX_MANIFEST_BYTES );
		$signature      = PrivateFileOps::read_bounded_regular_file( $release_real . DIRECTORY_SEPARATOR . self::SIGNATURE_FILE, PackLimits::SIGNATURE_BYTES );
		$manifest       = $this->verifier->verify_header_parts( $manifest_bytes, $signature, $profile );
		$meta           = $this->read_release_meta( $release_real );
		$expect_lockups = $require_lockups || $profile->requires_product_lockups() || array_key_exists( 'lockup_frame_sha256', $meta );
		$lockups        = null;
		if ( $expect_lockups ) {
			$lockups = $this->verify_stored_lockups( $release_real, $manifest, $profile );
		} else {
			$this->assert_no_stray_lockups( $release_real );
		}
		$this->assert_release_meta_matches( $release_real, $manifest, $lockups );
		return array(
			'manifest' => $manifest,
			'lockups'  => $lockups,
		);
	}

	public function verify_header( string $release_real, string $release_id, TrustProfile $profile ): VerifiedManifest {
		if ( basename( $release_real ) !== $release_id ) {
			throw new BrandVerificationException( 'integrity_failed', 'Release directory name does not match release identifier.' );
		}
		return $this->verify_release_headers( $release_real, $profile, false )['manifest'];
	}

	public function is_owned_release_dir( string $release_path, string $release_id ): bool {
		if ( 1 !== preg_match( ReleasePointer::RELEASE_ID_PATTERN, $release_id ) ) {
			return false;
		}
		try {
			$meta = $this->read_release_meta( $release_path );
		} catch ( BrandVerificationException ) {
			return false;
		}
		return $this->owns_metadata( $meta, $release_id );
	}

	/** @param array<mixed> $meta */
	private function owns_metadata( array $meta, string $release_id ): bool {
		return self::RELEASE_META_SCHEMA === ( $meta['schema'] ?? null )
			&& self::RELEASE_OWNER === ( $meta['owner'] ?? null )
			&& ( $meta['site_id'] ?? null ) === $this->site_id
			&& ( $meta['release_id'] ?? null ) === $release_id;
	}

	public function owned_backup_id( string $backup, ?ReleasePointer $restored ): ?string {
		$meta       = $this->read_release_meta( $backup );
		$release_id = $meta['release_id'] ?? null;
		$lockups    = $meta['lockup_frame_sha256'] ?? null;
		if ( ! is_string( $release_id ) || 1 !== preg_match( ReleasePointer::RELEASE_ID_PATTERN, $release_id )
			|| ! $this->owns_metadata( $meta, $release_id )
			|| true !== ( $meta['complete'] ?? null )
			|| ( null !== $lockups && ! is_string( $lockups ) )
			|| ! ReleasePointer::has_matching_lockup_binding( $release_id, $lockups ) ) {
			return null;
		}
		if ( null !== $restored && ( $release_id !== $restored->release_id
			|| ( $meta['manifest_sha256'] ?? null ) !== $restored->manifest_sha256
			|| ( $meta['pack_sha256'] ?? null ) !== $restored->pack_sha256
			|| $lockups !== $restored->lockup_frame_sha256 ) ) {
			return null;
		}
		return $release_id;
	}

	public function assert_release_meta_matches( string $release_real, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups = null ): void {
		$release_id = basename( $release_real );
		$meta       = $this->read_release_meta( $release_real );
		$valid      = self::RELEASE_META_SCHEMA === ( $meta['schema'] ?? null )
			&& self::RELEASE_OWNER === ( $meta['owner'] ?? null )
			&& ( $meta['site_id'] ?? null ) === $this->site_id
			&& ( $meta['release_id'] ?? null ) === $release_id
			&& ( $meta['serial'] ?? null ) === $manifest->serial
			&& ( $meta['key_id'] ?? null ) === $manifest->key_id
			&& is_string( $meta['manifest_sha256'] ?? null ) && hash_equals( $manifest->manifest_sha256, $meta['manifest_sha256'] )
			&& is_string( $meta['pack_sha256'] ?? null ) && hash_equals( $manifest->pack_sha256, $meta['pack_sha256'] )
			&& ( $meta['pack_length'] ?? null ) === $manifest->pack_length
			&& count( $manifest->assets() ) === ( $meta['asset_count'] ?? null )
			&& true === ( $meta['complete'] ?? null );
		if ( ! $valid ) {
			throw new BrandVerificationException( 'integrity_failed', 'Release metadata failed site, owner, or completeness checks.' );
		}
		$this->assert_meta_lockup_matches( $meta, $lockups );
	}

	public function verify_staged_lockups( string $stage_real, VerifiedProductLockups $lockups ): void {
		$stored = PrivateFileOps::read_bounded_regular_file(
			$stage_real . DIRECTORY_SEPARATOR . self::LOCKUPS_FILE,
			ProductLockupLimits::MAX_FRAME_BYTES
		);
		if ( ! hash_equals( $lockups->frame_bytes(), $stored ) || ! hash_equals( $lockups->frame_sha256, hash( 'sha256', $stored ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Staged product lockup companion failed digest verification.' );
		}
	}

	public function assert_no_stray_lockups( string $release_real ): void {
		$lockup_path = $release_real . DIRECTORY_SEPARATOR . self::LOCKUPS_FILE;
		clearstatcache( true, $lockup_path );
		if ( false !== StagingWriter::run_quiet( static fn (): array|false => lstat( $lockup_path ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Unexpected product lockup companion file found in unpaired release.' );
		}
	}

	public function verify_complete_assets_tree( string $assets_real, VerifiedManifest $manifest ): void {
		$found    = $this->collect_relative_asset_files( $assets_real, '' );
		$expected = array_map( static fn ( AssetRecord $asset ): string => $asset->id, $manifest->assets() );
		sort( $found );
		sort( $expected );
		if ( $found !== $expected ) {
			throw new BrandVerificationException( 'integrity_failed', 'Staged asset tree does not match the exact signed file set.' );
		}
		foreach ( $manifest->assets() as $asset ) {
			$file_real = $this->resolve_asset_file_path( $assets_real, $asset->id );
			$bytes     = PrivateFileOps::read_bounded_regular_file( $file_real, PackLimits::MAX_ASSET_BYTES );
			if ( strlen( $bytes ) !== $asset->length || ! hash_equals( $asset->sha256, hash( 'sha256', $bytes ) ) ) {
				throw new BrandVerificationException( 'integrity_failed', 'Staged asset bytes failed digest verification.' );
			}
		}
	}

	public function read_verified_asset( string $release_real, string $asset_id, TrustProfile $profile ): ResolvedAsset {
		AssetPathRules::assert_valid_id( $asset_id );
		$headers = $this->verify_release_headers( $release_real, $profile, false );
		return $this->read_verified_asset_for_manifest( $release_real, $headers['manifest'], $asset_id );
	}

	public function read_verified_asset_for_manifest( string $release_real, VerifiedManifest $manifest, string $asset_id ): ResolvedAsset {
		AssetPathRules::assert_valid_id( $asset_id );
		$record      = self::find_asset_record( $manifest, $asset_id );
		$assets_real = $this->policy->resolve_existing_subdir( $release_real, 'assets' );
		$file_real   = $this->resolve_asset_file_path( $assets_real, $asset_id );
		$bytes       = PrivateFileOps::read_bounded_regular_file( $file_real, PackLimits::MAX_ASSET_BYTES );
		if ( strlen( $bytes ) !== $record->length || ! hash_equals( $record->sha256, hash( 'sha256', $bytes ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored asset bytes do not match verified manifest digest.' );
		}
		return new ResolvedAsset(
			$this->site_id,
			basename( $release_real ),
			$manifest->serial,
			$manifest->manifest_sha256,
			$record->id,
			$record->mime,
			$record->sha256,
			$file_real,
			$bytes
		);
	}

	public function read_verified_product_lockups( string $release_real, TrustProfile $profile ): ResolvedProductLockups {
		$headers = $this->verify_release_headers( $release_real, $profile, true );
		$lockups = $headers['lockups'];
		if ( null === $lockups ) {
			throw new BrandVerificationException( 'integrity_failed', 'Verified release does not contain a product lockup companion.' );
		}
		$file_real = realpath( $release_real . DIRECTORY_SEPARATOR . self::LOCKUPS_FILE );
		if ( false === $file_real || ! StoragePathPolicy::is_strict_descendant( $file_real, $release_real ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Resolved product lockup companion path escapes the release directory.' );
		}
		return new ResolvedProductLockups(
			$this->site_id,
			basename( $release_real ),
			$headers['manifest']->serial,
			$headers['manifest']->manifest_sha256,
			$lockups->frame_sha256,
			$file_real,
			$lockups->paths,
			$lockups->detect_inline
		);
	}

	public function resolve_asset_file_path( string $assets_real, string $asset_id ): string {
		$parts     = explode( '/', $asset_id );
		$file_name = array_pop( $parts );
		$dir       = $assets_real;
		foreach ( $parts as $segment ) {
			$dir = $this->policy->resolve_existing_subdir( $dir, $segment );
		}
		$candidate = $dir . DIRECTORY_SEPARATOR . $file_name;
		clearstatcache( true, $candidate );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $candidate ) );
		if ( ! is_array( $stat ) || 0100000 !== ( (int) $stat['mode'] & 0170000 ) || 1 !== (int) $stat['nlink'] ) {
			throw new BrandVerificationException( 'integrity_failed', 'Requested asset file is missing, linked, or not a regular file.' );
		}
		$real = realpath( $candidate );
		if ( false === $real || ! StoragePathPolicy::is_strict_descendant( $real, $assets_real ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Resolved asset path escapes the release directory.' );
		}
		return $real;
	}

	private function verify_stored_lockups( string $release_real, VerifiedManifest $manifest, TrustProfile $profile ): VerifiedProductLockups {
		$frame_bytes = PrivateFileOps::read_bounded_regular_file(
			$release_real . DIRECTORY_SEPARATOR . self::LOCKUPS_FILE,
			ProductLockupLimits::MAX_FRAME_BYTES
		);
		return $this->lockup_verifier->verify_frame( $frame_bytes, $manifest, $profile );
	}

	/**
	 * @param array<mixed> $meta
	 */
	private function assert_meta_lockup_matches( array $meta, ?VerifiedProductLockups $lockups ): void {
		if ( null === $lockups ) {
			if ( array_key_exists( 'lockup_frame_sha256', $meta ) ) {
				throw new BrandVerificationException( 'integrity_failed', 'Unpaired release metadata declares an unexpected lockup digest.' );
			}
			return;
		}
		$stored_digest = $meta['lockup_frame_sha256'] ?? null;
		if ( ! is_string( $stored_digest ) || ! hash_equals( $lockups->frame_sha256, $stored_digest ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Release metadata lockup digest does not match verified companion.' );
		}
	}

	/**
	 * @return array<mixed>
	 */
	private function read_release_meta( string $release_real ): array {
		$raw = PrivateFileOps::read_bounded_regular_file( $release_real . DIRECTORY_SEPARATOR . self::RELEASE_META_FILE, self::MAX_META_BYTES );
		try {
			$meta = json_decode( $raw, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'integrity_failed', 'Release metadata file is malformed.' );
		}
		if ( ! is_array( $meta ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Release metadata must decode to an object.' );
		}
		return $meta;
	}

	/**
	 * @return list<string>
	 */
	private function collect_relative_asset_files( string $dir, string $prefix ): array {
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $dir ) );
		if ( ! is_array( $entries ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Could not inspect staged asset directory.' );
		}
		$files = array();
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $name ) {
			$full = $dir . DIRECTORY_SEPARATOR . $name;
			$rel  = '' === $prefix ? $name : $prefix . '/' . $name;
			clearstatcache( true, $full );
			$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $full ) );
			if ( ! is_array( $stat ) ) {
				throw new BrandVerificationException( 'integrity_failed', 'Could not inspect staged asset entry.' );
			}
			$type = (int) $stat['mode'] & 0170000;
			if ( 0040000 === $type ) {
				$files = array_merge( $files, $this->collect_relative_asset_files( $full, $rel ) );
				continue;
			}
			if ( 0100000 !== $type || 1 !== (int) $stat['nlink'] ) {
				throw new BrandVerificationException( 'integrity_failed', 'Staged asset tree contains a link or non-regular file.' );
			}
			$files[] = $rel;
		}
		return $files;
	}

	private static function find_asset_record( VerifiedManifest $manifest, string $asset_id ): AssetRecord {
		foreach ( $manifest->assets() as $asset ) {
			if ( $asset->id === $asset_id ) {
				return $asset;
			}
		}
		throw new BrandVerificationException( 'integrity_failed', 'Requested asset ID is not present in the verified release manifest.' );
	}
}
