<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class UserLabelFiles {

	private const INDEX = __DIR__ . '/user-labels.json';
	private const SHA   = '137d6885402abb1e712c76cd84d088860b7dd663947d2b13210fe3e49f64db96';

	/** @var array<string, string>|null */
	private static ?array $digests = null;

	public static function packaged(): bool {
		return is_file( self::INDEX );
	}

	public static function digest( string $id ): ?string {
		if ( null === self::$digests ) {
			$json = PrivateFileOps::read_bounded_regular_file( self::INDEX, PackLimits::MAX_ASSET_BYTES );
			if ( ! hash_equals( self::SHA, hash( 'sha256', $json ) ) ) {
				throw new BrandVerificationException( 'invalid_inventory', 'The user label inventory differs from the original.' );
			}
			/** @var array<string, string> $digests */
			$digests       = json_decode( $json, true );
			self::$digests = $digests;
		}
		return self::$digests[ $id ] ?? null;
	}
}
