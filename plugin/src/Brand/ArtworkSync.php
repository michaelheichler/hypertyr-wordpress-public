<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\ArtworkSchedule;

final class ArtworkSync {

	private readonly ?TrustProfile $profile;

	public function __construct( ?TrustProfile $profile = null ) {
		$this->profile = $profile ?? ArtworkTrust::current();
	}

	public function after_sign_in( Account $account ): void {
		if ( ! $this->profile?->paid_only || ! self::eligible( $account ) ) {
			return;
		}
		try {
			$base = StoragePathPolicy::configured_wordpress_base_dir( get_current_blog_id() );
			if ( null !== $base && defined( 'ABSPATH' ) && StoragePathPolicy::private_sibling( ABSPATH, ABSPATH ) === $base ) {
				update_option( StoragePathPolicy::ROOT_OPTION, ABSPATH, false );
			}
			$args = array( self::initial_token( $account, ArtworkSchedule::current() ) );
			if ( ! wp_next_scheduled( ArtworkSchedule::HOOK, $args ) && ! wp_schedule_single_event( time(), ArtworkSchedule::HOOK, $args ) ) {
				update_option( ArtworkSchedule::ERROR, 'schedule_failed', false );
			}
		} catch ( BrandVerificationException $error ) {
			update_option( ArtworkSchedule::ERROR, $error->error_code(), false );
		}
	}

	public function after_refresh( Account $account ): void {
		if ( ! $this->profile?->paid_only || ! self::eligible( $account ) || get_transient( 'hypertyr_artwork_retry' ) ) {
			return;
		}
		try {
			$state = ( new WordPressStateStore() )->read_snapshot( get_current_blog_id() )->state;
			if ( null !== $state->active || str_starts_with( ArtworkSchedule::current(), 'off:' ) ) {
				return;
			}
			set_transient( 'hypertyr_artwork_retry', 1, HOUR_IN_SECONDS );
			$this->after_sign_in( $account );
		} catch ( BrandVerificationException $error ) {
			update_option( ArtworkSchedule::ERROR, $error->error_code(), false );
		}
	}

	private static function eligible( Account $account ): bool {
		return '' !== $account->site_id && ! in_array( $account->tier, array( 'free', 'local' ), true ) && $account->can( 'tests' );
	}

	private static function initial_token( Account $account, string $consent ): string {
		return 'connect:' . hash( 'sha256', $account->site_id . ':' . $consent );
	}

	public function run( string $token = '' ): void {
		// Reject legacy daily jobs because only a site connection can authorize this transfer.
		if ( ! $this->profile?->paid_only || ! str_starts_with( $token, 'connect:' ) ) {
			return;
		}
		$account = Connection::effective_account();
		if ( ! self::eligible( $account ) ) {
			return;
		}
		try {
			$current = ArtworkSchedule::current();
			if ( hash_equals( self::initial_token( $account, $current ), $token ) ) {
				$this->download( $current );
			}
		} catch ( BrandVerificationException $error ) {
			if ( 'cancelled' !== $error->error_code() && 'site_mismatch' !== $error->error_code() ) {
				update_option( ArtworkSchedule::ERROR, $error->error_code(), false );
			}
		}
	}

	private function download( string $token ): void {
		$download = new ArtworkDownload( get_current_blog_id(), $token );
		$store    = $this->store();
		$profile  = $this->trust();
		$parts    = $download->fetch( $profile );
		$download->assert_current();
		$store->activate_connected( $parts, $profile, $download );
		delete_option( ArtworkSchedule::ERROR );
	}

	/** @return array<string, bool|int|string|null> */
	public function status(): array {
		$store = SiteAssetStore::try_for_current_site();
		$state = $store?->state();
		$token = ArtworkSchedule::current();
		$error = get_option( ArtworkSchedule::ERROR );
		return array(
			'pending'           => $this->profile?->paid_only && false !== wp_next_scheduled( ArtworkSchedule::HOOK, array( self::initial_token( Connection::effective_account(), $token ) ) ),
			'scheduled'         => false,
			'storage_available' => null !== $store,
			'trust_available'   => null !== $this->profile,
			'active_serial'     => $state?->active?->serial,
			'previous_serial'   => $state?->previous?->serial,
			'last_error'        => is_string( $error ) ? $error : null,
		);
	}

	private function store(): SiteAssetStore {
		return SiteAssetStore::try_for_current_site() ?? throw new BrandVerificationException( 'invalid_destination', 'Private artwork storage is unavailable.' );
	}

	private function trust(): TrustProfile {
		return $this->profile ?? throw new BrandVerificationException( 'unknown_key', 'No reviewed artwork verification key is installed.' );
	}
}
