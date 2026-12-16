<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\SiteAssetStore;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Brand\VersionPin;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelService;
use Hypertyr\Label\RenderArtwork;

/** @phpstan-type RenderContext array{pin?: string, paid_only?: true, locale: string} */
final class RenderJob {

	/** @return RenderContext|null */
	public static function capture( ?RenderArtwork $artwork = null ): ?array {
		try {
			return self::context( $artwork ?? new RenderArtwork() );
		} catch ( LabelError ) {
			// Keep failed pins invalid because a retry must use the same release.
			return array(
				'pin'    => '',
				'locale' => self::locale(),
			);
		}
	}

	/** @return RenderContext|null */
	public static function capture_required( ?TrustProfile $profile = null ): ?array {
		return self::context( new RenderArtwork( profile: $profile ) );
	}

	private static function locale(): string {
		return str_starts_with( get_locale(), 'de' ) ? 'de' : 'en';
	}

	/** @return RenderContext|null */
	private static function context( RenderArtwork $artwork ): ?array {
		// Paid releases share one payload digest because the plugin fixes every approved file.
		if ( $artwork->paid_only() ) {
			return array(
				'paid_only' => true,
				'locale'    => self::locale(),
			);
		}
		$pin = $artwork->pin_id();
		return null === $pin ? null : array(
			'pin'    => $pin,
			'locale' => self::locale(),
		);
	}

	/** @phpstan-assert-if-true RenderContext|null $render */
	public static function retryable( mixed $render, ?TrustProfile $profile = null ): bool {
		if ( null === $render ) {
			return true;
		}
		if ( ! is_array( $render ) || ! in_array( $render['locale'] ?? null, array( 'de', 'en' ), true ) ) {
			return false;
		}
		if ( array_key_exists( 'paid_only', $render ) ) {
			return true === $render['paid_only'] && ! array_key_exists( 'pin', $render ) && ( new RenderArtwork( profile: $profile ) )->paid_only();
		}
		return self::retryable_pin( $render['pin'] ?? null );
	}

	private static function retryable_pin( mixed $pin ): bool {
		if ( ! is_string( $pin ) || ! preg_match( VersionPin::PIN_ID_PATTERN, $pin ) ) {
			return false;
		}
		try {
			SiteAssetStore::for_current_site()->require_render_pin( $pin );
			return true;
		} catch ( BrandVerificationException ) {
			return false;
		}
	}

	public static function labels( mixed $render, ?TrustProfile $profile = null ): LabelService {
		if ( ! self::retryable( $render, $profile ) ) {
			throw RenderArtwork::missing( 'pin_not_found' );
		}
		return LabelService::create( new RenderArtwork( profile: $profile, pin_id: $render['pin'] ?? null ), $render['locale'] ?? null, $render );
	}

	public static function label_key( int $id, string $version ): string {
		// Keep args short because Action Scheduler hashes rows over 191 bytes.
		return substr( hash( 'sha256', $id . ':' . $version ), 0, 16 );
	}

	public static function pending( string $hook, string $key ): bool {
		$query = array(
			'hook'                  => $hook,
			'status'                => \ActionScheduler_Store::STATUS_PENDING,
			'group'                 => Jobs::GROUP,
			'args'                  => array( 'render_key' => $key ),
			'partial_args_matching' => 'like',
			'per_page'              => 1,
		);
		return array() !== as_get_scheduled_actions( $query, 'ids' );
	}
}
