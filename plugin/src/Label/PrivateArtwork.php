<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\PackLimits;
use Hypertyr\Brand\PrivateFileOps;
use Hypertyr\Brand\UserLabelFiles;

final class PrivateArtwork {

	private const INVENTORY_SHA256 = '561133e5c94e2e87bf4c35da451a3f9768c15d194f3cb0949293c5b4f92500e6';

	/** @var array<string, array<int|string, string>>|null */
	private static ?array $hashes = null;

	public static function verify( string $path, string $slug, int|string $height ): string {
		try {
			if ( ! UserLabelFiles::packaged() && null === self::$hashes ) {
				$json = PrivateFileOps::read_bounded_regular_file( __DIR__ . '/private-artwork.json', PackLimits::MAX_ASSET_BYTES );
				if ( ! hash_equals( self::INVENTORY_SHA256, hash( 'sha256', $json ) ) ) {
					throw RenderArtwork::missing();
				}
				/** @var array<string, array<int|string, string>> $hashes */
				$hashes       = json_decode( $json, true );
				self::$hashes = $hashes;
			}
			$expected = UserLabelFiles::packaged()
				? UserLabelFiles::digest( "labels/raster/{$slug}@{$height}.png" )
				: ( self::$hashes[ $slug ][ $height ] ?? null );
			if ( null === $expected || realpath( $path ) !== $path ) {
				throw RenderArtwork::missing();
			}
			$bytes = PrivateFileOps::read_bounded_regular_file( $path, PackLimits::MAX_ASSET_BYTES );
			if ( ! hash_equals( $expected, hash( 'sha256', $bytes ) ) ) {
				throw RenderArtwork::missing();
			}
			return $bytes;
		} catch ( BrandVerificationException ) {
			throw RenderArtwork::missing();
		}
	}
}
