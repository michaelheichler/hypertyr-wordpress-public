<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

use Hypertyr\Support\Settings;

final class Consent {

	public static function site(): bool {
		return (bool) Settings::get( 'analytics_site' );
	}

	public static function interaction(): bool {
		return self::site() && (bool) Settings::get( 'analytics_interaction' );
	}

	public static function any(): bool {
		return self::site() || self::interaction();
	}
}
