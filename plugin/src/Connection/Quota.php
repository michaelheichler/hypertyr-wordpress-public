<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

final class Quota {

	private const STRINGS = array( 'subscription_level', 'period_end' );
	private const NUMBERS = array( 'limit', 'used', 'remaining', 'bonus' );
	private const FLAGS   = array( 'unlimited', 'contact_sales' );

	/** @param array<string, string|int|float|bool|null> $values */
	private function __construct( private readonly array $values ) {}

	/** @param array<mixed> $quota */
	public static function from_array( array $quota ): self {
		$clean = array();
		foreach ( $quota as $key => $value ) {
			if ( is_string( $key ) ) {
				self::copy_field( $clean, $key, $value );
			}
		}
		return new self( $clean );
	}

	/** @param array<string, string|int|float|bool|null> $target */
	private static function copy_field( array &$target, string $key, mixed $value ): void {
		if ( in_array( $key, self::STRINGS, true ) ) {
			self::copy_string( $target, $key, $value );
		} elseif ( in_array( $key, self::NUMBERS, true ) ) {
			self::copy_number( $target, $key, $value );
		} elseif ( in_array( $key, self::FLAGS, true ) ) {
			self::copy_flag( $target, $key, $value );
		}
	}

	/** @param array<string, string|int|float|bool|null> $target */
	private static function copy_string( array &$target, string $key, mixed $value ): void {
		if ( null === $value || is_string( $value ) ) {
			$target[ $key ] = $value;
		}
	}

	/** @param array<string, string|int|float|bool|null> $target */
	private static function copy_number( array &$target, string $key, mixed $value ): void {
		if ( null === $value ) {
			$target[ $key ] = null;
			return;
		}
		if ( is_numeric( $value ) && is_finite( (float) $value * 2 ) ) {
			$target[ $key ] = max( 0, (int) round( (float) $value * 2 ) ) / 2;
		}
	}

	/** @param array<string, string|int|float|bool|null> $target */
	private static function copy_flag( array &$target, string $key, mixed $value ): void {
		$target[ $key ] = null === $value ? null : true === $value;
	}

	/** @param array<mixed> $quota */
	public function merge( array $quota ): self {
		return self::from_array( array_merge( $this->values, $quota ) );
	}

	/** @return array<string, string|int|float|bool|null> */
	public function to_array(): array {
		return $this->values;
	}

	public function contact_sales(): bool {
		return true === ( $this->values['contact_sales'] ?? false );
	}

	public function is_unlimited(): bool {
		if ( $this->contact_sales() ) {
			return false;
		}
		return true === ( $this->values['unlimited'] ?? false )
			|| $this->is_null_number( 'limit' )
			|| $this->is_null_number( 'remaining' );
	}

	public function used(): int|float {
		return $this->number_value( 'used' ) ?? 0;
	}

	public function remaining(): int|float|null {
		if ( $this->contact_sales() ) {
			return 0;
		}
		if ( $this->is_unlimited() ) {
			return null;
		}
		$limit = $this->number_value( 'limit' ) ?? 0;
		return $this->number_value( 'remaining' ) ?? max( 0, $limit - $this->used() );
	}

	public function allows( int $tests ): bool {
		$remaining = $this->remaining();
		return null === $remaining || $remaining >= $tests;
	}

	private function is_null_number( string $key ): bool {
		return array_key_exists( $key, $this->values ) && null === $this->values[ $key ];
	}

	private function number_value( string $key ): int|float|null {
		$value = $this->values[ $key ] ?? null;
		return is_int( $value ) || is_float( $value ) ? $value : null;
	}
}
