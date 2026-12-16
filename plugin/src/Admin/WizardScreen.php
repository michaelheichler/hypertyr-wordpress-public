<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Wizard\UploaderPreference;
use Hypertyr\Wizard\WizardAccess;

final class WizardScreen {

	public const BODY_CLASS      = 'hypertyr-wizard-takeover';
	public const CORE_BODY_CLASS = 'hypertyr-core-uploader';

	public static function register(): void {
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
	}

	public static function active(): bool {
		return WizardAccess::wizard_active( get_current_user_id() );
	}

	public static function takes_over( string $hook ): bool {
		return 'media-new.php' === $hook && self::active();
	}

	// Gate return on wizard_available because disabled users cannot reopen it.
	public static function offers_return( string $hook ): bool {
		$user_id = get_current_user_id();
		return 'media-new.php' === $hook && WizardAccess::wizard_available( $user_id ) && UploaderPreference::prefers_core( $user_id );
	}

	public static function body_class( string $classes ): string {
		global $pagenow;
		$hook = (string) $pagenow;
		if ( self::takes_over( $hook ) ) {
			return $classes . ' ' . self::BODY_CLASS;
		}
		return self::offers_return( $hook ) ? $classes . ' ' . self::CORE_BODY_CLASS : $classes;
	}
}
