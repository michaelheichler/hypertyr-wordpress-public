<?php

declare(strict_types=1);

namespace Hypertyr\Lifecycle;

use Hypertyr\Admin\PhpFloorStore;
use Hypertyr\Admin\Welcome;
use Hypertyr\Analytics\AnalyticsQueue;
use Hypertyr\Analytics\InstallId;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Brand\BrandStorageLifecycle;
use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\WordPressStateStore;
use Hypertyr\Check\Certificates;
use Hypertyr\Config\ConfigStore;
use Hypertyr\ErrorReports\ErrorLog;
use Hypertyr\Connection\ConnectionStore;
use Hypertyr\Events\EventQueue;
use Hypertyr\Inspection\CaptureHint;
use Hypertyr\Jobs\ArtworkSchedule;
use Hypertyr\Jobs\JobPurge;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Lifecycle;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Protect\MatchingAutoFingerprint;
use Hypertyr\Protect\MatchingBudget;
use Hypertyr\Protect\PrivateCopies;
use Hypertyr\Protect\ProtectionService;
use Hypertyr\Support\ImageLocks;
use Hypertyr\Support\ImageWorkspace;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Support\Settings;
use Hypertyr\Wizard\WizardChecks;
use Hypertyr\Wizard\WizardImage;
use Hypertyr\Wizard\WizardSession;

final class UninstallRetention {

	private const CHECK_SUBMISSION_META     = '_hypertyr_check_submission';
	private const PENDING_CREDENTIALS_META  = '_hypertyr_pending_credentials';
	private const PROTECT_HASHES_META       = '_hypertyr_protect_hashes';
	private const MATCHING_FINGERPRINT_META = '_hypertyr_matching_fingerprint';
	private const MATCHING_DUPLICATES_META  = '_hypertyr_matching_duplicates';
	private const MATCHING_OPT_IN_META      = '_hypertyr_matching_opt_in';
	private const MATCHING_PENDING_OP_META  = '_hypertyr_matching_pending_op';
	private const MATCHING_PLAN_META        = '_hypertyr_matching_plan';

	public const PRESERVED_OPTIONS = array(
		Settings::OPTION,
		Lifecycle::SCHEMA_OPTION,
		Welcome::SEEN,
		WordPressStateStore::OPTION,
	);

	public const PRESERVED_POST_META = array(
		AttachmentState::LABEL_META,
		AttachmentState::TEST_META,
		AttachmentState::PROVENANCE_META,
		AttachmentState::CREDENTIALS_META,
		AttachmentState::AI_SIGNAL_META,
		AttachmentState::MISLABEL_META,
		Authorship::CREATOR_META,
		Authorship::IMAGE_CREDIT_META,
		Rights::META,
		CaptureHint::META,
		Certificates::PUBLICATION_META,
		self::PROTECT_HASHES_META,
		self::MATCHING_FINGERPRINT_META,
		self::MATCHING_DUPLICATES_META,
	);

	public const TEMPORARY_OPTIONS = array(
		ArtworkSchedule::OPTION,
		ArtworkSchedule::ERROR,
		ConnectionStore::OPTION,
		ProtectionService::OPTION,
		PrivateCopies::PENDING,
		AnalyticsQueue::OPTION,
		ErrorLog::OPTION,
		InstallId::OPTION,
		ConfigStore::OPTION,
		Welcome::OPTION,
		WithdrawnPills::SWEEP_CURSOR,
		WithdrawnPills::SWEEP_FAILED,
		LocalFiles::JOURNAL,
		MatchingBudget::LEDGER_OPTION,
		MatchingAutoFingerprint::GRANT_OPTION,
		PhpFloorStore::OPTION,
	);

	public const TEMPORARY_POST_META = array(
		AttachmentState::ATTEMPT_META,
		StepFailures::META,
		StepFailures::RETRY_META,
		self::CHECK_SUBMISSION_META,
		self::PENDING_CREDENTIALS_META,
		self::MATCHING_OPT_IN_META,
		self::MATCHING_PENDING_OP_META,
		self::MATCHING_PLAN_META,
		MatchingAutoFingerprint::AUTO_META,
		WizardSession::SESSION_META,
		WizardChecks::META,
		WizardChecks::REQUESTED_META,
		WizardChecks::OWNER_OVERRIDE_META,
		WizardImage::OUTCOME_META,
		WizardImage::FAILURES_META,
	);

	public static function run(): void {
		if ( ! is_multisite() ) {
			self::clean_site();
			return;
		}
		foreach ( self::network_site_ids() as $site_id ) {
			self::clean_network_site( $site_id );
		}
		self::clear_network_transients();
	}

