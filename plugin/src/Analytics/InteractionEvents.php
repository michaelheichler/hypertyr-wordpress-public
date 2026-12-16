<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

use Hypertyr\Connection\Connection;

// Because browser fingerprints and IP prefixes identify admins, only coarse screen counts pass.
final class InteractionEvents {

	public const BATCH   = 50;
	public const SCREENS = array( 'overview', 'settings', 'wizard', 'media', 'editor' );
	public const METRICS = array(
		'session_start:overview',
		'session_start:settings',
		'session_start:wizard',
		'session_start:media',
		'session_start:editor',
		'screen_view:overview',
		'screen_view:settings',
		'screen_view:wizard',
		'screen_view:media',
		'screen_view:editor',
		'session_end:overview',
		'session_end:settings',
		'session_end:wizard',
		'session_end:media',
		'session_end:editor',
		'ui_click:overview',
		'ui_click:settings',
		'ui_click:wizard',
		'ui_click:media',
		'ui_click:editor',
	);

	private const TYPES = array( 'session_start', 'screen_view', 'session_end', 'ui_click' );

	/** @param array<mixed> $body */
	public static function accept( array $body ): int {
		if ( ! Consent::interaction() || ! Connection::is_usable() ) {
			return 0;
		}
		$accepted = 0;
		$events   = is_array( $body['events'] ?? null ) ? array_slice( $body['events'], 0, self::BATCH ) : array();
		foreach ( $events as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$metric = self::metric( $raw );
			if ( null === $metric ) {
				continue;
			}
			Analytics::record_interaction( $metric );
			++$accepted;
		}
		return $accepted;
	}

	/** @param array<mixed> $raw */
	public static function metric( array $raw ): ?string {
		$type   = is_string( $raw['type'] ?? null ) ? $raw['type'] : '';
		$props  = is_array( $raw['props'] ?? null ) ? $raw['props'] : array();
		$screen = is_string( $props['screen'] ?? null ) ? $props['screen'] : '';
		if ( ! in_array( $type, self::TYPES, true ) || ! in_array( $screen, self::SCREENS, true ) ) {
			return null;
		}
		$target = $props['target'] ?? '';
		if ( 'ui_click' === $type && ( ! is_string( $target ) || 1 !== preg_match( '/^[a-z0-9_.-]{1,64}$/', $target ) ) ) {
			return null;
		}
		return $type . ':' . $screen;
	}
}
