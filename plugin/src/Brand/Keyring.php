<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class Keyring {

	private const KEY_ID_PATTERN  = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
	private const HEX_KEY_PATTERN = '/\A[0-9a-f]{64}\z/';

	/**
	 * @param array<int|string, string> $active_keys
	 * @param array<int|string, true>   $revoked_keys
	 */
	private function __construct(
		private readonly array $active_keys,
		private readonly array $revoked_keys
	) {}

	public static function empty(): self {
		return new self( array(), array() );
	}

	/**
	 * @param array<int|string, string> $active_hex_keys
	 * @param list<int|string>          $revoked_key_ids
	 */
	public static function from_hex( array $active_hex_keys, array $revoked_key_ids = array() ): self {
		$active = array();
		foreach ( $active_hex_keys as $raw_key_id => $hex ) {
			$key_id            = self::normalize_key_id( $raw_key_id );
			$active[ $key_id ] = self::decode_hex_key( $hex );
		}
		$revoked = array();
		foreach ( $revoked_key_ids as $raw_key_id ) {
			$revoked[ self::normalize_key_id( $raw_key_id ) ] = true;
		}
		return new self( $active, $revoked );
	}

	public function resolve( string $key_id ): string {
		if ( 1 !== preg_match( self::KEY_ID_PATTERN, $key_id ) ) {
			throw new BrandVerificationException( 'unknown_key', 'Key identifier format is invalid.' );
		}
		if ( isset( $this->revoked_keys[ $key_id ] ) ) {
			throw new BrandVerificationException( 'revoked_key', 'Signing key is revoked.' );
		}
		if ( ! isset( $this->active_keys[ $key_id ] ) ) {
			throw new BrandVerificationException( 'unknown_key', 'Signing key is not trusted.' );
		}
		return $this->active_keys[ $key_id ];
	}

	private static function normalize_key_id( int|string $raw_key_id ): string {
		$key_id = (string) $raw_key_id;
		if ( 1 !== preg_match( self::KEY_ID_PATTERN, $key_id ) ) {
			throw new \InvalidArgumentException( 'Invalid signing key identifier.' );
		}
		return $key_id;
	}

	private static function decode_hex_key( string $hex ): string {
		if ( 1 !== preg_match( self::HEX_KEY_PATTERN, $hex ) ) {
			throw new \InvalidArgumentException( 'Public key must be 64 lowercase hexadecimal characters.' );
		}
		$raw = hex2bin( $hex );
		if ( false === $raw || PackLimits::PUBLIC_KEY_BYTES !== strlen( $raw ) ) {
			throw new \InvalidArgumentException( 'Public key must decode to 32 bytes.' );
		}
		return $raw;
	}
}