	public static function clean_site(): void {
		ImageLocks::purge();
		ImageWorkspace::cleanup();
		self::clear_temporary_options();
		BrandStorageLifecycle::on_uninstall();
		self::clear_site_transients_and_locks();
		self::clear_wizard_sessions();
		self::clear_temporary_post_meta();
		self::clear_cron_hooks();
		JobPurge::run();
		EventQueue::drop();
		wp_cache_flush();
		do_action( 'hypertyr_uninstall_retained', get_current_blog_id() );
	}

	public static function clear_cron_hooks(): void {
		if ( ! is_int( wp_unschedule_hook( ArtworkSchedule::HOOK ) ) ) {
			throw new BrandVerificationException( 'cancel_failed', 'Could not remove scheduled artwork refreshes during uninstall.' );
		}
		$hooks = array_merge( array( Jobs::FLUSH_EVENTS, Jobs::ACCOUNT_CHECK ), self::scheduled_hypertyr_cron_hooks() );
		foreach ( array_values( array_unique( $hooks ) ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}

	/**
	 * @return list<string>
	 */
	public static function scheduled_hypertyr_cron_hooks(): array {
		if ( ! function_exists( '_get_cron_array' ) ) {
			return array();
		}
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return array();
		}
		$hooks = array();
		foreach ( $cron as $events ) {
			if ( is_array( $events ) ) {
				$hooks = array_merge( $hooks, self::matching_cron_hooks( $events ) );
			}
		}
		$hooks = array_values( array_unique( $hooks ) );
		sort( $hooks );
		return $hooks;
	}

	public static function clear_network_transients(): void {
		global $wpdb;
		if ( ! is_multisite() || ! is_string( $wpdb->sitemeta ) || '' === $wpdb->sitemeta ) {
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s',
				$wpdb->sitemeta,
				$wpdb->esc_like( '_site_transient_hypertyr_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_hypertyr_' ) . '%'
			)
		);
	}

	/**
	 * @return list<int>
	 */
	private static function network_site_ids(): array {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		$ids   = array();
		foreach ( $sites as $site_id ) {
			if ( is_numeric( $site_id ) ) {
				$ids[] = (int) $site_id;
			}
		}
		return $ids;
	}

	private static function clean_network_site( int $site_id ): void {
		switch_to_blog( $site_id );
		try {
			self::clean_site();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * @param array<int|string, mixed> $events
	 * @return list<string>
	 */
	private static function matching_cron_hooks( array $events ): array {
		$hooks = array();
		foreach ( array_keys( $events ) as $hook ) {
			if ( is_string( $hook ) && str_starts_with( $hook, 'hypertyr_' ) ) {
				$hooks[] = $hook;
			}
		}
		return $hooks;
	}

	private static function clear_temporary_options(): void {
		$filtered = apply_filters( 'hypertyr_uninstall_temporary_options', self::TEMPORARY_OPTIONS );
		$options  = is_array( $filtered ) ? $filtered : self::TEMPORARY_OPTIONS;
		foreach ( $options as $option ) {
			if ( is_string( $option ) && self::is_removable_option( $option ) ) {
				delete_option( $option );
			}
		}
	}

	private static function is_removable_option( string $option ): bool {
		return '' !== $option && ! in_array( $option, self::PRESERVED_OPTIONS, true );
	}

	private static function clear_site_transients_and_locks(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_hypertyr_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_hypertyr_' ) . '%',
				$wpdb->esc_like( 'hypertyr_lock_' ) . '%'
			)
		);
		if ( is_multisite() ) {
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_site_transient_hypertyr_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_hypertyr_' ) . '%'
			)
		);
	}

	private static function clear_wizard_sessions(): void {
		global $wpdb;
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . WizardSession::OPTION, '', true );
	}

	private static function clear_temporary_post_meta(): void {
		global $wpdb;
		$keys = self::temporary_post_meta_keys();
		if ( array() === $keys ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$params       = array_merge( array( $wpdb->postmeta ), $keys );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM %i WHERE meta_key IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$params
			)
		);
	}

	/**
	 * @return list<string>
	 */
	private static function temporary_post_meta_keys(): array {
		$filtered = apply_filters( 'hypertyr_uninstall_temporary_post_meta', self::TEMPORARY_POST_META );
		$raw      = is_array( $filtered ) ? $filtered : self::TEMPORARY_POST_META;
		$keys     = array();
		foreach ( $raw as $key ) {
			if ( is_string( $key ) && self::is_removable_post_meta( $key ) ) {
				$keys[] = $key;
			}
		}
		return array_values( array_unique( $keys ) );
	}

	private static function is_removable_post_meta( string $key ): bool {
		return str_starts_with( $key, '_hypertyr_' )
			&& ! in_array( $key, self::PRESERVED_POST_META, true );
	}
}
