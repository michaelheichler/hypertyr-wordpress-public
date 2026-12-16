<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class Ed25519Verifier {

	public function is_available(): bool {
		if ( function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return true;
		}
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
			$compat = ABSPATH . WPINC . '/sodium_compat/autoload.php';
			if ( is_file( $compat ) && is_readable( $compat ) ) {
				require_once $compat;
			}
		}
		return function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	public function verify( string $signature, string $message, string $public_key ): void {
		if ( ! $this->is_available() ) {
			throw new BrandVerificationException( 'crypto_unavailable', 'Ed25519 signature verification is unavailable on this PHP runtime.' );
		}
		if ( PackLimits::SIGNATURE_BYTES !== strlen( $signature ) || PackLimits::PUBLIC_KEY_BYTES !== strlen( $public_key ) ) {
			throw new BrandVerificationException( 'invalid_signature', 'Signature or public key byte length is invalid.' );
		}
		try {
			$valid = sodium_crypto_sign_verify_detached( $signature, $message, $public_key );
		} catch ( \SodiumException ) {
			$valid = false;
		}
		if ( true !== $valid ) {
			throw new BrandVerificationException( 'invalid_signature', 'Detached Ed25519 signature verification failed.' );
		}
	}
}
