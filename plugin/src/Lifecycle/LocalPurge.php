<?php

declare(strict_types=1);

namespace Hypertyr\Lifecycle;

use Hypertyr\Admin\PhpSecurityNotice;
use Hypertyr\Brand\BrandStorageLifecycle;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Protect\DownloadKey;
use Hypertyr\Wizard\UploaderPreference;
use Hypertyr\Wizard\WizardSession;

final class LocalPurge {

	public const SITE_CAPABILITY    = 'manage_options';
	public const NETWORK_CAPABILITY = 'manage_network_options';

	public static function required_capability( bool $network = false ): string {
		return $network && is_multisite() ? self::NETWORK_CAPABILITY : self::SITE_CAPABILITY;
	}

	public static function is_authorized( bool $network = false ): bool {
		if ( get_current_user_id() <= 0 ) {
			return false;
		}
		if ( ! current_user_can( self::required_capability( $network ) ) ) {
			return false;
		}
		return (bool) apply_filters( 'hypertyr_local_purge_allowed', true, $network );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function preview_site(): array {
		return LocalPurgePreview::site();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function preview_network(): array {
		if ( ! is_multisite() ) {
			return array( self::preview_site() );
		}
		$previews = array();
		foreach ( self::network_site_ids() as $site_id ) {
			$previews[] = self::run_on_site( $site_id, static fn (): array => self::preview_site() );
		}
		return $previews;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function purge_site(): array {
		if ( ! self::is_authorized( false ) ) {
			throw new \RuntimeException( 'Owner authorization is required to purge local hypertyr data.' );
		}
		return self::execute_site_purge( ! is_multisite() );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function purge_network(): array {
		if ( ! self::is_authorized( true ) ) {
			throw new \RuntimeException( 'Network owner authorization is required to purge hypertyr data across the network.' );
		}
		if ( ! is_multisite() ) {
			return array( self::execute_site_purge( true ) );
		}
		$results = array();
		foreach ( self::network_site_ids() as $site_id ) {
			$results[] = self::run_on_site( $site_id, static fn (): array => self::execute_site_purge( false ) );
		}
		UninstallRetention::clear_network_transients();
		delete_metadata( 'user', 0, PhpSecurityNotice::DISMISS_META, '', true );
		wp_cache_flush();
		return $results;
	}

	/**
	 * @param \Closure(): array<string, mixed> $callback
	 * @return array<string, mixed>
	 */
	private static function run_on_site( int $site_id, \Closure $callback ): array {
		switch_to_blog( $site_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function execute_site_purge( bool $clear_global_user_meta ): array {
		$site_id = get_current_blog_id();
		$before  = self::preview_site();
		do_action( 'hypertyr_before_local_purge_site', $site_id, $before );
		UninstallRetention::clean_site();
		self::purge_download_copies_and_attachment_meta();
		delete_option( DownloadKey::OPTION );
		BrandStorageLifecycle::purge_site();
		self::purge_all_hypertyr_post_meta();
		self::purge_all_hypertyr_options();
		self::purge_site_user_meta( $clear_global_user_meta );
		wp_cache_flush();
		do_action( 'hypertyr_after_local_purge_site', $site_id, $before );
		return $before;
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

	private static function purge_download_copies_and_attachment_meta(): void {
		foreach ( LocalPurgePreview::rendition_attachment_ids() as $attachment_id ) {
			DownloadRendition::delete_copies( $attachment_id );
			self::strip_hypertyr_attachment_meta( $attachment_id );
		}
	}

	private static function strip_hypertyr_attachment_meta( int $attachment_id ): void {
		$meta = wp_get_attachment_metadata( $attachment_id, true );
		if ( ! is_array( $meta ) || ! LocalPurgePreview::has_hypertyr_attachment_meta( $meta ) ) {
			return;
		}
		foreach ( LocalPurgePreview::ATTACHMENT_META_KEYS as $key ) {
			unset( $meta[ $key ] );
		}
		update_post_meta( $attachment_id, '_wp_attachment_metadata', $meta );
	}

	private static function purge_all_hypertyr_post_meta(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE meta_key LIKE %s',
				$wpdb->postmeta,
				$wpdb->esc_like( '_hypertyr_' ) . '%'
			)
		);
	}

	private static function purge_all_hypertyr_options(): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'hypertyr_' ) . '%'
			)
		);
	}

	private static function purge_site_user_meta( bool $clear_global_user_meta ): void {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix();
		delete_metadata( 'user', 0, $prefix . WizardSession::OPTION, '', true );
		delete_metadata( 'user', 0, $prefix . UploaderPreference::OPTION, '', true );
		if ( $clear_global_user_meta ) {
			delete_metadata( 'user', 0, PhpSecurityNotice::DISMISS_META, '', true );
		}
	}
}
