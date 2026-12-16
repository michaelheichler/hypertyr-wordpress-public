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
		'wizard_run',
		'settings_changed',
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
		'wizard_run',
		'wizard_images',
		'wizard_checks',
		'settings_changed',
	);

	private const KIND_EVENTS  = array( 'label_set', 'label_removed', 'mislabel_kept' );
	private const LABEL_KINDS  = array( 'ai_generated', 'ai_modified', 'human_generated' );
	private const RESULT_TIERS = array( 'authentic', 'leaning_authentic', 'diffuse', 'leaning_synthetic', 'synthetic' );
	private const WIZARD_CAP   = 1000;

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

	public static function record_interaction( string $metric ): void {
		if ( ! Consent::interaction() || ! Connection::is_usable() ) {
			return;
		}
		AnalyticsQueue::increment( 'interaction', $metric, 1 );
		self::maybe_schedule_flush();
	}

	// Because setting key lists can fingerprint a site, only the save count aggregates.
	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 */
	public static function settings_changed( array $before, array $after ): void {
		$changed = array_filter( $after, static fn ( mixed $value, string $key ): bool => ( $before[ $key ] ?? null ) !== $value, ARRAY_FILTER_USE_BOTH );
		if ( array() !== $changed ) {
			self::record( 'settings_changed' );
		}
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
		return 'wizard_run' === $type ? self::wizard_increments( $props ) : array( $type => 1 );
	}

	/** @param list<string> $allowed */
	private static function suffixed( string $base, string $value, array $allowed ): string {
		return in_array( $value, $allowed, true ) ? $base . ':' . $value : $base;
	}

	/**
	 * @param array<string, mixed> $props
	 * @return array<string, int>
	 */
	private static function wizard_increments( array $props ): array {
		$images = is_numeric( $props['images'] ?? null ) ? (int) $props['images'] : 0;
		$checks = is_numeric( $props['checks'] ?? null ) ? (int) $props['checks'] : 0;
		return array_filter(
			array(
				'wizard_run'    => 1,
				'wizard_images' => max( 0, min( self::WIZARD_CAP, $images ) ),
				'wizard_checks' => max( 0, min( self::WIZARD_CAP, $checks ) ),
			)
		);
	}

	private static function maybe_schedule_flush(): void {
		if ( ! AnalyticsQueue::has_reportable( Consent::interaction() ) ) {
			return;
		}
		if ( did_action( 'init' ) ) {
			Jobs::schedule_analytics_flush();
			return;
		}
		add_action( 'init', array( Jobs::class, 'schedule_analytics_flush' ) );
	}
}
