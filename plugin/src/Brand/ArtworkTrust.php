<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ArtworkTrust {

	public static function current(): ?TrustProfile {
		$keys = self::reviewed_keys();
		return array() === $keys ? null : TrustProfile::paid( Keyring::from_hex( $keys ) );
	}

	/** @return array<string, string> */
	private static function reviewed_keys(): array {
		// Keep checkouts offline because they already include the full library.
		if ( ! UserLabelFiles::packaged() ) {
			return array();
		}
		return array(
			'wordpress-artwork-2026-01' => '7575f269af3dae1322f73a6a3dd87d64ddb158a3476f207f7ce90aab517917d9',
		);
	}
}
