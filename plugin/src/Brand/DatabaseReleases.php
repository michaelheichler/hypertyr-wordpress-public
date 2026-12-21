<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Connection\Connection;

/**
 * Immutable signed releases. The option pointer changes only after every row
 * has been read back. Visitors and editors never receive a storage location.
 */
final class DatabaseReleases {

	private const TABLE = 'hypertyr_artwork';
	private const OWNER = 'hypertyr_artwork_owner';

	public function __construct(
		private readonly int $site_id,
		private readonly PackVerifier $packs,
		private readonly ProductLockupVerifier $companions
	) {}

	private function table(): string {
		global $wpdb;
		WordPressSiteLock::assert_current_site( $this->site_id );
		return $wpdb->prefix . self::TABLE;
	}

	public static function exists(): bool {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- An interrupted first install can leave an unreferenced table.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private function install(): void {
		global $wpdb;
		if ( self::exists() ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = $this->table();
		dbDelta(
			"CREATE TABLE {$table} (
				release_id varbinary(96) NOT NULL,
				asset_id varbinary(128) NOT NULL,
				content mediumblob NOT NULL,
				PRIMARY KEY  (release_id,asset_id)
			) ENGINE=InnoDB;"
		);
		if ( '' !== $wpdb->last_error ) {
			throw new BrandVerificationException( 'write_failed', 'The artwork table could not be created.' );
		}
	}

	private function assert_owner(): void {
		WordPressSiteLock::assert_current_site( $this->site_id );
		$owner = get_option( self::OWNER );
		if ( ! is_array( $owner ) || ( $owner['site'] ?? null ) !== $this->site_id ||
			( $owner['home'] ?? null ) !== get_option( 'home' ) || empty( $owner['identity'] ) ) {
			throw new BrandVerificationException( 'site_mismatch', 'Reconnect this site to verify artwork ownership.' );
		}
		$connected = Connection::account()->site_id;
		if ( '' !== $connected && $owner['identity'] !== $connected ) {
			throw new BrandVerificationException( 'site_mismatch', 'The artwork belongs to a different connected site.' );
		}
	}

	private function bind_site(): void {
		$identity = Connection::account()->site_id;
		$home     = get_option( 'home' );
		if ( '' === $identity || ! is_string( $home ) || '' === $home || ! Connection::is_usable() ) {
			throw new BrandVerificationException( 'site_mismatch', 'Artwork requires a verified connection.' );
		}
		update_option(
			self::OWNER,
			array(
				'site'     => $this->site_id,
				'identity' => $identity,
				'home'     => $home,
			),
			false
		);
		$this->assert_owner();
	}

	private function load( string $release, string $asset, int $limit ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Read bounded bytes directly before signature or digest verification.
		$bytes = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT content FROM %i WHERE release_id = %s AND asset_id = %s AND OCTET_LENGTH(content) <= %d',
				$this->table(),
				$release,
				$asset,
				$limit
			)
		);
		if ( ! is_string( $bytes ) || '' === $bytes ) {
			throw new BrandVerificationException( 'integrity_failed', 'Missing or invalid artwork row.' );
		}
		return $bytes;
	}

	private function put( string $release, string $asset, string $bytes ): void {
		global $wpdb;
		// Use a binary SQL value. Image data must never undergo character set conversion.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Each bounded row is written under the site lock and checked on readback.
		$result = $wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (release_id, asset_id, content) VALUES (%s, %s, UNHEX(%s))',
				$this->table(),
				$release,
				$asset,
				bin2hex( $bytes )
			)
		);
		if ( false === $result || ! hash_equals( $bytes, $this->load( $release, $asset, strlen( $bytes ) ) ) ) {
			throw new BrandVerificationException( 'write_failed', 'The stored artwork differs from the verified release.' );
		}
	}

	public function stage_and_publish( VerifiedPack $pack, ReleasePointer $pointer, ?VerifiedProductLockups $lockups, \Closure $assert_lock ): bool {
		$assert_lock();
		$this->install();
		$manifest = $pack->manifest;
		$release  = $pointer->release_id;
		$header   = pack( 'N', strlen( $manifest->manifest_bytes ) ) . $manifest->manifest_bytes . $manifest->signature;
		$this->put( $release, ':header', $header );
		if ( null !== $lockups ) {
			$this->put( $release, ':companion', $lockups->frame_bytes() );
		}
		foreach ( $manifest->assets() as $index => $asset ) {
			if ( 0 === $index % 16 ) {
				$assert_lock();
			}
			$this->put( $release, $asset->id, $pack->files()[ $asset->id ] );
		}
		$assert_lock();
		$this->bind_site();
		return true;
	}

	/** @return array{VerifiedManifest, ?VerifiedProductLockups} */
	private function verified_headers( ReleasePointer|VersionPin $binding, TrustProfile $profile ): array {
		$this->assert_owner();
		$id       = $binding->release_id;
		$manifest = $this->packs->verify_header( $this->load( $id, ':header', PackLimits::MAX_HEADER_BYTES ), $profile );
		$pair     = null;
		if ( null !== $binding->lockup_frame_sha256 || $profile->requires_product_lockups() ) {
			$frame = $this->load( $id, ':companion', ProductLockupLimits::MAX_FRAME_BYTES );
			$pair  = $this->companions->verify_frame( $frame, $manifest, $profile );
		}
		$expected = ReleasePointer::build_release_id( $manifest, $pair?->frame_sha256 );
		if ( $expected !== $id || $manifest->serial !== $binding->serial ||
			! hash_equals( $manifest->manifest_sha256, $binding->manifest_sha256 ) ||
			! SiteSerialPolicy::lockup_digests_match( $binding->lockup_frame_sha256, $pair?->frame_sha256 ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'The artwork does not match the selected release.' );
		}
		return array( $manifest, $pair );
	}

	private function checked_bytes( string $release, AssetRecord $asset ): string {
		$bytes = $this->load( $release, $asset->id, $asset->length );
		if ( strlen( $bytes ) !== $asset->length || ! hash_equals( $asset->sha256, hash( 'sha256', $bytes ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Stored artwork failed its signed digest check.' );
		}
		return $bytes;
	}

	public function verify_release( ReleasePointer $pointer, TrustProfile $profile, bool $verify_all_files ): VerifiedManifest {
		[ $manifest ] = $this->verified_headers( $pointer, $profile );
		if ( $verify_all_files ) {
			foreach ( $manifest->assets() as $asset ) {
				$this->checked_bytes( $pointer->release_id, $asset );
			}
		}
		return $manifest;
	}

	public function read_verified_bound_asset( ReleasePointer|VersionPin $binding, string $id, TrustProfile $profile ): ResolvedAsset {
		AssetPathRules::assert_valid_id( $id );
		[ $manifest ] = $this->verified_headers( $binding, $profile );
		foreach ( $manifest->assets() as $asset ) {
			if ( $id === $asset->id ) {
				return new ResolvedAsset(
					$this->site_id,
					$binding->release_id,
					$manifest->serial,
					$manifest->manifest_sha256,
					$id,
					$asset->mime,
					$asset->sha256,
					'',
					$this->checked_bytes( $binding->release_id, $asset )
				);
			}
		}
		throw new BrandVerificationException( 'invalid_asset_path', 'The signed release does not contain this asset.' );
	}

	public function read_verified_bound_lockups( ReleasePointer|VersionPin $binding, TrustProfile $profile ): ResolvedProductLockups {
		[ $manifest, $pair ] = $this->verified_headers( $binding, $profile );
		if ( null === $pair ) {
			throw new BrandVerificationException( 'incomplete_pack', 'Missing signed artwork companion.' );
		}
		return new ResolvedProductLockups(
			$this->site_id,
			$binding->release_id,
			$manifest->serial,
			$manifest->manifest_sha256,
			$pair->frame_sha256,
			'',
			$pair->paths,
			$pair->detect_inline
		);
	}

	public function remove_owned_release( string $release ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Delete one immutable release while holding the site lock.
		$wpdb->delete( $this->table(), array( 'release_id' => $release ), array( '%s' ) );
	}

	/** @param list<string> $keep */
	public function prune_unreferenced_releases( array $keep ): void {
		global $wpdb;
		if ( ! get_option( self::OWNER ) && ! self::exists() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Include interrupted, unreferenced installs in the next successful cleanup.
		$stored = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT release_id FROM %i', $this->table() ) );
		foreach ( array_diff( $stored, $keep ) as $id ) {
			$this->remove_owned_release( $id );
		}
	}

	public function purge_site_directory(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the explicit site purge removes retained artwork.
		if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table() ) ) ) {
			throw new BrandVerificationException( 'write_failed', 'Unable to remove the site artwork table.' );
		}
		delete_option( self::OWNER );
	}
}
