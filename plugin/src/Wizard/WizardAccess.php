<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

use Hypertyr\Support\Settings;

final class WizardAccess {

	public static function can_upload(): bool {
		return current_user_can( 'upload_files' );
	}

	public static function can_label(): bool {
		return self::can_upload() && current_user_can( 'edit_posts' );
	}

	// Centralize activation because screen, browser and upload join must match.
	public static function wizard_active( int $user_id ): bool {
		return self::wizard_available( $user_id ) && ! UploaderPreference::prefers_core( $user_id );
	}

	public static function wizard_available( int $user_id ): bool {
		return (bool) Settings::get( 'upload_wizard' )
			&& user_can( $user_id, 'upload_files' )
			&& user_can( $user_id, 'edit_posts' );
	}
}
