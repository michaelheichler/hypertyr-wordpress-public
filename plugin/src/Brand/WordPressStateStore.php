<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Jobs\ArtworkSchedule;

final class WordPressStateStore implements SiteStateStore {

	public const OPTION = 'hypertyr_brand_state';

	private readonly \Closure $clock;

	/**
	 * @param (\Closure(): int)|null $clock
	 */
	public function __construct(
		?\Closure $clock = null
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	// Because direct wp_options reads bypass stale notoptions and alloptions caches without evicting them.
	public function read_snapshot( int $site_id ): StateSnapshot {
		WordPressSiteLock::assert_current_site( $site_id );
		$wpdb = self::require_wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because replay checks must read committed database rows.
		$raw = $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION )
		);
		if ( null === $raw ) {
			return new StateSnapshot( SiteBrandState::empty( $site_id ), null );
		}
		if ( ! is_string( $raw ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand state option value is not a string.' );
		}
		$decoded = self::decode_option_value( $raw );
		return new StateSnapshot( SiteBrandState::from_array( $decoded, $site_id ), $raw );
	}

	// Because a single lock-fenced CAS SQL statement plus token expiry prevents stale writers from committing.
	public function commit_under_lock( StateSnapshot $expected, SiteBrandState $next, string $lock_token ): void {
		$site_id = $next->site_id;
		if ( $expected->state->site_id !== $site_id ) {
			throw new BrandVerificationException( 'site_mismatch', 'Expected and next brand states belong to different sites.' );
		}
		WordPressSiteLock::assert_current_site( $site_id );
		$this->assert_token_active( $site_id, $lock_token );
		$wpdb      = self::require_wpdb();
		$next_json = self::encode_state( $next );
		if ( null === $expected->raw_value ) {
			$this->insert_fenced( $wpdb, $next_json, $lock_token );
			WordPressSiteLock::flush_option_caches( self::OPTION );
			return;
		}
		if ( $next_json === $expected->raw_value ) {
			$this->assert_db_lock_matches( $wpdb, $lock_token );
			return;
		}
		$this->update_fenced_cas( $expected->raw_value, $next_json, $lock_token );
		WordPressSiteLock::flush_option_caches( self::OPTION );
	}

	public function commit_download_under_lock( StateSnapshot $expected, SiteBrandState $next, string $lock_token, ArtworkDownload $download ): void {
		if ( $expected->state->site_id !== $next->site_id ) {
			throw new BrandVerificationException( 'site_mismatch', 'The artwork belongs to another site.' );
		}
		WordPressSiteLock::assert_current_site( $next->site_id );
		$wpdb = self::require_wpdb();
		$json = self::encode_state( $next );
		$this->assert_token_active( $next->site_id, $lock_token );
		$download->assert_current();
		$result = null === $expected->raw_value
			? self::insert_download( $wpdb, $json, $lock_token, $download->token )
			: self::replace_download( $wpdb, $expected->raw_value, $json, $lock_token, $download->token );
		self::assert_download_committed( $result, $download );
		WordPressSiteLock::flush_option_caches( self::OPTION );
	}

	private static function assert_download_committed( int|bool $result, ArtworkDownload $download ): void {
		if ( false === $result ) {
			throw new BrandVerificationException( 'write_failed', 'Could not save the downloaded artwork state.' );
		}
		if ( 1 !== $result ) {
			$download->assert_current();
			throw new BrandVerificationException( 'lock_contention', 'The artwork lock or previous state changed.' );
		}
	}

