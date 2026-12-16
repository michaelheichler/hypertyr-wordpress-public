<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Brand\ArtworkTrust;
use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\PaidArtwork;
use Hypertyr\Brand\ResolvedAsset;
use Hypertyr\Brand\SiteAssetStore;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Brand\UserLabelFiles;
use Hypertyr\Brand\WordPressStateStore;
use Hypertyr\Jobs\ArtworkSchedule;

final class RenderArtwork {

	private bool $private = false;

	public function __construct(
		private ?SiteAssetStore $store = null,
		private readonly ?TrustProfile $profile = null,
		private ?string $pin_id = null
	) {}

	public static function missing( string $reason = '' ): LabelError {
		$message = match ( $reason ) {
			'no_key', 'unknown_key', 'incompatible_plugin' => __( 'Please update the plugin so it can verify the certification badge.', 'hypertyr' ),
			'revoked_key' => __( 'The certification badge cannot be applied because its signing key was revoked.', 'hypertyr' ),
			'pin_not_found' => __( 'The original badge for this image is unavailable.', 'hypertyr' ),
			default => self::recovery_message(),
		};
		return new LabelError( 'missing_artwork', esc_html( $message ) );
	}

	private static function recovery_message(): string {
		return match ( get_option( ArtworkSchedule::ERROR ) ) {
			'invalid_destination', 'write_failed' => __( 'Ask your administrator to check the private storage for certification badges.', 'hypertyr' ),
			'service_unavailable' => __( 'Please refresh your connection to hypertyr and try again.', 'hypertyr' ),
			default => __( 'Please try applying the badge again in a moment.', 'hypertyr' ),
		};
	}

	public function pin_id(): ?string {
		$this->resolve();
		return $this->pin_id;
	}

	public function signed(): bool {
		$this->resolve();
		return ! $this->private;
	}

	public function paid_only(): bool {
		return ( $this->profile ?? ArtworkTrust::current() )->paid_only ?? UserLabelFiles::packaged();
	}

	public function requires_download( string $slug ): bool {
		if ( $this->paid_only() ) {
			return ! PaidArtwork::bundled_slug( $slug );
		}
		return $this->signed();
	}

	public function asset( string $id ): ResolvedAsset {
		$this->resolve();
		if ( null === $this->store || null === $this->pin_id ) {
			throw self::missing();
		}
		try {
			return $this->store->read_pinned_asset( $this->pin_id, $id, $this->trust() );
		} catch ( BrandVerificationException $error ) {
			$failure = self::missing( $error->error_code() );
			throw $failure;
		}
	}

	private function trust(): TrustProfile {
		$profile = $this->profile ?? ArtworkTrust::current();
		if ( null === $profile ) {
			throw self::missing( 'no_key' );
		}
		if ( ! $profile->requires_product_lockups() ) {
			throw self::missing();
		}
		return $profile;
	}

	private function resolve(): void {
		if ( null !== $this->store && null !== $this->pin_id ) {
			return;
		}
		try {
			if ( null === $this->store && null === $this->pin_id ) {
				$state = ( new WordPressStateStore() )->read_snapshot( get_current_blog_id() )->state;
				if ( null === $state->active ) {
					$this->private = true;
					return;
				}
				if ( $this->private ) {
					throw self::missing();
				}
			}
			$this->store ??= SiteAssetStore::for_current_site();
			if ( null === $this->pin_id ) {
				$this->pin_id = $this->store->pin_for_render( $this->trust() )->pin_id;
			}
		} catch ( BrandVerificationException $error ) {
			$failure = self::missing( $error->error_code() );
			throw $failure;
		}
	}
}
