<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Connection\ConnectionStore;
use Hypertyr\Support\Settings;

final class MatchingAutoHooks {

	public static function register(): void {
		add_action( 'add_attachment', array( self::class, 'on_add_attachment' ), 20, 1 );
		add_action( 'hypertyr_key_rejected', array( self::class, 'on_key_rejected' ), 10, 0 );
		add_action( 'update_option_' . ConnectionStore::OPTION, array( self::class, 'on_connection_updated' ), 10, 0 );
		add_action( 'delete_option_' . ConnectionStore::OPTION, array( self::class, 'on_connection_deleted' ), 10, 0 );
		add_action( 'update_option_' . Settings::OPTION, array( self::class, 'on_settings_updated' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( self::class, 'on_settings_added' ), 10, 2 );
		add_filter( 'hypertyr_uninstall_temporary_options', array( self::class, 'filter_uninstall_options' ) );
		add_filter( 'hypertyr_uninstall_temporary_post_meta', array( self::class, 'filter_uninstall_post_meta' ) );
	}

	public static function on_add_attachment( int $attachment_id ): void {
		MatchingAutoFingerprint::enqueue_future_upload( $attachment_id );
	}

	public static function on_key_rejected(): void {
		MatchingAutoFingerprint::revoke( MatchingError::KEY_REVOKED );
	}

	public static function on_connection_deleted(): void {
		MatchingAutoFingerprint::revoke( 'disconnected' );
	}

	public static function on_connection_updated(): void {
		$grant = MatchingAutoGrantStore::read_grant();
		if ( null === $grant || ! $grant['active'] ) {
			return;
		}
		if ( ! MatchingAutoFingerprint::is_active( MatchingAutoGrantStore::str( $grant['site_id'] ?? '' ) ) ) {
			MatchingAutoFingerprint::revoke( 'connection_changed' );
		}
	}

	public static function on_settings_added( string $option, mixed $value ): void {
		self::on_settings_updated( array(), $value );
	}

	public static function on_settings_updated( mixed $old_value, mixed $new_value ): void {
		if ( MatchingAutoGrantStore::is_syncing_setting() ) {
			return;
		}
		$old_auto    = is_array( $old_value ) && ! empty( $old_value['matching_auto_fingerprint'] );
		$new_auto    = is_array( $new_value ) && ! empty( $new_value['matching_auto_fingerprint'] );
		$new_monthly = is_array( $new_value ) ? MatchingBudget::clamp_monthly_limit( MatchingAutoGrantStore::num( $new_value['matching_monthly_limit'] ?? 0 ) ) : 0;
		if ( ! $new_auto || $new_monthly <= 0 ) {
			if ( null !== MatchingAutoGrantStore::read_grant() ) {
				MatchingAutoFingerprint::revoke( 'disabled' );
			}
			return;
		}
		if ( ! $old_auto ) {
			$actor = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			MatchingAutoFingerprint::authorize( $actor );
			return;
		}
		if ( ! MatchingAutoFingerprint::is_active() ) {
			MatchingAutoFingerprint::revoke( 'authorization_required' );
		}
	}

	/**
	 * @param array<int, string> $options
	 * @return array<int, string>
	 */
	public static function filter_uninstall_options( array $options ): array {
		$options[] = MatchingBudget::LEDGER_OPTION;
		$options[] = MatchingAutoFingerprint::GRANT_OPTION;
		return $options;
	}

	/**
	 * @param array<int, string> $keys
	 * @return array<int, string>
	 */
	public static function filter_uninstall_post_meta( array $keys ): array {
		$keys[] = MatchingAutoFingerprint::AUTO_META;
		return $keys;
	}
}
