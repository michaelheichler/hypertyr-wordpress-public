<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Jobs\Jobs;
use Hypertyr\Support\Settings;

final class MatchingAutoGrantStore {

	public const GRANT_OPTION    = 'hypertyr_matching_auto_grant';
	public const AUTO_META       = '_hypertyr_matching_auto_grant';
	public const SCHEMA_VERSION  = 1;
	public const MAX_PENDING_IDS = 500;
	private static bool $syncing = false;

	public static function is_syncing_setting(): bool {
		return self::$syncing;
	}

	public static function str( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	public static function num( mixed $value, int $fallback = 0 ): int {
		return is_int( $value ) ? $value : ( is_numeric( $value ) ? (int) $value : $fallback );
	}

	/** @return array<string, mixed>|null */
	public static function read_grant(): ?array {
		$raw = get_option( self::GRANT_OPTION, array() );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$reason = self::str( $raw['paused_reason'] ?? '' );
		return array(
			'version'       => self::SCHEMA_VERSION,
			'active'        => ! empty( $raw['active'] ),
			'site_id'       => self::str( $raw['site_id'] ?? '' ),
			'connected_at'  => self::num( $raw['connected_at'] ?? 0 ),
			'granted_by'    => self::num( $raw['granted_by'] ?? 0 ),
			'granted_at'    => self::num( $raw['granted_at'] ?? 0 ),
			'generation'    => self::str( $raw['generation'] ?? '' ),
			'paused_reason' => '' !== $reason ? $reason : null,
			'paused_at'     => self::num( $raw['paused_at'] ?? 0 ),
			'pending_ids'   => self::clean_ids( $raw['pending_ids'] ?? array() ),
		);
	}

	/** @param array<string, mixed> $grant */
	public static function write_grant( array $grant ): bool {
		$reason  = self::str( $grant['paused_reason'] ?? '' );
		$payload = array(
			'version'       => self::SCHEMA_VERSION,
			'active'        => ! empty( $grant['active'] ),
			'site_id'       => self::str( $grant['site_id'] ?? '' ),
			'connected_at'  => max( 0, self::num( $grant['connected_at'] ?? 0 ) ),
			'granted_by'    => max( 0, self::num( $grant['granted_by'] ?? 0 ) ),
			'granted_at'    => max( 0, self::num( $grant['granted_at'] ?? 0 ) ),
			'generation'    => self::str( $grant['generation'] ?? '' ),
			'paused_reason' => '' !== $reason ? $reason : null,
			'paused_at'     => max( 0, self::num( $grant['paused_at'] ?? 0 ) ),
			'pending_ids'   => self::clean_ids( $grant['pending_ids'] ?? array() ),
		);
		$current = get_option( self::GRANT_OPTION, array() );
		return $current === $payload || (bool) update_option( self::GRANT_OPTION, $payload, false );
	}

	/**
	 * @param array<string, mixed>|null $grant
	 * @return list<int>
	 */
	public static function pending_ids( ?array $grant ): array {
		return null === $grant ? array() : self::clean_ids( $grant['pending_ids'] ?? array() );
	}

	public static function add_pending( int $attachment_id ): bool {
		$grant = self::read_grant();
		if ( null === $grant || $attachment_id <= 0 ) {
			return false;
		}
		$ids = self::clean_ids( $grant['pending_ids'] );
		if ( in_array( $attachment_id, $ids, true ) ) {
			return true;
		}
		if ( count( $ids ) >= self::MAX_PENDING_IDS ) {
			return false;
		}
		$ids[]                = $attachment_id;
		$grant['pending_ids'] = $ids;
		return self::write_grant( $grant );
	}

	public static function remove_pending( int $attachment_id ): void {
		$grant = self::read_grant();
		if ( null === $grant || $attachment_id <= 0 ) {
			return;
		}
		$before = self::clean_ids( $grant['pending_ids'] );
		$after  = array_values( array_filter( $before, static fn ( int $id ): bool => $id !== $attachment_id ) );
		if ( $before === $after ) {
			return;
		}
		$grant['pending_ids'] = $after;
		self::write_grant( $grant );
	}

	/** @param array<string, mixed> $record */
	public static function save_attachment_meta( int $attachment_id, array $record ): void {
		update_post_meta(
			$attachment_id,
			self::AUTO_META,
			array(
				'version'        => self::SCHEMA_VERSION,
				'site_id'        => self::str( $record['site_id'] ?? '' ),
				'generation'     => self::str( $record['generation'] ?? '' ),
				'grant_id'       => self::str( $record['grant_id'] ?? '' ),
				'granted_by'     => max( 0, self::num( $record['granted_by'] ?? 0 ) ),
				'actor_id'       => max( 0, self::num( $record['actor_id'] ?? 0 ) ),
				'file_hash'      => self::str( $record['file_hash'] ?? '' ),
				'reservation_id' => self::str( $record['reservation_id'] ?? '' ),
				'units'          => max( 1, self::num( $record['units'] ?? 1, 1 ) ),
				'queued_at'      => max( 0, self::num( $record['queued_at'] ?? time(), time() ) ),
			)
		);
	}

	/** @return array<string, int|string>|null */
	public static function read_attachment_meta( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::AUTO_META, true );
		if ( ! is_array( $raw ) || self::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$site_id        = self::str( $raw['site_id'] ?? '' );
		$generation     = self::str( $raw['generation'] ?? '' );
		$file_hash      = self::str( $raw['file_hash'] ?? '' );
		$reservation_id = self::str( $raw['reservation_id'] ?? '' );
		$actor_id       = is_int( $raw['actor_id'] ?? null ) ? $raw['actor_id'] : 0;
		if ( '' === $site_id || '' === $generation || '' === $file_hash || '' === $reservation_id || $actor_id <= 0 ) {
			return null;
		}
		return array(
			'version'        => self::SCHEMA_VERSION,
			'site_id'        => $site_id,
			'generation'     => $generation,
			'grant_id'       => self::str( $raw['grant_id'] ?? '' ),
			'granted_by'     => is_int( $raw['granted_by'] ?? null ) ? $raw['granted_by'] : 0,
			'actor_id'       => $actor_id,
			'file_hash'      => $file_hash,
			'reservation_id' => $reservation_id,
			'units'          => max( 1, is_int( $raw['units'] ?? null ) ? $raw['units'] : 1 ),
			'queued_at'      => is_int( $raw['queued_at'] ?? null ) ? $raw['queued_at'] : 0,
		);
	}

	public static function clear_attachment_meta( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::AUTO_META );
	}

