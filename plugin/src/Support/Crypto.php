<?php

declare(strict_types=1);

namespace Hypertyr\Support;

/** Sealed so that a DB dump never leaks the site key. */
final class Crypto {

	public static function ensure_sodium(): bool {
		if ( function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_generichash' ) ) {
			return true;
		}
		if ( defined( 'ABSPATH' ) && defined( 'WPINC' ) ) {
			$compat = ABSPATH . WPINC . '/sodium_compat/autoload.php';
			if ( is_file( $compat ) ) {
				require_once $compat;
			}
		}
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_generichash' );
	}

	public static function seal( string $plain ): string {
		if ( ! self::ensure_sodium() ) {
			throw new \RuntimeException( 'Sodium cryptography is unavailable on this PHP runtime.' );
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return self::base64( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) );
	}

	public static function open( string $sealed ): ?string {
		$raw = self::from_base64( $sealed );
		if ( null === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		return false === $plain ? null : $plain;
	}

	public static function base64( string $bytes, bool $url_safe = false ): string {
		if ( ! self::ensure_sodium() ) {
			throw new \RuntimeException( 'Sodium cryptography is unavailable on this PHP runtime.' );
		}
		return sodium_bin2base64( $bytes, $url_safe ? SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING : SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	public static function from_base64( string $text ): ?string {
		if ( ! self::ensure_sodium() ) {
			return null;
		}
		try {
			return sodium_base642bin( $text, SODIUM_BASE64_VARIANT_ORIGINAL );
		} catch ( \SodiumException ) {
			return null;
		}
	}

	private static function key(): string {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
