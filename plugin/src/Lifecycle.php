<?php

declare(strict_types=1);

namespace Hypertyr;

use Hypertyr\Admin\Welcome;
use Hypertyr\Analytics\Analytics;
use Hypertyr\Analytics\Reporter;
use Hypertyr\Authorship\Rights;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionStore;
use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Protect\AiProtection;
use Hypertyr\Protect\TdmRep;
use Hypertyr\Support\Settings;

/** @phpstan-import-type RightsMap from Rights */
final class Lifecycle {

	public const SCHEMA_OPTION    = 'hypertyr_schema';
	public const SCHEMA_VERSION   = 4;
	private const SITE_BATCH_SIZE = 500;

	public static function activate( bool $network_wide = false ): void {
		self::each_site(
			$network_wide,
			static function (): void {
				self::install_site();
				Analytics::record( 'plugin_activated' );
			}
		);
		Welcome::arm( $network_wide );
	}

	public static function deactivate( bool $network_wide = false ): void {
		self::each_site(
			$network_wide,
			static function (): void {
				Analytics::record( 'plugin_deactivated' );
				Reporter::flush( false );
				Jobs::unschedule_all();
			}
		);
	}

	private static function each_site( bool $network_wide, \Closure $task ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			$task();
			return;
		}
		foreach ( self::network_sites() as $site_id ) {
			self::run_for_site( (int) $site_id, $task );
		}
	}

	/** @return \Generator<int, int|string> */
	private static function network_sites(): \Generator {
		$query = array(
			'fields'     => 'ids',
			'network_id' => get_current_network_id(),
			'number'     => self::SITE_BATCH_SIZE,
			'offset'     => 0,
			'orderby'    => 'id',
			'order'      => 'ASC',
		);
		do {
			$sites = get_sites( $query );
			yield from $sites;
			$count            = count( $sites );
			$query['offset'] += $count;
		} while ( self::SITE_BATCH_SIZE === $count );
	}

	private static function run_for_site( int $site_id, \Closure $task ): void {
		switch_to_blog( $site_id );
		try {
			$task();
		} finally {
			restore_current_blog();
		}
	}

	public static function install_site(): void {
		$previous_schema = self::schema_version();
		$raw_settings    = get_option( Settings::OPTION, false );
		$settings        = is_array( $raw_settings ) ? $raw_settings : array();
		unset( $settings['verify_line'], $settings['ai_training_optout'] );
		if ( $previous_schema < self::SCHEMA_VERSION && self::has_existing_install( $previous_schema, $raw_settings ) ) {
			$settings = self::migrate_to_v4( $settings );
		}
		update_option( Settings::OPTION, $settings );
		TdmRep::flush_cache();
		EventQueue::install();
		Jobs::schedule_recurring();
		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
	}

	private static function has_existing_install( int $previous_schema, mixed $raw_settings ): bool {
		return $previous_schema > 0
			|| false !== $raw_settings
			|| false !== get_option( ConnectionStore::OPTION, false )
			|| array() !== Rights::labelled_ids();
	}

	// Because the earlier beta forced unentitled PROTECT off and defaulted signing on.
	/**
	 * @param array<mixed> $settings
	 * @return array<mixed>
	 */
	private static function migrate_to_v4( array $settings ): array {
		$entitled = Connection::effective_account()->can( 'protect' );
		$raw_mode = $settings['ai_protection'] ?? '';
		$mode     = $entitled
			? ( is_string( $raw_mode ) ? ( AiProtection::tryFrom( $raw_mode ) ?? AiProtection::Pictures ) : AiProtection::Pictures )
			: AiProtection::Off;

		Rights::freeze_missing( self::pre_upgrade_rights( $settings, $mode ) );

		$settings['ai_protection']           = $mode->value;
		$settings['signed_c2pa_declaration'] = false;
		$settings['invisible_mark']          = false;
		return $settings;
	}

	/**
	 * @param array<mixed> $settings
	 * @return RightsMap
	 */
	private static function pre_upgrade_rights( array $settings, AiProtection $mode ): array {
		$clean   = Settings::sanitize( $settings );
		$company = trim( $clean['company'] );
		return array(
			'company'            => '' === $company ? null : $company,
			'copyright'          => $clean['copyright_notice'],
			'ai_training_optout' => $mode->reserves_images(),
			'credit_role'        => $clean['credit_role'],
		);
	}

	public static function maybe_upgrade(): void {
		if ( self::schema_version() < self::SCHEMA_VERSION ) {
			self::install_site();
		}
	}

	private static function schema_version(): int {
		$raw = get_option( self::SCHEMA_OPTION, 0 );
		return is_numeric( $raw ) ? (int) $raw : 0;
	}

	public static function install_new_site( \WP_Site $site ): void {
		if ( ! is_plugin_active_for_network( plugin_basename( Support\PluginInfo::file() ) ) ) {
			return;
		}
		self::run_for_site( (int) $site->blog_id, self::install_site( ... ) );
	}
}