	/** @param list<int> $attachment_ids */
	public static function cancel_pending_attachments( array $attachment_ids ): void {
		foreach ( $attachment_ids as $cid ) {
			$meta = self::read_attachment_meta( $cid );
			self::clear_attachment_meta( $cid );
			self::cancel_matching_auto_opt_in( $cid, null !== $meta ? self::str( $meta['grant_id'] ?? '' ) : '' );
		}
	}

	public static function cancel_matching_auto_opt_in( int $attachment_id, string $expected_grant_id = '' ): void {
		$opt_in = MatchingStore::read_opt_in_fresh( $attachment_id );
		if ( null === $opt_in || 'auto' !== $opt_in['source'] ) {
			return;
		}
		if ( '' !== $expected_grant_id && '' !== $opt_in['grant_id'] && ! hash_equals( $expected_grant_id, $opt_in['grant_id'] ) ) {
			return;
		}
		MatchingStore::clear_opt_in( $attachment_id, '' !== $expected_grant_id ? $expected_grant_id : null );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Jobs::INDEX_HASHES, array( $attachment_id ), Jobs::GROUP );
		}
	}

	public static function disable_setting_flag(): void {
		$raw = get_option( Settings::OPTION, array() );
		if ( ! is_array( $raw ) || empty( $raw['matching_auto_fingerprint'] ) ) {
			return;
		}
		$raw['matching_auto_fingerprint'] = false;
		self::$syncing                    = true;
		try {
			update_option( Settings::OPTION, $raw );
		} finally {
			self::$syncing = false;
		}
	}

	/** @return list<int> */
	private static function clean_ids( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$ids = array();
		foreach ( $raw as $item ) {
			if ( is_int( $item ) && $item > 0 ) {
				$ids[ $item ] = $item;
			}
		}
		return array_values( $ids );
	}
}
