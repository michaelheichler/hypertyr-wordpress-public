<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Wizard\WizardService;
use Hypertyr\Wizard\WizardSession;

final class WizardPin {

	public const IFRAME_FILTER = 'hypertyr_iframe_request';
	public const RESUME_PARAM  = 'hypertyr_resume';

	// Because a new batch opens empty, only the resumed wizard shows what the Pin counts.
	/**
	 * @return array{active: bool, images: int, running: int, open: int, wizard: string}|null
	 */
	public static function for_screen( string $hook ): ?array {
		if ( ( WizardScreen::takes_over( $hook ) && self::is_resuming() ) || self::in_iframe() || ! is_blog_admin() ) {
			return null;
		}
		$pin = WizardService::pin( WizardSession::for_pin( get_current_user_id() ) );
		return $pin['active'] ? $pin + array( 'wizard' => admin_url( 'media-new.php?' . self::RESUME_PARAM . '=1' ) ) : null;
	}

	public static function is_resuming(): bool {
		return isset( $_GET[ self::RESUME_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	// Because PHP cannot undefine IFRAME_REQUEST, tests drive this filter.
	private static function in_iframe(): bool {
		return (bool) apply_filters( self::IFRAME_FILTER, defined( 'IFRAME_REQUEST' ) && IFRAME_REQUEST );
	}
}
