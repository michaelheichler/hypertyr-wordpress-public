<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Brand\BrandVerificationException;

final class ArtworkSchedule {

	public const HOOK   = 'hypertyr_refresh_artwork';
	public const CANCEL = 'hypertyr_cancel_artwork';
	public const OPTION = 'hypertyr_artwork_consent';
	public const ERROR  = 'hypertyr_artwork_error';

	public static function current(): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Because a running download must see revocation from another request despite cached options.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::OPTION ) );
		if ( '' !== $wpdb->last_error ) {
			throw new BrandVerificationException( 'consent_unavailable', 'Cannot read artwork consent.' );
		}
		return is_string( $value ) ? $value : '';
	}

	public static function cancel(): bool {
		$disabled = 'off:' . bin2hex( random_bytes( 16 ) );
		$saved    = update_option( self::OPTION, $disabled, false );
		if ( ! $saved ) {
			$saved = delete_option( self::OPTION );
		}
		$cleared = wp_unschedule_hook( self::HOOK );
		return $saved && false !== $cleared && ! is_wp_error( $cleared );
	}
}
