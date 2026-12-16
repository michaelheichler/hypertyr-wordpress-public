<?php

declare(strict_types=1);

namespace Hypertyr\Events;

use Hypertyr\Analytics\Analytics;
use Hypertyr\Api\Client;

final class EventQueue {

	public const BATCH = 500;
	public const TYPES = array( 'label_set', 'label_removed', 'mislabel_kept', 'test_started', 'conflict_confirmed', 'connected', 'disconnected' );

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hypertyr_events';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				type varchar(32) NOT NULL,
				label_kind varchar(32) NOT NULL DEFAULT '',
				attachment_hash char(64) NOT NULL DEFAULT '',
				occurred_at datetime NOT NULL,
				PRIMARY KEY  (id)
			) {$charset};"
		);
		self::clear();
	}

	// Because individual activity events never leave automatically, record forwards only to opt-in analytics.
	public static function record( string $type, string $label_kind = '', string $attachment_hash = '' ): void {
		unset( $attachment_hash );
		Analytics::from_account_event( $type, $label_kind );
	}

	public static function pending(): int {
		global $wpdb;
		if ( ! self::has_table() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
	}

	// Because legacy queued events must not replay remotely, flush clears the table locally.
	public static function flush( ?Client $client = null ): int {
		unset( $client );
		self::clear();
		return 0;
	}

	public static function clear(): void {
		global $wpdb;
		if ( ! self::has_table() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
	}

	/**
	 * @param array{type: string, label_kind: string, attachment_hash: string, occurred_at: string} $row
	 * @return array<string, string>
	 */
	public static function payload( array $row ): array {
		return array_filter(
			array(
				'type'            => $row['type'],
				'label_kind'      => $row['label_kind'],
				'attachment_hash' => $row['attachment_hash'],
				'occurred_at'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['occurred_at'] . ' UTC' ) ),
			),
			static fn ( string $value ): bool => '' !== $value
		);
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
	}

	private static function has_table(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'esc_like' ) ) {
			return false;
		}
		$table = self::table();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
