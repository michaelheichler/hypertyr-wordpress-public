<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class AssetPathRules {

	private const GENERAL_ID_PATTERN = '/\A(?:[a-z0-9][a-z0-9@-]*\/)+[a-z0-9][a-z0-9@-]*\.(svg|png|jpg|json)\z/';
	private const SVG_ID_PATTERN     = '/\A(?:brand|labels\/svg)\/[a-z0-9][a-z0-9@-]*\.svg\z/';
	private const PNG_ID_PATTERN     = '/\Alabels\/raster\/[a-z0-9][a-z0-9@-]*\.png\z/';
	private const SAMPLE_JPG_ID      = 'preview/sample.jpg';
	private const QR_CELL_JSON_ID    = 'labels/qr-cell.json';

	private const VARIANT_MIMES = array(
		'svg'  => 'image/svg+xml',
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'json' => 'application/json',
	);

	public static function assert_valid_id( string $id ): string {
		$length = strlen( $id );
		if ( 0 === $length || $length > PackLimits::MAX_ASSET_ID_BYTES ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Asset path length is outside allowed bounds.' );
		}
		if ( 1 !== preg_match( self::GENERAL_ID_PATTERN, $id, $matches ) ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Asset path contains disallowed characters or segments.' );
		}
		$variant = $matches[1];
		if ( ! self::matches_allowed_location( $id, $variant ) ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Asset path is outside approved directories.' );
		}
		return $variant;
	}

	public static function validate( string $id, string $variant, string $mime ): void {
		$expected_variant = self::assert_valid_id( $id );
		if ( $variant !== $expected_variant ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Asset variant does not match path extension.' );
		}
		$expected_mime = self::VARIANT_MIMES[ $expected_variant ] ?? null;
		if ( null === $expected_mime || $mime !== $expected_mime ) {
			throw new BrandVerificationException( 'invalid_asset_path', 'Asset MIME type does not match approved variant.' );
		}
	}

	private static function matches_allowed_location( string $id, string $variant ): bool {
		return match ( $variant ) {
			'svg'   => 1 === preg_match( self::SVG_ID_PATTERN, $id ),
			'png'   => 1 === preg_match( self::PNG_ID_PATTERN, $id ),
			'jpg'   => self::SAMPLE_JPG_ID === $id,
			'json'  => self::QR_CELL_JSON_ID === $id,
			default => false,
		};
	}
}
