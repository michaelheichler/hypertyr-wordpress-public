<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ReleaseRepository {

	public const STAGE_NAME_PATTERN = '/\Ahypertyr-stage-[0-9a-f]{16}\z/';
	public const OWNER_MARKER_FILE  = '.hypertyr-site-owner.json';
	private const BACKUP_PREFIX     = '.hypertyr-repair-';

	private readonly ReleaseVerifier $release_verifier;
	private readonly ReleaseStager $stager;
	private readonly SiteStorageOwner $owner;

	public function __construct(
		private readonly int $site_id,
		private readonly string $base_dir,
		PackVerifier $verifier,
		StageWriter $staging_writer = new StagingWriter(),
		private readonly StoragePathPolicy $policy = new StoragePathPolicy(),
		?ProductLockupVerifier $lockup_verifier = null,
		?string $installation_key = null
	) {
		if ( $site_id < 1 ) {
			throw new BrandVerificationException( 'invalid_destination', 'Site identifier must be a positive integer.' );
		}
		$this->owner            = new SiteStorageOwner( $site_id, $installation_key );
		$this->release_verifier = new ReleaseVerifier( $site_id, $verifier, $policy, $lockup_verifier );
		$this->stager           = new ReleaseStager( $site_id, $staging_writer, $policy, $this->release_verifier );
	}

	public function site_root(): string {
		return $this->policy->site_root_path( $this->base_dir, $this->site_id );
	}

	/** @param (\Closure(): void)|null $assert_lock */
	public function stage_and_publish( VerifiedPack $pack, ReleasePointer $pointer, ?VerifiedProductLockups $lockups = null, ?\Closure $assert_lock = null ): bool {
		$verified = null === $lockups ? $pack : new VerifiedBundle( $pack, $lockups );
		$expected = SiteSerialPolicy::pointer_for_verified( $verified, $pointer->activated_at );
		if ( $expected->to_array() !== $pointer->to_array() ) {
			throw new BrandVerificationException( 'integrity_failed', 'Verified release does not match the stored release pointer.' );
		}
		$layout       = new ReleaseLayout( $pack->manifest, null !== $lockups );
		$dirs         = $this->prepare_site_directories();
		$release_path = $dirs['releases'] . DIRECTORY_SEPARATOR . $pointer->release_id;
		if ( $this->try_reuse_existing_release( $release_path, $pack->manifest, $lockups ) ) {
			$this->remove_repair_backups( $pointer, $layout, $assert_lock );
			return false;
		}
		$assert_lock?->__invoke();
		$stage_dir = $dirs['staging'] . DIRECTORY_SEPARATOR . 'hypertyr-stage-' . bin2hex( random_bytes( 8 ) );
		try {
			$stage_real = $this->stager->write_staged_release( $stage_dir, $verified, $pointer );
			$this->assert_publish_directories( $dirs );
			$this->policy->resolve_existing_subdir( $dirs['staging'], basename( $stage_real ) );
			$this->policy->resolve_existing_subdir( $stage_real, 'assets' );
			$layout->assert_no_foreign_entries( $stage_real );
			$this->publish_staged_release( $stage_real, $release_path, $layout, $assert_lock );
			$this->remove_repair_backups( $pointer, $layout, $assert_lock );
			return true;
		} catch ( \Throwable $error ) {
			$this->assert_publish_directories( $dirs );
			PrivateFileOps::remove_tree_within( $stage_dir, $dirs['staging'] );
			throw $error;
		}
	}

	/** @param (\Closure(): void)|null $assert_lock */
	private function publish_staged_release( string $stage, string $release, ReleaseLayout $layout, ?\Closure $assert_lock ): void {
		clearstatcache( true );
		$backup = null;
		if ( file_exists( $release ) || is_link( $release ) ) {
			$this->policy->resolve_existing_subdir( dirname( $release ), basename( $release ) );
			if ( ! $this->release_verifier->is_owned_release_dir( $release, basename( $release ) ) ) {
				throw new BrandVerificationException( 'invalid_destination', 'Release ownership changed during staging.' );
			}
			$layout->assert_no_foreign_entries( $release );
			// Keep the backup outside staging because a failed restore must survive the next sweep.
			$backup = dirname( $release ) . DIRECTORY_SEPARATOR . self::BACKUP_PREFIX . bin2hex( random_bytes( 8 ) );
		}
		$assert_lock?->__invoke();
		if ( null !== $backup && ! self::move_directory( $release, $backup ) ) {
			throw new BrandVerificationException( 'write_failed', 'Could not preserve the damaged release before repair.' );
		}
		if ( ! self::move_directory( $stage, $release ) ) {
			if ( null !== $backup && ! self::move_directory( $backup, $release ) ) {
				throw new BrandVerificationException( 'write_failed', 'Could not restore the damaged release after publication failed.' );
			}
			throw new BrandVerificationException( 'write_failed', 'Could not publish staged brand release atomically.' );
		}
		if ( null !== $backup ) {
			PrivateFileOps::remove_tree_within( $backup, dirname( $release ) );
		}
	}

	private static function move_directory( string $source, string $destination ): bool {
		return StagingWriter::run_quiet( static fn (): bool => rename( $source, $destination ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
	}

	/** @param array{site: string, staging: string, releases: string} $dirs */
	private function assert_publish_directories( array $dirs ): void {
		if ( $this->existing_site_real() !== $dirs['site']
			|| $this->policy->resolve_existing_subdir( $dirs['site'], 'staging' ) !== $dirs['staging']
			|| $this->policy->resolve_existing_subdir( $dirs['site'], 'releases' ) !== $dirs['releases'] ) {
			throw new BrandVerificationException( 'invalid_destination', 'Private storage changed during staging.' );
		}
	}

	public function verify_release( ReleasePointer $pointer, TrustProfile $profile, bool $verify_all_files = true ): VerifiedManifest {
		self::assert_binding_meets_profile( $pointer->lockup_frame_sha256, $profile );
		$release_real = $this->resolve_release_dir( $pointer->release_id );
		$headers      = $this->release_verifier->verify_release_headers( $release_real, $profile, null !== $pointer->lockup_frame_sha256 );
		$this->assert_pointer_matches_headers( $pointer, $headers['manifest'], $headers['lockups'] );
		if ( $verify_all_files ) {
			$assets_real = $this->policy->resolve_existing_subdir( $release_real, 'assets' );
			$this->release_verifier->verify_complete_assets_tree( $assets_real, $headers['manifest'] );
		}
		return $headers['manifest'];
	}

	public function read_verified_asset( string $release_id, string $asset_id, TrustProfile $profile ): ResolvedAsset {
		$release_real = $this->resolve_release_dir( $release_id );
		return $this->release_verifier->read_verified_asset( $release_real, $asset_id, $profile );
	}

	public function read_verified_bound_asset( ReleasePointer|VersionPin $binding, string $asset_id, TrustProfile $profile ): ResolvedAsset {
		self::assert_binding_meets_profile( $binding->lockup_frame_sha256, $profile );
		$release_real = $this->resolve_release_dir( $binding->release_id );
		$headers      = $this->release_verifier->verify_release_headers( $release_real, $profile, null !== $binding->lockup_frame_sha256 );
		self::assert_binding_matches_headers( $binding, $headers['manifest'], $headers['lockups'] );
		return $this->release_verifier->read_verified_asset_for_manifest( $release_real, $headers['manifest'], $asset_id );
	}

	public function read_verified_product_lockups( string $release_id, TrustProfile $profile ): ResolvedProductLockups {
		$release_real = $this->resolve_release_dir( $release_id );
		return $this->release_verifier->read_verified_product_lockups( $release_real, $profile );
	}

	public function read_verified_bound_lockups( ReleasePointer|VersionPin $binding, TrustProfile $profile ): ResolvedProductLockups {
		if ( null === $binding->lockup_frame_sha256 ) {
			throw new BrandVerificationException( 'integrity_failed', 'Brand release binding does not include a product lockup companion.' );
		}
		$resolved = $this->read_verified_product_lockups( $binding->release_id, $profile );
		if ( $resolved->serial !== $binding->serial
			|| ! hash_equals( $binding->manifest_sha256, $resolved->manifest_sha256 )
			|| ! hash_equals( $binding->lockup_frame_sha256, $resolved->lockup_frame_sha256 ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Resolved product lockup companion does not match release binding.' );
		}
		return $resolved;
	}

	public function sweep_abandoned_staging(): void {
		$staging_real = $this->existing_site_subdir( 'staging' );
		if ( null === $staging_real ) {
			return;
		}
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $staging_real ) );
		if ( ! is_array( $entries ) ) {
			return;
		}
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			if ( 1 === preg_match( self::STAGE_NAME_PATTERN, $entry ) ) {
				PrivateFileOps::remove_tree_within( $staging_real . DIRECTORY_SEPARATOR . $entry, $staging_real );
			}
		}
	}

	/**
	 * @param list<string> $keep_release_ids
	 */
	public function prune_unreferenced_releases( array $keep_release_ids ): int {
		$releases_real = $this->existing_site_subdir( 'releases' );
		if ( null === $releases_real ) {
			return 0;
		}
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $releases_real ) );
		if ( ! is_array( $entries ) ) {
			return 0;
		}
		$removed = 0;
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			$candidate = $releases_real . DIRECTORY_SEPARATOR . $entry;
			if ( in_array( $entry, $keep_release_ids, true ) || ! $this->can_remove_release( $releases_real, $entry ) ) {
				continue;
			}
			PrivateFileOps::remove_tree_within( $candidate, $releases_real );
			++$removed;
		}
		return $removed;
	}

	public function remove_owned_release( string $release_id ): void {
		$releases_real = $this->existing_site_subdir( 'releases' );
		if ( null === $releases_real ) {
			return;
		}
		$candidate = $releases_real . DIRECTORY_SEPARATOR . $release_id;
		if ( $this->can_remove_release( $releases_real, $release_id ) ) {
			PrivateFileOps::remove_tree_within( $candidate, $releases_real );
		}
	}

	private function can_remove_release( string $releases, string $release_id ): bool {
		if ( 1 !== preg_match( ReleasePointer::RELEASE_ID_PATTERN, $release_id ) ) {
			return false;
		}
		try {
			$release = $this->policy->resolve_existing_subdir( $releases, $release_id );
			if ( ! $this->release_verifier->is_owned_release_dir( $release, $release_id ) ) {
				return false;
			}
			ReleaseLayout::for_cleanup( $release, $release_id )->assert_no_foreign_entries( $release );
			return true;
		} catch ( BrandVerificationException ) {
			return false;
		}
	}

	public function purge_site_directory(): void {
		$this->sweep_abandoned_staging();
		$this->remove_repair_backups( null, null, null );
		$this->prune_unreferenced_releases( array() );
		$this->remove_owned_empty_structure();
	}

	/** @param (\Closure(): void)|null $assert_lock */
	private function remove_repair_backups( ?ReleasePointer $restored, ?ReleaseLayout $layout, ?\Closure $assert_lock ): void {
		$releases = $this->existing_site_subdir( 'releases' );
		if ( null === $releases ) {
			return;
		}
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $releases ) );
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( ! str_starts_with( $entry, self::BACKUP_PREFIX ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', substr( $entry, strlen( self::BACKUP_PREFIX ) ) ) ) {
				continue;
			}
			try {
				$backup = $this->policy->resolve_existing_subdir( $releases, $entry );
				$id     = $this->release_verifier->owned_backup_id( $backup, $restored );
				if ( null === $id ) {
					continue;
				}
				( $layout ?? ReleaseLayout::for_cleanup( $backup, $id ) )->assert_no_foreign_entries( $backup );
			} catch ( BrandVerificationException ) {
				continue;
			}
			$assert_lock?->__invoke();
			PrivateFileOps::remove_tree_within( $backup, $releases );
		}
	}

	public function cleanup_empty_site_directory(): void {
		$releases_real = $this->existing_site_subdir( 'releases' );
		if ( null !== $releases_real ) {
			$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $releases_real ) );
			if ( is_array( $entries ) && array( '.', '..' ) !== $entries ) {
				return;
			}
		}
		$this->remove_owned_empty_structure();
	}

	/**
	 * @return array{site: string, staging: string, releases: string}
	 */
	private function prepare_site_directories(): array {
		$site_real = $this->policy->ensure_private_dir( $this->site_root(), false );
		$this->owner->claim_empty_directory( $site_real );
		$this->policy->ensure_private_dir( $site_real );
		$staging_real  = $this->policy->ensure_private_dir( $site_real . DIRECTORY_SEPARATOR . 'staging' );
		$releases_real = $this->policy->ensure_private_dir( $site_real . DIRECTORY_SEPARATOR . 'releases' );
		return array(
			'site'     => $site_real,
			'staging'  => $staging_real,
			'releases' => $releases_real,
		);
	}

	private function try_reuse_existing_release( string $release_path, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups ): bool {
		clearstatcache( true, $release_path );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $release_path ) );
		if ( ! is_array( $stat ) ) {
			return false;
		}
		if ( 0040000 !== ( (int) $stat['mode'] & 0170000 ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Existing release path is a symlink or non-directory.' );
		}
		( new ReleaseLayout( $manifest, null !== $lockups ) )->assert_no_foreign_entries( $release_path );
		try {
			$this->stager->verify_existing_release( $release_path, $manifest, $lockups );
			return true;
		} catch ( BrandVerificationException ) {
			if ( $this->release_verifier->is_owned_release_dir( $release_path, basename( $release_path ) ) ) {
				return false;
			}
			throw new BrandVerificationException( 'invalid_destination', 'Existing release directory does not belong to this site.' );
		}
	}

	private function assert_pointer_matches_headers( ReleasePointer $pointer, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups ): void {
		self::assert_binding_matches_headers( $pointer, $manifest, $lockups );
		if ( ! hash_equals( $pointer->pack_sha256, $manifest->pack_sha256 ) || $manifest->pack_length !== $pointer->pack_length ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored release manifest does not match pointer metadata.' );
		}
	}

	private static function assert_binding_matches_headers( ReleasePointer|VersionPin $binding, VerifiedManifest $manifest, ?VerifiedProductLockups $lockups ): void {
		if ( $manifest->serial !== $binding->serial
			|| ! hash_equals( $binding->manifest_sha256, $manifest->manifest_sha256 )
			|| ! SiteSerialPolicy::lockup_digests_match( $binding->lockup_frame_sha256, $lockups?->frame_sha256 ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored release headers do not match bound release digest.' );
		}
	}

	private static function assert_binding_meets_profile( ?string $lockup_frame_sha256, TrustProfile $profile ): void {
		if ( $profile->requires_product_lockups() && null === $lockup_frame_sha256 ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored release lacks the required product lockup companion.' );
		}
	}

	private function resolve_release_dir( string $release_id ): string {
		if ( 1 !== preg_match( ReleasePointer::RELEASE_ID_PATTERN, $release_id ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Release identifier format is invalid.' );
		}
		$releases_real = $this->existing_site_subdir( 'releases' );
		if ( null === $releases_real ) {
			throw new BrandVerificationException( 'integrity_failed', 'Site releases directory does not exist.' );
		}
		return $this->policy->resolve_existing_subdir( $releases_real, $release_id );
	}

	private function existing_site_subdir( string $name ): ?string {
		$site_real = $this->existing_site_real();
		if ( null === $site_real ) {
			return null;
		}
		$sub = $site_real . DIRECTORY_SEPARATOR . $name;
		clearstatcache( true, $sub );
		if ( ! is_array( StagingWriter::run_quiet( static fn (): array|false => lstat( $sub ) ) ) ) {
			return null;
		}
		return $this->policy->resolve_existing_subdir( $site_real, $name );
	}

	public function assert_storage_available(): void {
		$this->existing_site_real();
	}

	private function existing_site_real(): ?string {
		$site_root = $this->site_root();
		clearstatcache( true, $site_root );
		$site_stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $site_root ) );
		if ( ! is_array( $site_stat ) ) {
			return null;
		}
		$base_real = realpath( dirname( $site_root ) );
		if ( false === $base_real ) {
			throw new BrandVerificationException( 'invalid_destination', 'Private storage base cannot be resolved.' );
		}
		$site_real = $this->policy->resolve_existing_subdir( $base_real, basename( $site_root ) );
		if ( $this->owner->is_empty( $site_real ) ) {
			return null;
		}
		$this->owner->assert_owned( $site_real );
		return $site_real;
	}

	private function remove_owned_empty_structure(): void {
		$base_normalized = $this->policy->validate_base_dir( $this->base_dir );
		$site_real       = $this->existing_site_real();
		if ( null === $site_real ) {
			return;
		}
		PrivateFileOps::remove_dir_if_empty( $site_real . DIRECTORY_SEPARATOR . 'staging', $site_real );
		PrivateFileOps::remove_dir_if_empty( $site_real . DIRECTORY_SEPARATOR . 'releases', $site_real );
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $site_real ) );
		if ( ! is_array( $entries ) || array() !== array_diff( $entries, array( '.', '..', self::OWNER_MARKER_FILE ) ) ) {
			return;
		}
		$this->owner->assert_owned( $site_real );
		$marker = $site_real . DIRECTORY_SEPARATOR . self::OWNER_MARKER_FILE;
		if ( is_file( $marker ) && ! is_link( $marker ) ) {
			PrivateFileOps::remove_tree_within( $marker, $site_real );
		}
		PrivateFileOps::remove_dir_if_empty( $site_real, $base_normalized );
	}
}
