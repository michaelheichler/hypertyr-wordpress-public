<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

// Because aggregate totals stay bounded locally, old event lists and small groups never leave.
/**
 * @phpstan-type MetricCounts array<string, int>
 * @phpstan-type QueueCounts array{site: MetricCounts, interaction: MetricCounts}
 * @phpstan-type ReportableCounts array{site?: MetricCounts, interaction?: MetricCounts}
 * @phpstan-type QueueEntry array{category: 'site'|'interaction', metric: string, count: int}
 */
final class AnalyticsQueue {

	public const OPTION           = 'hypertyr_analytics_queue';
	public const MIN_GROUP_SIZE   = 5;
	public const MAX_COUNT        = 10000;
	public const MAX_REPORT_TOTAL = 50000;
	public const CATEGORIES       = array( 'site', 'interaction' );

	private const WIZARD_DERIVED = array( 'wizard_images', 'wizard_checks' );

	public static function increment( string $category, string $metric, int $delta = 1 ): void {
		if ( $delta <= 0 || ( 'site' !== $category && 'interaction' !== $category ) || ! self::allowed( $category, $metric ) ) {
			return;
		}
		$counts                         = self::counts();
		$current                        = $counts[ $category ][ $metric ] ?? 0;
		$counts[ $category ][ $metric ] = min( self::MAX_COUNT, $current + $delta );
		update_option( self::OPTION, $counts, false );
	}

	/** @return QueueCounts */
	public static function counts(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array(
				'site'        => array(),
				'interaction' => array(),
			);
		}
		return array(
			'site'        => self::clean_category( 'site', $stored['site'] ?? array() ),
			'interaction' => self::clean_category( 'interaction', $stored['interaction'] ?? array() ),
		);
	}

	public static function total(): int {
		$counts = self::counts();
		return array_sum( $counts['site'] ) + array_sum( $counts['interaction'] );
	}

	/** @return ReportableCounts */
	public static function reportable( bool $include_interaction = true ): array {
		$counts = self::counts();
		return array_filter(
			array(
				'site'        => self::suppress_small( $counts['site'], true ),
				'interaction' => $include_interaction ? self::suppress_small( $counts['interaction'], false ) : array(),
			)
		);
	}

	public static function has_reportable( bool $include_interaction = true ): bool {
		return array() !== self::reportable( $include_interaction );
	}

	// Because the backend caps each submission at 50000 events, split larger totals first.
	/**
	 * @param ReportableCounts $reportable
	 * @return list<ReportableCounts>
	 */
	public static function chunks( array $reportable, int $max_total = self::MAX_REPORT_TOTAL ): array {
		$cap     = max( self::MAX_COUNT, $max_total );
		$chunks  = array();
		$current = array();
		$total   = 0;
		foreach ( self::entries( $reportable ) as $entry ) {
			if ( $total > 0 && $total + $entry['count'] > $cap ) {
				$chunks[] = $current;
				$current  = array();
				$total    = 0;
			}
			$current[ $entry['category'] ][ $entry['metric'] ] = $entry['count'];
			$total += $entry['count'];
		}
		if ( array() !== $current ) {
			$chunks[] = $current;
		}
		return $chunks;
	}

	// Because counts recorded during an HTTP send must survive, removal subtracts sent totals.
	/** @param ReportableCounts $sent */
	public static function subtract( array $sent ): void {
		$counts = self::counts();
		$next   = array(
			'site'        => self::subtract_category( $counts['site'], $sent['site'] ?? array() ),
			'interaction' => self::subtract_category( $counts['interaction'], $sent['interaction'] ?? array() ),
		);
		self::persist( $next );
	}

	public static function keep_only_site(): void {
		self::persist(
			array(
				'site'        => self::counts()['site'],
				'interaction' => array(),
			)
		);
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/** @param QueueCounts $counts */
	private static function persist( array $counts ): void {
		if ( array() === $counts['site'] && array() === $counts['interaction'] ) {
			self::clear();
			return;
		}
		update_option( self::OPTION, $counts, false );
	}

	/**
	 * @param ReportableCounts $reportable
	 * @return list<QueueEntry>
	 */
	private static function entries( array $reportable ): array {
		return array_merge(
			self::category_entries( 'site', $reportable['site'] ?? array() ),
			self::category_entries( 'interaction', $reportable['interaction'] ?? array() )
		);
	}

	/**
	 * @param 'site'|'interaction' $category
	 * @return list<QueueEntry>
	 */
	private static function category_entries( string $category, mixed $metrics ): array {
		if ( ! is_array( $metrics ) ) {
			return array();
		}
		$items = array();
		foreach ( $metrics as $metric => $count ) {
			if ( is_string( $metric ) && is_int( $count ) && $count >= self::MIN_GROUP_SIZE ) {
				$items[] = array(
					'category' => $category,
					'metric'   => $metric,
					'count'    => min( self::MAX_COUNT, $count ),
				);
			}
		}
		return $items;
	}

	/**
	 * @param MetricCounts $current
	 * @return MetricCounts
	 */
	private static function subtract_category( array $current, mixed $reported ): array {
		if ( ! is_array( $reported ) ) {
			return $current;
		}
		foreach ( $reported as $metric => $delta ) {
			$current = self::apply_delta( $current, $metric, $delta );
		}
		return $current;
	}

	/**
	 * @param MetricCounts $current
	 * @return MetricCounts
	 */
	private static function apply_delta( array $current, mixed $metric, mixed $delta ): array {
		if ( ! is_string( $metric ) || ! is_int( $delta ) || $delta <= 0 ) {
			return $current;
		}
		$remaining = ( $current[ $metric ] ?? 0 ) - $delta;
		if ( $remaining > 0 ) {
			$current[ $metric ] = $remaining;
			return $current;
		}
		unset( $current[ $metric ] );
		return $current;
	}

	/** @return MetricCounts */
	private static function clean_category( string $category, mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $metric => $value ) {
			if ( is_string( $metric ) && is_int( $value ) && $value > 0 && self::allowed( $category, $metric ) ) {
				$clean[ $metric ] = min( self::MAX_COUNT, $value );
			}
		}
		return $clean;
	}

	/**
	 * @param MetricCounts $metrics
	 * @return MetricCounts
	 */
	private static function suppress_small( array $metrics, bool $gate_wizard ): array {
		$wizard_ready = ! $gate_wizard || ( $metrics['wizard_run'] ?? 0 ) >= self::MIN_GROUP_SIZE;
		return array_filter(
			$metrics,
			static fn ( int $value, string $metric ): bool => $value >= self::MIN_GROUP_SIZE && ( $wizard_ready || ! in_array( $metric, self::WIZARD_DERIVED, true ) ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	private static function allowed( string $category, string $metric ): bool {
		return match ( $category ) {
			'site'        => in_array( $metric, Analytics::SITE_METRICS, true ),
			'interaction' => in_array( $metric, InteractionEvents::METRICS, true ),
			default       => false,
		};
	}
}
