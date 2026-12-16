<?php

declare(strict_types=1);

namespace Hypertyr\Support;

// Because Check times show in the site zone, never the browser zone.
final class SiteZone {

	/** @return array{string: string, offset: float} */
	public static function settings(): array {
		$timezone = get_option( 'timezone_string' );
		$offset   = get_option( 'gmt_offset' );
		return array(
			'string' => is_string( $timezone ) ? $timezone : '',
			'offset' => is_numeric( $offset ) ? (float) $offset : 0.0,
		);
	}
}
