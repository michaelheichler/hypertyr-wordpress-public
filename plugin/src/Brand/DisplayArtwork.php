<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Support\PluginInfo;

final class DisplayArtwork {

	public const MARK   = 'brand/hypertyr-mark.svg';
	public const MENU   = 'brand/hypertyr-mark-menu.svg';
	public const LOGO   = 'brand/hypertyr-logo.svg';
	public const DETECT = 'brand/detect-wordmark.svg';
	public const SAMPLE = 'preview/sample.jpg';

	public const STATEMENT_LETTER = 'brand/detect-inline.path';
	public const PRODUCT_LOCKUPS  = 'brand/product-lockups.json';

	private ?string $source = null;

	public function __construct(
		private readonly ?SiteAssetStore $store,
		private readonly ?TrustProfile $profile,
		private readonly string $assets_dir
	) {}

	public static function for_current_site(): self {
		$dir = dirname( PluginInfo::file() ) . '/assets';
		if ( ! function_exists( 'get_current_blog_id' ) ) {
			return new self( null, null, $dir );
		}
		try {
			$site_id = get_current_blog_id();
			$profile = ArtworkTrust::current();
			if ( null === $profile && UserLabelFiles::packaged() ) {
				return new self( null, null, $dir );
			}
			if ( $profile?->paid_only ) {
				return new self( SiteAssetStore::try_for_current_site(), $profile, $dir );
			}
			$base = null === $profile ? null : StoragePathPolicy::configured_wordpress_base_dir( $site_id );
			if ( null !== $base ) {
				return new self( self::site_store( $site_id, $base ), $profile, $dir );
			}
			$state = ( new WordPressStateStore() )->read_snapshot( $site_id )->state;
			return new self( null, null, null === $state->active ? $dir : '' );
		} catch ( BrandVerificationException ) {
			return new self( null, null, '' );
		}
	}

	private static function site_store( int $site_id, string $base ): SiteAssetStore {
		// Cache only the store because activation and rollback can change the release between two badges.
		static $store;
		static $site;
		static $directory;
		if ( null === $store || $site !== $site_id || $directory !== $base ) {
			$store     = SiteAssetStore::for_current_site( $base );
			$site      = $site_id;
			$directory = $base;
		}
		return $store;
	}

	public function bytes( string $id ): ?string {
		try {
			$bundled = $this->profile?->paid_only && PaidArtwork::bundled_image( $id );
			if ( ! $bundled && null !== $this->store && null !== $this->store->state()->active ) {
				if ( ! $this->profile?->requires_product_lockups() || ! in_array( AssetPathRules::assert_valid_id( $id ), array( 'svg', 'jpg' ), true ) ) {
					return null;
				}
				$asset = $this->store->read_active_asset( $id, $this->profile );
				return $this->accept_source( $asset->release_id ) ? $asset->bytes : null;
			}
			$digest = UserLabelFiles::packaged() && str_starts_with( $id, 'labels/svg/' )
				? UserLabelFiles::digest( $id )
				: ( DisplayDigests::SHA256[ $id ] ?? null );
			if ( null === $digest || '' === $this->assets_dir || ( ! $bundled && ( $this->profile?->paid_only || ! $this->accept_source( 'private' ) ) ) ) {
				return null;
			}
			$path = rtrim( $this->assets_dir, '/\\' ) . '/' . $id;
			if ( realpath( $path ) !== $path ) {
				return null;
			}
			$bytes = PrivateFileOps::read_bounded_regular_file( $path, PackLimits::MAX_ASSET_BYTES );
			return hash_equals( $digest, hash( 'sha256', $bytes ) ) ? $bytes : null;
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	public function svg_uri( string $id ): string {
		$svg = str_ends_with( $id, '.svg' ) ? $this->bytes( $id ) : null;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Because WordPress menu icons require base64 even on private hosts without Sodium.
		return null === $svg ? '' : 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	private function uses_packaged_companion(): bool {
		if ( ! UserLabelFiles::packaged() && null === $this->profile ) {
			return false;
		}
		if ( null === $this->store && function_exists( 'get_current_blog_id' ) ) {
			$state = ( new WordPressStateStore() )->read_snapshot( get_current_blog_id() )->state;
			if ( null !== $state->active ) {
				throw new BrandVerificationException( 'invalid_source', 'The active artwork store is unavailable.' );
			}
		}
		return UserLabelFiles::packaged() && null === $this->store?->state()->active;
	}

	/** @return array<string, list<string>>|null */
	public function product_paths(): ?array {
		try {
			if ( ! $this->uses_packaged_companion() ) {
				return $this->lockups()['paths'] ?? null;
			}
			$path = $this->assets_dir . '/' . self::PRODUCT_LOCKUPS;
			if ( '' === $this->assets_dir || realpath( $path ) !== $path || ! $this->accept_source( 'private' ) ) {
				return null;
			}
			$json = PrivateFileOps::read_bounded_regular_file( $path, ProductLockupLimits::RELEASE_CANONICAL_PATHS_LENGTH );
			return ( new ProductLockupParser() )->parse_packaged_paths( $json )->to_canonical_array();
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	public function statement_letter(): ?string {
		try {
			if ( ! $this->uses_packaged_companion() ) {
				return $this->lockups()['detect_inline'] ?? null;
			}
			$path = $this->assets_dir . '/' . self::STATEMENT_LETTER;
			if ( '' === $this->assets_dir || realpath( $path ) !== $path || ! $this->accept_source( 'private' ) ) {
				return null;
			}
			$letter = PrivateFileOps::read_bounded_regular_file( $path, ProductLockupLimits::RELEASE_DETECT_INLINE_LENGTH );
			return hash_equals( ProductLockupLimits::RELEASE_DETECT_INLINE_SHA256, hash( 'sha256', $letter ) ) ? $letter : null;
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	/** @return array{paths: array<string, list<string>>, detect_inline: string}|null */
	public function lockups(): ?array {
		try {
			if ( null !== $this->store && null !== $this->store->state()->active ) {
				if ( ! $this->profile?->requires_product_lockups() ) {
					return null;
				}
				$pair = $this->store->read_active_product_lockups( $this->profile );
				if ( null === $pair->detect_inline || ! $this->accept_source( $pair->release_id ) ) {
					return null;
				}
				return array(
					'paths'         => $pair->paths_array(),
					'detect_inline' => $pair->detect_inline,
				);
			}
			if ( ! $this->accept_source( 'private' ) || ! class_exists( PrivateDisplayOriginals::class ) || null === $this->bytes( self::DETECT ) || null === $this->bytes( self::LOGO ) ) {
				return null;
			}
			$paths = PrivateDisplayOriginals::PATHS;
			$map   = new ProductLockupPaths( $paths['CERT'], $paths['MARK'], $paths['PROTECT'] );
			ProductLockupTrust::release()->assert_matches( $map );
			$inline = PrivateDisplayOriginals::DETECT_INLINE;
			if ( ! hash_equals( ProductLockupLimits::RELEASE_DETECT_INLINE_SHA256, hash( 'sha256', $inline ) ) ) {
				return null;
			}
			return array(
				'paths'         => $paths,
				'detect_inline' => $inline,
			);
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	private function accept_source( string $source ): bool {
		$this->source ??= $source;
		return $this->source === $source;
	}
}
