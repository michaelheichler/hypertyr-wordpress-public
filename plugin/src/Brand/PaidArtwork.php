<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PaidArtwork {

	private const PACK_SHA256   = 'ea14abe80e94a9fe244aa270b0b27fc653a1505cec0f75d0d0ada7a8e50c4436';
	private const ASSETS_SHA256 = 'ba38beaae0ed711122c57c3fd033e02bd51c42c3a6015df521099f0d1287646f';
	private const LABEL         = '(?:human-generated|ai-generated|ai-modified)';
	private const COLOR         = '(?:black|white)(?:-50)?';

	public static function assert_manifest( VerifiedManifest $manifest ): void {
		$json = $manifest->canonical_assets_json();
		if ( 252 !== count( $manifest->assets() ) || 5894297 !== $manifest->pack_length || 47580 !== strlen( $json )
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
