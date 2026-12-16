<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PaidArtwork {

	private const PACK_SHA256   = '0d24abadd0e82c1a53401bc678ebd0f0d23c3d70be02406b33437bf7307419bc';
	private const ASSETS_SHA256 = '69c2c584ebdde756607875fb6009bfe208efa10416957ee37c2a6735b30d28be';
	private const LABEL         = '(?:human-generated|ai-generated|ai-modified)';
	private const COLOR         = '(?:black|white)(?:-50)?';

	public static function assert_manifest( VerifiedManifest $manifest ): void {
		$json = $manifest->canonical_assets_json();
		if ( 252 !== count( $manifest->assets() ) || 6020348 !== $manifest->pack_length || 47580 !== strlen( $json )
			|| ! hash_equals( self::PACK_SHA256, $manifest->pack_sha256 )
			|| ! hash_equals( self::ASSETS_SHA256, hash( 'sha256', $json ) ) ) {
			throw new BrandVerificationException( 'incomplete_pack', 'The paid artwork does not match the approved files.' );
		}
	}

	public static function bundled_image( string $id ): bool {
		if ( in_array( $id, array( DisplayArtwork::MENU, DisplayArtwork::LOGO, DisplayArtwork::MARK, DisplayArtwork::DETECT, DisplayArtwork::SAMPLE ), true ) ) {
			return true;
		}
		return 1 === preg_match( '~\Alabels/svg/([a-z0-9-]+)\.svg\z~', $id, $match )
			&& self::bundled_slug( $match[1] );
	}

	public static function bundled_slug( string $slug ): bool {
		$base = '(?:badge-(?:base|capsule)-' . self::LABEL . '-declared|badge-mark-declared|badge-arc-[1-3]-(?:lit|dim))';
		return 1 === preg_match( '~\A(?:' . self::LABEL . '|' . $base . ')-' . self::COLOR . '\z~', $slug )
			|| 1 === preg_match( '~\Abadge-' . self::LABEL . '-declared-black\z~', $slug );
	}
}
