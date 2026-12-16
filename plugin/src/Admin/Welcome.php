<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

// Because the welcome screen must show once, a flag marks the first activation.
final class Welcome {

	public const OPTION = 'hypertyr_welcome_pending';
	public const SEEN   = 'hypertyr_welcome_seen';

	public static function arm( bool $network_wide ): void {
		$cli = defined( 'WP_CLI' ) && WP_CLI;
		if ( $network_wide || $cli || get_option( self::SEEN ) ) {
			return;
		}
		update_option( self::OPTION, 1, false );
		update_option( self::SEEN, 1, false );
	}
}
