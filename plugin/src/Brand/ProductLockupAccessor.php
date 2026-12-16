<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupAccessor {

	public function __construct(
		private readonly ?SiteAssetStore $store
	) {}

	public static function for_current_site( ?string $base_dir = null ): self {
		return new self( SiteAssetStore::try_for_current_site( $base_dir ) );
	}

	public function is_storage_available(): bool {
		return null !== $this->store;
	}

	/**
	 * @return array{CERT: list<string>, MARK: list<string>, PROTECT: list<string>}|null
	 */
	public function active_paths( TrustProfile $profile ): ?array {
		return $this->active_lockups( $profile )?->paths_array();
	}

	/**
	 * @return array{CERT: list<string>, MARK: list<string>, PROTECT: list<string>}|null
	 */
	public function pinned_paths( string $pin_id, TrustProfile $profile ): ?array {
		return $this->pinned_lockups( $pin_id, $profile )?->paths_array();
	}

	public function active_detect_inline( TrustProfile $profile ): ?string {
		return $this->active_lockups( $profile )?->detect_inline;
	}

	public function pinned_detect_inline( string $pin_id, TrustProfile $profile ): ?string {
		return $this->pinned_lockups( $pin_id, $profile )?->detect_inline;
	}

	private function active_lockups( TrustProfile $profile ): ?ResolvedProductLockups {
		try {
			return $this->store?->read_active_product_lockups( $profile );
		} catch ( BrandVerificationException ) {
			return null;
		}
	}

	private function pinned_lockups( string $pin_id, TrustProfile $profile ): ?ResolvedProductLockups {
		try {
			return $this->store?->read_pinned_product_lockups( $pin_id, $profile );
		} catch ( BrandVerificationException ) {
			return null;
		}
	}
}
