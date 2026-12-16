<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

final class UploaderPreference {

	public const OPTION = 'hypertyr_core_uploader';

	public static function prefers_core( int $user_id ): bool {
		return $user_id > 0 && (bool) get_user_option( self::OPTION, $user_id );
	}

	public static function choose_core( int $user_id, bool $core ): void {
		if ( $core ) {
			update_user_option( $user_id, self::OPTION, 1 );
			return;
		}
		delete_user_option( $user_id, self::OPTION );
	}
}
