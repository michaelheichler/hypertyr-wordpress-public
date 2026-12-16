<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class QrCellValidator {

	private const LABEL_KEY_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,127}\z/';
	private const REQUIRED_KEYS     = array( 'padding', 'size', 'x', 'y' );

	public function validate( string $bytes ): void {
		if ( '' === $bytes || str_contains( $bytes, "\0" ) ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout JSON must be non-empty without NUL bytes.' );
		}
		try {
			$decoded = json_decode( $bytes, true, 4, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout asset is not valid JSON.' );
		}
		if ( ! is_array( $decoded ) || array() === $decoded || array_is_list( $decoded ) ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout JSON must be a non-empty object map.' );
		}
		foreach ( $decoded as $label_name => $entry ) {
			if ( ! is_string( $label_name ) || 1 !== preg_match( self::LABEL_KEY_PATTERN, $label_name ) ) {
				throw new BrandVerificationException( 'invalid_json_asset', 'QR layout contains an invalid label name.' );
			}
			$this->validate_entry( $entry );
		}
	}

	private function validate_entry( mixed $entry ): void {
		if ( ! is_array( $entry ) || array_is_list( $entry ) ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout entry must be a JSON object.' );
		}
		$keys = array_keys( $entry );
		sort( $keys );
		if ( self::REQUIRED_KEYS !== $keys ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout entry must contain exactly x, y, size, and padding.' );
		}
		$this->assert_unit_number( $entry['x'], false );
		$this->assert_unit_number( $entry['y'], false );
		$this->assert_unit_number( $entry['size'], true );
		$this->assert_unit_number( $entry['padding'], false );
	}

	private function assert_unit_number( mixed $value, bool $strictly_positive ): void {
		if ( ! is_int( $value ) && ! is_float( $value ) ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout metric must be numeric.' );
		}
		$float = (float) $value;
		$valid = is_finite( $float )
			&& $float <= 1.0
			&& ( $strictly_positive ? $float > 0.0 : $float >= 0.0 );
		if ( ! $valid ) {
			throw new BrandVerificationException( 'invalid_json_asset', 'QR layout metric is outside allowed unit bounds.' );
		}
	}
}
