<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

// Because uninstall clears only InstallId::OPTION, store deferred forget inside it.
final class InstallId {

	public const OPTION = 'hypertyr_install_id';

	public static function existing(): string {
		$raw = get_option( self::OPTION, '' );
		$id  = is_array( $raw ) ? ( $raw['id'] ?? '' ) : $raw;
		return is_string( $id ) && wp_is_uuid( $id, 4 ) ? $id : '';
	}

	public static function forget_pending(): bool {
		$raw = get_option( self::OPTION, '' );
		return is_array( $raw ) && ! empty( $raw['forget_pending'] ) && '' !== self::existing();
	}

	public static function mark_forget_pending(): void {
		$id = self::existing();
		if ( '' !== $id ) {
			update_option(
				self::OPTION,
				array(
					'id'             => $id,
					'forget_pending' => true,
				),
				false
			);
		}
	}

	public static function forget(): void {
		delete_option( self::OPTION );
	}
}
