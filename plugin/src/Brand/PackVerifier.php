<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class PackVerifier {

	public function __construct(
		private readonly Ed25519Verifier $signature_verifier,
		private readonly ManifestParser $manifest_parser,
		private readonly AssetContentValidator $content_validator
	) {}

	public static function create(): self {
		return new self(
			new Ed25519Verifier(),
			new ManifestParser(),
			AssetContentValidator::create()
		);
	}

	public function verify_header( string $header_bytes, TrustProfile $profile ): VerifiedManifest {
		$length = strlen( $header_bytes );
		if ( $length < PackLimits::MIN_HEADER_BYTES || $length > PackLimits::MAX_HEADER_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Pack header length is outside allowed bounds.' );
		}
		$manifest_length = self::read_manifest_length( substr( $header_bytes, 0, PackLimits::HEADER_LENGTH_BYTES ) );
		$expected_length = PackLimits::HEADER_LENGTH_BYTES + $manifest_length + PackLimits::SIGNATURE_BYTES;
		if ( $length !== $expected_length ) {
			throw new BrandVerificationException( 'invalid_header', 'Pack header length does not match declared manifest byte count.' );
		}
		$manifest_bytes = substr( $header_bytes, PackLimits::HEADER_LENGTH_BYTES, $manifest_length );
		$signature      = substr( $header_bytes, PackLimits::HEADER_LENGTH_BYTES + $manifest_length, PackLimits::SIGNATURE_BYTES );
		return $this->verify_header_parts( $manifest_bytes, $signature, $profile );
	}

	public function verify_header_parts( string $manifest_bytes, string $signature, TrustProfile $profile ): VerifiedManifest {
		if ( ! $this->signature_verifier->is_available() ) {
			throw new BrandVerificationException( 'crypto_unavailable', 'Ed25519 signature verification is unavailable on this PHP runtime.' );
		}
		if ( PackLimits::SIGNATURE_BYTES !== strlen( $signature ) ) {
			throw new BrandVerificationException( 'invalid_header', 'Detached Ed25519 signature must be exactly 64 bytes.' );
		}
		$key_id     = $this->manifest_parser->extract_key_id( $manifest_bytes );
		$public_key = $profile->keyring()->resolve( $key_id );
		$this->signature_verifier->verify( $signature, $manifest_bytes, $public_key );
		$manifest = $this->manifest_parser->parse_verified( $manifest_bytes, $signature );
		$profile->assert_matches_manifest( $manifest );
		return $manifest;
	}

	public function verify_pack_bytes( string $pack_bytes, TrustProfile $profile ): VerifiedPack {
		$total = strlen( $pack_bytes );
		if ( $total < PackLimits::MIN_HEADER_BYTES || $total > PackLimits::MAX_FILE_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Pack byte length is outside allowed bounds.' );
		}
		$manifest_length = self::read_manifest_length( substr( $pack_bytes, 0, PackLimits::HEADER_LENGTH_BYTES ) );
		$header_length   = PackLimits::HEADER_LENGTH_BYTES + $manifest_length + PackLimits::SIGNATURE_BYTES;
		if ( $header_length > $total ) {
			throw new BrandVerificationException( 'invalid_header', 'Pack is truncated inside the signed header.' );
		}
		$manifest = $this->verify_header( substr( $pack_bytes, 0, $header_length ), $profile );
		return $this->verify_payload( $manifest, substr( $pack_bytes, $header_length ) );
	}

	public function verify_payload( VerifiedManifest $manifest, string $payload_bytes ): VerifiedPack {
		if ( strlen( $payload_bytes ) !== $manifest->pack_length ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Payload byte length does not match signed manifest pack_length.' );
		}
		if ( ! hash_equals( $manifest->pack_sha256, hash( 'sha256', $payload_bytes ) ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Payload SHA-256 does not match signed manifest pack_sha256.' );
		}
		$offset = 0;
		$files  = array();
		foreach ( $manifest->assets() as $asset ) {
			$slice   = substr( $payload_bytes, $offset, $asset->length );
			$offset += $asset->length;
			$this->verify_asset_slice( $asset, $slice );
			$files[ $asset->id ] = $slice;
		}
		if ( $offset !== $manifest->pack_length ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Verified asset slices did not consume exact payload length.' );
		}
		return new VerifiedPack( $manifest, $files );
	}

	/**
	 * @param resource $stream
	 */
	public function verify_payload_stream( VerifiedManifest $manifest, $stream ): VerifiedPack {
		$pack_hash = hash_init( 'sha256' );
		$files     = array();
		foreach ( $manifest->assets() as $asset ) {
			$slice = self::read_exact_bytes( $stream, $asset->length );
			hash_update( $pack_hash, $slice );
			$this->verify_asset_slice( $asset, $slice );
			$files[ $asset->id ] = $slice;
		}
		$trailing = fread( $stream, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( false === $trailing || '' !== $trailing ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Pack stream contains unexpected trailing bytes after payload.' );
		}
		if ( ! hash_equals( $manifest->pack_sha256, hash_final( $pack_hash ) ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Payload SHA-256 does not match signed manifest pack_sha256.' );
		}
		return new VerifiedPack( $manifest, $files );
	}

	public static function read_manifest_length( string $prefix ): int {
		if ( PackLimits::HEADER_LENGTH_BYTES !== strlen( $prefix ) ) {
			throw new BrandVerificationException( 'invalid_header', 'Pack header length prefix is truncated.' );
		}
		$unpacked = unpack( 'Nlength', $prefix );
		$length   = is_array( $unpacked ) ? (int) $unpacked['length'] : 0;
		if ( $length < PackLimits::MIN_MANIFEST_BYTES || $length > PackLimits::MAX_MANIFEST_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Declared manifest byte count is outside allowed bounds.' );
		}
		return $length;
	}

	/**
	 * @param resource $stream
	 */
	public static function read_exact_bytes( $stream, int $expected_length ): string {
		$buffer    = '';
		$remaining = $expected_length;
		while ( $remaining > 0 ) {
			$chunk = fread( $stream, $remaining ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				throw new BrandVerificationException( 'payload_mismatch', 'Unexpected end of pack before declared byte count.' );
			}
			$buffer    .= $chunk;
			$remaining -= strlen( $chunk );
		}
		return $buffer;
	}

	private function verify_asset_slice( AssetRecord $asset, string $slice ): void {
		if ( strlen( $slice ) !== $asset->length || ! hash_equals( $asset->sha256, hash( 'sha256', $slice ) ) ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Asset digest or byte length does not match signed manifest.' );
		}
		$this->content_validator->validate( $asset, $slice );
	}
}
