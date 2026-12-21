<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

// Because Action Scheduler stays unloaded while an inactive plugin uninstalls.
final class JobPurge {

	public static function run(): void {
		global $wpdb;
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$logs    = $wpdb->prefix . 'actionscheduler_logs';
		$claims  = $wpdb->prefix . 'actionscheduler_claims';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		if ( ! self::exists( $actions ) || ! self::exists( $groups ) ) {
			return;
		}
		// Other plugins can use the same group or a similar hook. Our jobs always have both markers.
		$hooks = $wpdb->esc_like( Jobs::GROUP . '_' ) . '%';
		if ( self::exists( $claims ) ) {
			// A claim belongs to us only when every action in the batch belongs to us.
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE claim_id IN (
						SELECT a.claim_id FROM %i a LEFT JOIN %i g ON g.group_id = a.group_id
						WHERE a.claim_id > 0 GROUP BY a.claim_id
						HAVING COUNT(*) = SUM( CASE WHEN a.hook LIKE %s AND g.slug = %s THEN 1 ELSE 0 END )
					)',
					$claims,
					$actions,
					$groups,
					$hooks,
					Jobs::GROUP
				)
			);
		}
		if ( self::exists( $logs ) ) {
			$wpdb->query(
				$wpdb->prepare(
					'DELETE l FROM %i l INNER JOIN %i a ON a.action_id = l.action_id
					INNER JOIN %i g ON g.group_id = a.group_id WHERE a.hook LIKE %s AND g.slug = %s',
					$logs,
					$actions,
					$groups,
					$hooks,
					Jobs::GROUP
				)
			);
		}
		$wpdb->query(
			$wpdb->prepare(
				'DELETE a FROM %i a INNER JOIN %i g ON g.group_id = a.group_id WHERE a.hook LIKE %s AND g.slug = %s',
				$actions,
				$groups,
				$hooks,
				Jobs::GROUP
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				'DELETE g FROM %i g LEFT JOIN %i a ON a.group_id = g.group_id WHERE g.slug = %s AND a.action_id IS NULL',
				$groups,
				$actions,
				Jobs::GROUP
			)
		);
	}

	private static function exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
