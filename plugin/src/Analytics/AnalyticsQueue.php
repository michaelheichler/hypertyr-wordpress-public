<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

/**
 * @phpstan-type MetricCounts array<string, int>
 * @phpstan-type QueueCounts array{site: MetricCounts}
 * @phpstan-type ReportableCounts array{site?: MetricCounts}
 */
final class AnalyticsQueue {

	public const OPTION           = 'hypertyr_analytics_queue';
	public const MIN_GROUP_SIZE   = 5;
	public const MAX_COUNT        = 10000;
	public const MAX_REPORT_TOTAL = 50000;

	public static function increment( string $category, string $metric, int $delta = 1 ): void {
		if ( $delta <= 0 || 'site' !== $category || ! in_array( $metric, Analytics::SITE_METRICS, true ) ) {
			return;
		}
		$counts                    = self::counts();
		$current                   = $counts['site'][ $metric ] ?? 0;
		$counts['site'][ $metric ] = min( self::MAX_COUNT, $current + $delta );
		update_option( self::OPTION, $counts, false );
	}

	/** @return QueueCounts */
	public static function counts(): array {
		$stored = get_option( self::OPTION, array() );
		return array( 'site' => self::clean( is_array( $stored ) ? $stored['site'] ?? array() : array() ) );
	}

	public static function total(): int {
		return array_sum( self::counts()['site'] );
	}

	/** @return ReportableCounts */
	public static function reportable(): array {
		return self::filter( self::counts() );
	}

	public static function has_reportable(): bool {
		return array() !== self::reportable();
	}

	/**
	 * @param array<mixed> $counts
	 * @return ReportableCounts
	 */
	public static function filter( array $counts ): array {
		$metrics = self::clean( $counts['site'] ?? array(), self::MIN_GROUP_SIZE );
		return array() === $metrics ? array() : array( 'site' => $metrics );
	}

	// Because the backend caps each submission at 50000 events, split larger totals first.
	/**
	 * @param array<mixed> $reportable
	 * @return list<ReportableCounts>
	 */
	public static function chunks( array $reportable, int $max_total = self::MAX_REPORT_TOTAL ): array {
		$cap     = min( self::MAX_REPORT_TOTAL, max( self::MAX_COUNT, $max_total ) );
		$chunks  = array();
		$current = array();
		$total   = 0;
		foreach ( self::filter( $reportable )['site'] ?? array() as $metric => $count ) {
			if ( $total + $count > $cap ) {
				$chunks[] = array( 'site' => $current );
				$current  = array();
				$total    = 0;
			}
			$current[ $metric ] = $count;
			$total             += $count;
		}
		if ( array() !== $current ) {
			$chunks[] = array( 'site' => $current );
		}
		return $chunks;
	}

	// Because counts recorded during an HTTP send must survive, removal subtracts sent totals.
	/** @param array<mixed> $sent */
	public static function subtract( array $sent ): void {
		$counts = self::counts();
		foreach ( self::clean( $sent['site'] ?? array() ) as $metric => $delta ) {
			$remaining = ( $counts['site'][ $metric ] ?? 0 ) - $delta;
			if ( $remaining > 0 ) {
				$counts['site'][ $metric ] = $remaining;
			} else {
				unset( $counts['site'][ $metric ] );
			}
		}
		if ( array() === $counts['site'] ) {
			self::clear();
			return;
		}
		update_option( self::OPTION, $counts, false );
	}

	public static function clear(): void {
		delete_option( self::OPTION );
	}

	/** @return MetricCounts */
	private static function clean( mixed $raw, int $minimum = 1 ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$clean = array();
		foreach ( $raw as $metric => $value ) {
			if ( is_string( $metric ) && is_int( $value ) && $value >= $minimum && in_array( $metric, Analytics::SITE_METRICS, true ) ) {
				$clean[ $metric ] = min( self::MAX_COUNT, $value );
			}
		}
		return $clean;
	}
}
