<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;

final class Analytics {

	public const SITE_TYPES = array(
		'plugin_activated',
		'plugin_deactivated',
		'plugin_uninstalled',
		'heartbeat',
		'connected',
		'disconnected',
		'label_set',
		'label_removed',
		'mislabel_kept',
		'check_started',
		'check_finished',
	);

	public const ACCOUNT_EVENTS = array(
		'label_set'     => 'label_set',
		'label_removed' => 'label_removed',
		'mislabel_kept' => 'mislabel_kept',
		'test_started'  => 'check_started',
		'connected'     => 'connected',
		'disconnected'  => 'disconnected',
	);

	public const SITE_METRICS = array(
		'plugin_activated',
		'plugin_deactivated',
		'plugin_uninstalled',
		'heartbeat',
		'connected',
		'disconnected',
		'label_set',
		'label_set:ai_generated',
		'label_set:ai_modified',
		'label_set:human_generated',
		'label_removed',
		'label_removed:ai_generated',
		'label_removed:ai_modified',
		'label_removed:human_generated',
		'mislabel_kept',
		'mislabel_kept:ai_generated',
		'mislabel_kept:ai_modified',
		'mislabel_kept:human_generated',
		'check_started',
		'check_finished',
		'check_finished:authentic',
		'check_finished:leaning_authentic',
		'check_finished:diffuse',
		'check_finished:leaning_synthetic',
		'check_finished:synthetic',
	);

	private const KIND_EVENTS  = array( 'label_set', 'label_removed', 'mislabel_kept' );
	private const LABEL_KINDS  = array( 'ai_generated', 'ai_modified', 'human_generated' );
	private const RESULT_TIERS = array( 'authentic', 'leaning_authentic', 'diffuse', 'leaning_synthetic', 'synthetic' );

	/** @param array<string, mixed> $props */
	public static function record( string $type, array $props = array() ): void {
		if ( ! Consent::site() || ! Connection::is_usable() || ! in_array( $type, self::SITE_TYPES, true ) ) {
			return;
		}
		foreach ( self::increments_for( $type, $props ) as $metric => $delta ) {
			AnalyticsQueue::increment( 'site', $metric, $delta );
		}
		self::maybe_schedule_flush();
	}

	public static function from_account_event( string $type, string $label_kind ): void {
		$mapped = self::ACCOUNT_EVENTS[ $type ] ?? null;
		if ( null === $mapped ) {
			return;
		}
		self::record( $mapped, in_array( $mapped, self::KIND_EVENTS, true ) ? array( 'kind' => $label_kind ) : array() );
	}

	/**
	 * @param array<string, mixed> $props
	 * @return array<string, int>
	 */
	private static function increments_for( string $type, array $props ): array {
		if ( in_array( $type, self::KIND_EVENTS, true ) ) {
			$kind = is_string( $props['kind'] ?? null ) ? $props['kind'] : '';
			return array( self::suffixed( $type, $kind, self::LABEL_KINDS ) => 1 );
		}
		if ( 'check_finished' === $type ) {
			$tier = is_string( $props['result_tier'] ?? null ) ? $props['result_tier'] : '';
			return array( self::suffixed( $type, $tier, self::RESULT_TIERS ) => 1 );
		}
		return array( $type => 1 );
	}

	/** @param list<string> $allowed */
	private static function suffixed( string $base, string $value, array $allowed ): string {
		return in_array( $value, $allowed, true ) ? $base . ':' . $value : $base;
	}

	private static function maybe_schedule_flush(): void {
		if ( ! AnalyticsQueue::has_reportable() ) {
			return;
		}
		if ( did_action( 'init' ) ) {
			Jobs::schedule_analytics_flush();
			return;
		}
		add_action( 'init', array( Jobs::class, 'schedule_analytics_flush' ) );
	}
}
