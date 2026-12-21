<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SiteAssetStore {

	public const DEFAULT_LOCK_TTL = 60;
	public const DEFAULT_PIN_TTL  = 86400;

	private readonly \Closure $clock;
	private readonly BundleVerifier $bundle_verifier;

	/**
	 * @param (\Closure(): int)|null $clock
	 */
	public function __construct(
		private readonly int $site_id,
		private readonly DatabaseReleases|ReleaseRepository $repository,
		private readonly SiteStateStore $state_store,
		private readonly SiteLock $lock,
		private readonly OfflineImporter $importer,
		?\Closure $clock = null,
		private readonly int $lock_ttl = self::DEFAULT_LOCK_TTL,
		?BundleVerifier $bundle_verifier = null
	) {
		if ( $site_id < 1 ) {
			throw new BrandVerificationException( 'invalid_destination', 'Site identifier must be a positive integer.' );
		}
		$this->clock           = $clock ?? static fn (): int => time();
		$this->bundle_verifier = $bundle_verifier ?? BundleVerifier::create();
	}

	public static function for_current_site( ?string $base_dir = null ): self {
		if ( ! function_exists( 'get_current_blog_id' ) ) {
			throw new BrandVerificationException( 'site_mismatch', 'Active WordPress site context is unavailable.' );
		}
		$site_id = (int) get_current_blog_id();
		if ( null === $base_dir && ! UserLabelFiles::packaged() && function_exists( 'apply_filters' ) ) {
			$offline  = apply_filters( 'hypertyr_offline_artwork_dir', null, $site_id );
			$base_dir = is_string( $offline ) ? $offline : null;
		}
		$verifier = PackVerifier::create();
		$lockups  = ProductLockupVerifier::create();
		return new self(
			$site_id,
			null !== $base_dir && ! UserLabelFiles::packaged()
				? new ReleaseRepository( $site_id, $base_dir, $verifier, new StagingWriter(), new StoragePathPolicy(), $lockups )
				: new DatabaseReleases( $site_id, $verifier, $lockups ),
			new WordPressStateStore(),
			new WordPressSiteLock(),
			new OfflineImporter( $verifier, new StagingWriter() ),
			null,
			self::DEFAULT_LOCK_TTL,
			new BundleVerifier( $verifier, $lockups )
		);
	}

	public static function try_for_current_site( ?string $base_dir = null ): ?self {
		try {
			$store = self::for_current_site( $base_dir );
			if ( $store->repository instanceof ReleaseRepository ) {
				$store->repository->assert_storage_available();
			}
			return $store;
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	public function state(): SiteBrandState {
		return $this->state_store->read_snapshot( $this->site_id )->state;
	}

	public function activate_file( string $pack_path, TrustProfile $profile ): ActivationResult {
		SiteSerialPolicy::assert_primary_only_allowed( $profile );
		return $this->activate_verified_pack( $this->importer->verify_file( $pack_path, $profile ), $profile );
	}

	public function activate_bytes( string $pack_bytes, TrustProfile $profile ): ActivationResult {
		SiteSerialPolicy::assert_primary_only_allowed( $profile );
		return $this->activate_verified_pack( $this->importer->verify_bytes( $pack_bytes, $profile ), $profile );
	}

	public function activate_header_and_payload( string $header_bytes, string $payload_bytes, TrustProfile $profile ): ActivationResult {
		SiteSerialPolicy::assert_primary_only_allowed( $profile );
		return $this->activate_bytes( $header_bytes . $payload_bytes, $profile );
	}

	public function activate_bundle_file( string $bundle_path, TrustProfile $profile ): ActivationResult {
		$bundle = $this->bundle_verifier->verify_bundle_file( $bundle_path, $profile );
		return $this->activate_verified_pack( $bundle->pack, $profile, $bundle->lockups );
	}

	public function activate_bundle_bytes( string $bundle_bytes, TrustProfile $profile ): ActivationResult {
		$bundle = $this->bundle_verifier->verify_bundle_bytes( $bundle_bytes, $profile );
		return $this->activate_verified_pack( $bundle->pack, $profile, $bundle->lockups );
	}

	public function activate_connected( ConnectedBundleParts $parts, TrustProfile $profile, ?ArtworkDownload $download = null ): ActivationResult {
		$bundle = $this->bundle_verifier->verify_connected( $parts, $profile );
		return $this->activate_verified_pack( $bundle->pack, $profile, $bundle->lockups, $download );
	}

	public function rollback( TrustProfile $profile ): ActivationResult {
		return $this->with_site_lock(
			function ( string $token ) use ( $profile ): ActivationResult {
				$now      = ( $this->clock )();
				$snapshot = $this->state_store->read_snapshot( $this->site_id );
				if ( $this->repository instanceof ReleaseRepository ) {
					$this->repository->sweep_abandoned_staging();
				}
				if ( null === $snapshot->state->previous ) {
					throw new BrandVerificationException( 'rollback_unavailable', 'No verified previous asset set is available for rollback.' );
				}
				$this->repository->verify_release( $snapshot->state->previous, $profile, true );
				$next_state = $snapshot->state->without_expired_pins( $now )->with_rollback();
				$this->commit_and_prune( $snapshot, $next_state, $token );
				return new ActivationResult( $snapshot->state->previous, null, $next_state->highest_accepted_serial, false );
			}
		);
	}

	public function pin_active( string $owner, TrustProfile $profile, int $ttl_seconds = self::DEFAULT_PIN_TTL ): VersionPin {
		return $this->with_site_lock(
			function ( string $token ) use ( $owner, $profile, $ttl_seconds ): VersionPin {
				$now      = ( $this->clock )();
				$snapshot = $this->state_store->read_snapshot( $this->site_id );
				if ( null === $snapshot->state->active ) {
					throw new BrandVerificationException( 'not_activated', 'No verified brand asset set is currently active for this site.' );
				}
				$this->repository->verify_release( $snapshot->state->active, $profile, true );
				$pin        = VersionPin::create( $snapshot->state->active, $owner, $now )->with_ttl( $ttl_seconds );
				$next_state = $snapshot->state->without_expired_pins( $now )->with_pin( $pin );
				$this->assert_lock_held( $token );
				$this->state_store->commit_under_lock( $snapshot, $next_state, $token );
				return $pin;
			}
		);
	}

	public function pin_for_render( TrustProfile $profile ): VersionPin {
		$state  = $this->state();
		$active = $state->active;
		if ( null === $active || ! $profile->requires_product_lockups() ) {
			throw new BrandVerificationException( 'not_activated', 'A paired artwork release is required for rendering.' );
		}
		// Verify only signed headers here because read_verified_bound_asset checks each raster before use.
		$this->repository->verify_release( $active, $profile, false );
		$pin = $state->render_pin_for( $active );
		if ( null !== $pin ) {
			return $pin;
		}
		return $this->with_site_lock( fn ( string $token ): VersionPin => $this->pin_render_under_lock( $active, $token ) );
	}

	private function pin_render_under_lock( ReleasePointer $active, string $token ): VersionPin {
		$snapshot = $this->state_store->read_snapshot( $this->site_id );
		if ( $snapshot->state->active?->release_id !== $active->release_id ) {
			throw new BrandVerificationException( 'state_changed', 'The artwork release changed before rendering.' );
		}
		$existing = $snapshot->state->render_pin_for( $active );
		if ( null !== $existing ) {
			return $existing;
		}
		$now  = ( $this->clock )();
		$pin  = VersionPin::create( $active, SiteBrandState::RENDER_OWNER, $now );
		$next = $snapshot->state->without_expired_pins( $now )->with_pin( $pin );
		$this->assert_lock_held( $token );
		$this->state_store->commit_under_lock( $snapshot, $next, $token );
		return $pin;
	}

	public function require_render_pin( string $pin_id ): VersionPin {
		$pin = $this->require_live_pin( $pin_id );
		if ( SiteBrandState::RENDER_OWNER !== $pin->owner ) {
			throw new BrandVerificationException( 'pin_not_found', 'The pin does not belong to an artwork render.' );
		}
		return $pin;
	}

	public function release_pin( string $pin_id ): bool {
		return $this->with_site_lock(
			function ( string $token ) use ( $pin_id ): bool {
				$now        = ( $this->clock )();
				$snapshot   = $this->state_store->read_snapshot( $this->site_id );
				$existed    = null !== $snapshot->state->pin( $pin_id );
				$next_state = $snapshot->state->without_pin( $pin_id )->without_expired_pins( $now );
				if ( ! $existed && count( $next_state->pins() ) === count( $snapshot->state->pins() ) ) {
					return false;
				}
				$this->commit_and_prune( $snapshot, $next_state, $token );
				return $existed;
			}
		);
	}

	public function read_active_asset( string $asset_id, TrustProfile $profile ): ResolvedAsset {
		return $this->repository->read_verified_bound_asset( $this->require_active_pointer(), $asset_id, $profile );
	}

	public function read_pinned_asset( string $pin_id, string $asset_id, TrustProfile $profile ): ResolvedAsset {
		return $this->repository->read_verified_bound_asset( $this->require_live_pin( $pin_id ), $asset_id, $profile );
	}

	public function read_active_product_lockups( TrustProfile $profile ): ResolvedProductLockups {
		return $this->repository->read_verified_bound_lockups( $this->require_active_pointer(), $profile );
	}

	public function read_pinned_product_lockups( string $pin_id, TrustProfile $profile ): ResolvedProductLockups {
		return $this->repository->read_verified_bound_lockups( $this->require_live_pin( $pin_id ), $profile );
	}

	public function clean_ephemeral_on_uninstall(): void {
		$this->with_site_lock(
			function ( string $token ): void {
				if ( $this->repository instanceof ReleaseRepository ) {
					$this->repository->sweep_abandoned_staging();
				}
				try {
					$snapshot = $this->state_store->read_snapshot( $this->site_id );
				} catch ( BrandVerificationException ) {
					return;
				}
				$next_state = $snapshot->state->without_all_pins();
				if ( array() !== $snapshot->state->pins() ) {
					$this->assert_lock_held( $token );
					$this->state_store->commit_under_lock( $snapshot, $next_state, $token );
				}
				$this->prune_and_cleanup_if_held( $next_state, $token );
			}
		);
	}

	public function purge_site(): void {
		$this->with_site_lock(
			function ( string $token ): void {
				$this->assert_lock_held( $token );
				$this->state_store->delete_under_lock( $this->site_id, $token );
				$this->assert_lock_held( $token );
				$this->repository->purge_site_directory();
			}
		);
	}

	private function activate_verified_pack( VerifiedPack $pack, TrustProfile $profile, ?VerifiedProductLockups $lockups = null, ?ArtworkDownload $download = null ): ActivationResult {
		$profile->assert_matches_manifest( $pack->manifest );
		$verified = null === $lockups ? $pack : new VerifiedBundle( $pack, $lockups );
		return $this->with_site_lock(
			function ( string $token ) use ( $verified, $download ): ActivationResult {
				$download?->assert_current();
				$snapshot = $this->state_store->read_snapshot( $this->site_id );
				$this->assert_lock_held( $token );
				if ( $this->repository instanceof ReleaseRepository ) {
					$this->repository->sweep_abandoned_staging();
				}
				$idempotent = SiteSerialPolicy::evaluate_verified( $snapshot->state, $verified );
				if ( null !== $idempotent ) {
					$this->stage_release_under_lock( $verified, $idempotent, $token, $download );
					return new ActivationResult( $idempotent, $snapshot->state->previous, $snapshot->state->highest_accepted_serial, true );
				}
				return $this->commit_new_release( $snapshot, $verified, $token, $download );
			}
		);
	}

	private function commit_new_release( StateSnapshot $snapshot, VerifiedPack|VerifiedBundle $verified, string $token, ?ArtworkDownload $download ): ActivationResult {
		$now          = ( $this->clock )();
		$next_pointer = SiteSerialPolicy::pointer_for_verified( $verified, $now );
		try {
			$published_new = $this->stage_release_under_lock( $verified, $next_pointer, $token, $download );
		} catch ( \Throwable $error ) {
			// A failed first install can leave rows before the owner option is set.
			if ( $this->repository instanceof DatabaseReleases ) {
				$this->prune_if_held( $snapshot->state, $token );
			}
			throw $error;
		}
		try {
			$next_state = $snapshot->state->without_expired_pins( $now )->with_activation( $next_pointer );
			$this->commit_activation( $snapshot, $next_state, $token, $download );
		} catch ( \Throwable $error ) {
			if ( $published_new && $this->lock->is_held_by( $this->site_id, $token ) && ! in_array( $next_pointer->release_id, $snapshot->state->referenced_release_ids( $now ), true ) ) {
				$this->repository->remove_owned_release( $next_pointer->release_id );
			}
			throw $error;
		}
		$this->prune_if_held( $next_state, $token );
		return new ActivationResult( $next_pointer, $next_state->previous, $next_state->highest_accepted_serial, false );
	}

	private function commit_activation( StateSnapshot $snapshot, SiteBrandState $next_state, string $token, ?ArtworkDownload $download ): void {
		$this->assert_lock_held( $token );
		if ( null === $download ) {
			$this->state_store->commit_under_lock( $snapshot, $next_state, $token );
		} elseif ( $this->state_store instanceof WordPressStateStore ) {
			$this->state_store->commit_download_under_lock( $snapshot, $next_state, $token, $download );
		} else {
			throw new BrandVerificationException( 'consent_unavailable', 'The store cannot verify consent at activation.' );
		}
	}

	private function stage_release_under_lock( VerifiedPack|VerifiedBundle $verified, ReleasePointer $pointer, string $token, ?ArtworkDownload $download ): bool {
		$pack    = $verified instanceof VerifiedBundle ? $verified->pack : $verified;
		$lockups = $verified instanceof VerifiedBundle ? $verified->lockups : null;
		try {
			$assert_lock = function () use ( $token, $download ): void {
				$this->assert_lock_held( $token );
				$download?->assert_current();
			};
			$assert_lock();
			return $this->repository->stage_and_publish( $pack, $pointer, $lockups, $assert_lock );
		} catch ( BrandVerificationException $error ) {
			if ( ! $this->lock->is_held_by( $this->site_id, $token ) ) {
				throw new BrandVerificationException( 'lock_contention', 'Site brand lock expired or was superseded during staging.' );
			}
			throw $error;
		}
	}

	private function commit_and_prune( StateSnapshot $snapshot, SiteBrandState $next_state, string $token ): void {
		$this->assert_lock_held( $token );
		$this->state_store->commit_under_lock( $snapshot, $next_state, $token );
		$this->prune_if_held( $next_state, $token );
	}

	private function prune_if_held( SiteBrandState $next_state, string $token ): void {
		if ( $this->lock->is_held_by( $this->site_id, $token ) ) {
			$this->repository->prune_unreferenced_releases( $next_state->referenced_release_ids( ( $this->clock )() ) );
		}
	}

	private function prune_and_cleanup_if_held( SiteBrandState $next_state, string $token ): void {
		if ( ! $this->lock->is_held_by( $this->site_id, $token ) ) {
			return;
		}
		$this->repository->prune_unreferenced_releases( $next_state->referenced_release_ids( ( $this->clock )() ) );
		if ( null === $next_state->active && null === $next_state->previous ) {
			if ( $this->repository instanceof ReleaseRepository ) {
				$this->repository->cleanup_empty_site_directory();
			}
		}
	}

	private function require_active_pointer(): ReleasePointer {
		$active = $this->state_store->read_snapshot( $this->site_id )->state->active;
		if ( null === $active ) {
			throw new BrandVerificationException( 'not_activated', 'No verified brand asset set is currently active for this site.' );
		}
		return $active;
	}

	private function require_live_pin( string $pin_id ): VersionPin {
		$pin = $this->state_store->read_snapshot( $this->site_id )->state->pin( $pin_id );
		if ( null === $pin || $pin->is_expired( ( $this->clock )() ) ) {
			throw new BrandVerificationException( 'pin_not_found', 'Pinned brand asset version is missing or expired for this site.' );
		}
		return $pin;
	}

	private function assert_lock_held( string $token ): void {
		if ( ! $this->lock->is_held_by( $this->site_id, $token ) ) {
			throw new BrandVerificationException( 'lock_contention', 'Site brand lock expired or was superseded before commit.' );
		}
	}

	/**
	 * @template T
	 * @param \Closure(string): T $action
	 * @return T
	 */
	private function with_site_lock( \Closure $action ): mixed {
		$token = $this->lock->acquire( $this->site_id, $this->lock_ttl );
		if ( null === $token ) {
			throw new BrandVerificationException( 'lock_contention', 'Another brand asset operation is currently active for this site.' );
		}
		try {
			if ( $this->repository instanceof ReleaseRepository ) {
				$this->repository->assert_storage_available();
			}
			return $action( $token );
		} finally {
			$this->lock->release( $this->site_id, $token );
		}
	}
}
