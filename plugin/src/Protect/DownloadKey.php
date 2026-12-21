<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class DownloadKey {

	public const OPTION = 'hypertyr_download_key';

	public static function reference( string $purpose, string $value, bool $create = false ): ?string {
		$key = get_option( self::OPTION );
		if ( false === $key && $create ) {
			// Read back the winner because concurrent renders can initialize the site at the same time.
			add_option( self::OPTION, bin2hex( random_bytes( 32 ) ), '', false );
			$key = get_option( self::OPTION );
		}
		if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $key ) ) {
			return null;
		}
		return hash_hmac( 'sha256', $purpose . '|' . get_current_blog_id() . '|' . $value, $key );
	}
}
