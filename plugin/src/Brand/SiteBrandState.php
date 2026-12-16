<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SiteBrandState {

	public const SCHEMA       = 1;
	public const RENDER_OWNER = 'hypertyr:queued-render';

	/**
	 * @param array<string, VersionPin> $pins
	 */
	public function __construct(
		public readonly int $site_id,
		public readonly int $highest_accepted_serial,
		public readonly ?ReleasePointer $active,
		public readonly ?ReleasePointer $previous,
		private readonly array $pins
	) {
		$this->assert_invariants();
	}

	public static function empty( int $site_id ): self {
		return new self( $site_id, 0, null, null, array() );
	}

	public static function from_array( mixed $raw, int $expected_site_id ): self {
		if ( ! is_array( $raw ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand state must be an associative array.' );
		}
		$schema  = $raw['schema'] ?? null;
		$site_id = $raw['site_id'] ?? null;
		$highest = $raw['highest_accepted_serial'] ?? null;
		if ( self::SCHEMA !== $schema || $expected_site_id !== $site_id || ! is_int( $highest ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand state header does not match expected site or schema.' );
		}
		$active   = self::decode_pointer( $raw, 'active' );
		$previous = self::decode_pointer( $raw, 'previous' );
		$pins     = self::decode_pins( $raw['pins'] ?? null );
		return new self( $site_id, $highest, $active, $previous, $pins );
	}

	/**
	 * @return array<string, VersionPin>
	 */
	public function pins(): array {
		return $this->pins;
	}

	public function pin( string $pin_id ): ?VersionPin {
		return $this->pins[ $pin_id ] ?? null;
	}

	public function render_pin_for( ReleasePointer $release ): ?VersionPin {
		foreach ( $this->pins as $pin ) {
			if ( self::RENDER_OWNER === $pin->owner && $release->release_id === $pin->release_id && 0 === $pin->expires_at ) {
				return $pin;
			}
		}
		return null;
	}

	/**
	 * @return list<string>
	 */
	public function referenced_release_ids( int $now ): array {
		$ids = array();
		if ( null !== $this->active ) {
			$ids[] = $this->active->release_id;
		}
		if ( null !== $this->previous ) {
			$ids[] = $this->previous->release_id;
		}
		foreach ( $this->pins as $pin ) {
			if ( ! $pin->is_expired( $now ) ) {
				$ids[] = $pin->release_id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	public function with_activation( ReleasePointer $next ): self {
		$pins = $this->pins;
		// Start expiry only when the release leaves the rollback slot because queued jobs can run late.
		$retired = null === $this->previous ? null : $this->render_pin_for( $this->previous );
		if ( null !== $retired ) {
			$age                      = max( 0, $next->activated_at - $retired->created_at );
			$pins[ $retired->pin_id ] = $retired->with_ttl( $age + SiteAssetStore::DEFAULT_PIN_TTL );
		}
		return new self(
			$this->site_id,
			max( $this->highest_accepted_serial, $next->serial ),
			$next,
			$this->active,
			$pins
		);
	}

	public function with_rollback(): self {
		if ( null === $this->previous ) {
			throw new BrandVerificationException( 'rollback_unavailable', 'No verified previous asset set is available for rollback.' );
		}
		$pins      = $this->pins;
		$withdrawn = null === $this->active ? null : $this->render_pin_for( $this->active );
		if ( null !== $withdrawn ) {
			unset( $pins[ $withdrawn->pin_id ] );
		}
		return new self( $this->site_id, $this->highest_accepted_serial, $this->previous, null, $pins );
	}

	public function with_pin( VersionPin $pin ): self {
		$pins                 = $this->pins;
		$pins[ $pin->pin_id ] = $pin;
		return new self( $this->site_id, $this->highest_accepted_serial, $this->active, $this->previous, $pins );
	}

	public function without_pin( string $pin_id ): self {
		if ( ! array_key_exists( $pin_id, $this->pins ) ) {
			return $this;
		}
		$pins = $this->pins;
		unset( $pins[ $pin_id ] );
		return new self( $this->site_id, $this->highest_accepted_serial, $this->active, $this->previous, $pins );
	}

	public function without_expired_pins( int $now ): self {
		$kept = array();
		foreach ( $this->pins as $pin_id => $pin ) {
			if ( ! $pin->is_expired( $now ) ) {
				$kept[ $pin_id ] = $pin;
			}
		}
		return new self( $this->site_id, $this->highest_accepted_serial, $this->active, $this->previous, $kept );
	}

	public function without_all_pins(): self {
		return new self( $this->site_id, $this->highest_accepted_serial, $this->active, $this->previous, array() );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$encoded_pins = array();
		foreach ( $this->pins as $pin_id => $pin ) {
			$encoded_pins[ $pin_id ] = $pin->to_array();
		}
		return array(
			'schema'                  => self::SCHEMA,
			'site_id'                 => $this->site_id,
			'highest_accepted_serial' => $this->highest_accepted_serial,
			'active'                  => $this->active?->to_array(),
			'previous'                => $this->previous?->to_array(),
			'pins'                    => $encoded_pins,
		);
	}

	private function assert_invariants(): void {
		if ( $this->site_id < 1 || $this->highest_accepted_serial < 0 || $this->highest_accepted_serial > PackLimits::MAX_SERIAL ) {
			throw new BrandVerificationException( 'state_corrupt', 'Site brand state identifier or serial is out of bounds.' );
		}
		if ( null !== $this->active && $this->active->serial > $this->highest_accepted_serial ) {
			throw new BrandVerificationException( 'state_corrupt', 'Active release serial exceeds highest accepted serial.' );
		}
		if ( null !== $this->previous && $this->previous->serial > $this->highest_accepted_serial ) {
			throw new BrandVerificationException( 'state_corrupt', 'Previous release serial exceeds highest accepted serial.' );
		}
		foreach ( $this->pins as $pin_id => $pin ) {
			if ( $pin_id !== $pin->pin_id || $pin->serial > $this->highest_accepted_serial ) {
				throw new BrandVerificationException( 'state_corrupt', 'Version pin entry violates site state invariants.' );
			}
		}
	}

	/**
	 * @param array<mixed> $raw
	 */
	private static function decode_pointer( array $raw, string $key ): ?ReleasePointer {
		if ( ! array_key_exists( $key, $raw ) || null === $raw[ $key ] ) {
			return null;
		}
		return ReleasePointer::from_array( $raw[ $key ] );
	}

	/**
	 * @return array<string, VersionPin>
	 */
	private static function decode_pins( mixed $raw_pins ): array {
		if ( ! is_array( $raw_pins ) ) {
			throw new BrandVerificationException( 'state_corrupt', 'Stored brand pins collection must be an array.' );
		}
		$pins = array();
		foreach ( $raw_pins as $key => $entry ) {
			$pin = VersionPin::from_array( $entry );
			if ( ! is_string( $key ) || $key !== $pin->pin_id ) {
				throw new BrandVerificationException( 'state_corrupt', 'Stored version pin key does not match pin identifier.' );
			}
			$pins[ $pin->pin_id ] = $pin;
		}
		return $pins;
	}
}