	private static function insert_download( \wpdb $wpdb, string $json, string $lock, string $consent ): int|bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Because cancellation can arrive after the last PHP check.
		return $wpdb->query(
			(string) $wpdb->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload)
				SELECT %s, %s, 'off' FROM %i AS l
				LEFT JOIN %i AS c ON c.option_name = %s
				WHERE l.option_name = %s AND BINARY l.option_value = %s
				AND BINARY COALESCE(c.option_value, '') = %s",
				$wpdb->options,
				self::OPTION,
				$json,
				$wpdb->options,
				$wpdb->options,
				ArtworkSchedule::OPTION,
				WordPressSiteLock::LOCK_NAME,
				$lock,
				$consent
			)
		);
	}

	private static function replace_download( \wpdb $wpdb, string $previous, string $json, string $lock, string $consent ): int|bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Because replacement requires the original consent, site lock and previous state in one write.
		return $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i AS s INNER JOIN %i AS l ON l.option_name = %s AND BINARY l.option_value = %s
				LEFT JOIN %i AS c ON c.option_name = %s
				SET s.option_value = %s, s.autoload = 'off'
				WHERE s.option_name = %s AND BINARY s.option_value = %s
				AND BINARY COALESCE(c.option_value, '') = %s",
				$wpdb->options,
				$wpdb->options,
				WordPressSiteLock::LOCK_NAME,
				$lock,
				$wpdb->options,
				ArtworkSchedule::OPTION,
				$json,
				self::OPTION,
				$previous,
				$consent
			)
		);
	}

	public function delete_under_lock( int $site_id, string $lock_token ): void {
		WordPressSiteLock::assert_current_site( $site_id );
		$this->assert_token_active( $site_id, $lock_token );
		$wpdb = self::require_wpdb();
		$this->assert_db_lock_matches( $wpdb, $lock_token );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because site purge deletes state only while lock ownership matches.
		$result = $wpdb->query(
			(string) $wpdb->prepare(
				'DELETE `s` FROM %i AS `s` INNER JOIN %i AS `l` ON `l`.`option_name` = %s AND `l`.`option_value` = %s WHERE `s`.`option_name` = %s',
				$wpdb->options,
				$wpdb->options,
				WordPressSiteLock::LOCK_NAME,
				$lock_token,
				self::OPTION
			)
		);
		WordPressSiteLock::flush_option_caches( self::OPTION );
		if ( false === $result ) {
			throw new BrandVerificationException( 'write_failed', 'Could not delete site brand state option.' );
		}
		if ( 0 === (int) $result ) {
			$this->assert_token_active( $site_id, $lock_token );
			$this->assert_db_lock_matches( $wpdb, $lock_token );
		}
	}

	private function assert_token_active( int $site_id, string $lock_token ): void {
		if ( ! WordPressSiteLock::is_valid_active_token( $lock_token, $site_id, ( $this->clock )() ) ) {
			throw new BrandVerificationException( 'lock_contention', 'Site brand lock token is invalid or expired.' );
		}
	}

	private function insert_fenced( \wpdb $wpdb, string $next_json, string $lock_token ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because first-state insert must atomically require lock ownership and absence.
		$result = $wpdb->query(
			(string) $wpdb->prepare(
				"INSERT IGNORE INTO %i ( `option_name`, `option_value`, `autoload` ) SELECT %s, %s, 'off' FROM ( SELECT `option_value` FROM %i WHERE `option_name` = %s AND `option_value` = %s LIMIT 1 ) AS `hypertyr_lock_guard`",
				$wpdb->options,
				self::OPTION,
				$next_json,
				$wpdb->options,
				WordPressSiteLock::LOCK_NAME,
				$lock_token
			)
		);
		if ( false === $result ) {
			throw new BrandVerificationException( 'write_failed', 'Database error while inserting site brand state.' );
		}
		if ( 1 !== (int) $result ) {
			throw new BrandVerificationException( 'lock_contention', 'Site brand lock was lost or another writer committed first.' );
		}
	}

	private function update_fenced_cas( string $expected_raw, string $next_json, string $lock_token ): void {
		$wpdb = self::require_wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because compare-and-swap update requires both lock token and prior state match.
		$result = $wpdb->query(
			(string) $wpdb->prepare(
				"UPDATE %i AS `s` INNER JOIN %i AS `l` ON `l`.`option_name` = %s AND `l`.`option_value` = %s SET `s`.`option_value` = %s, `s`.`autoload` = 'off' WHERE `s`.`option_name` = %s AND `s`.`option_value` = %s",
				$wpdb->options,
				$wpdb->options,
				WordPressSiteLock::LOCK_NAME,
				$lock_token,
				$next_json,
				self::OPTION,
				$expected_raw
			)
		);
		if ( false === $result ) {
			throw new BrandVerificationException( 'write_failed', 'Database error while updating site brand state.' );
		}
		if ( 1 !== (int) $result ) {
			throw new BrandVerificationException( 'lock_contention', 'Site brand lock expired or state changed before commit.' );
		}
	}

	private function assert_db_lock_matches( \wpdb $wpdb, string $lock_token ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because lock fencing reads the live database row.
		$held = $wpdb->get_var(
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, WordPressSiteLock::LOCK_NAME )
		);
		if ( ! is_string( $held ) || ! hash_equals( $held, $lock_token ) ) {
			throw new BrandVerificationException( 'lock_contention', 'Site brand lock ownership was lost before state mutation.' );
		}
	}

	private static function require_wpdb(): \wpdb {
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			throw new BrandVerificationException( 'write_failed', 'WordPress database connection is unavailable for site brand state.' );
		}
		return $wpdb;
	}

	/**
	 * @return array<mixed>
	 */
	private static function decode_option_value( string $raw ): array {
		try {
			$decoded = json_decode( $raw, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand state option JSON is malformed.' );
		}
		if ( ! is_array( $decoded ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand state option must decode to an object.' );
		}
		return $decoded;
	}

	private static function encode_state( SiteBrandState $state ): string {
		try {
			return json_encode( $state->to_array(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'write_failed', 'Could not encode site brand state.' );
		}
	}
}
