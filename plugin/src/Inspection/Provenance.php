<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\LabelKind;

final class Provenance {

	public const SOURCE_MAX_LENGTH = 60;

	/**
	 * @param array<string, mixed>|null                                 $signals
	 * @param array<string, list<array{code: string, message: string}>> $mislabels
	 */
	private function __construct(
		private readonly ?array $signals,
		public readonly int $checked_at,
		private readonly array $mislabels = array()
	) {}

	public static function unknown(): self {
		return new self( null, 0 );
	}

	/**
	 * @param array<string, mixed> $signals
	 */
	public static function from_signals( array $signals, int $checked_at ): self {
		return new self( $signals, $checked_at );
	}

	/**
	 * @param array<int|string, mixed> $data
	 */
	public static function from_array( array $data ): self {
		if ( ! isset( $data['signals'] ) || ! is_array( $data['signals'] ) ) {
			return self::unknown();
		}
		$raw_checked = $data['checked_at'] ?? 0;
		$checked_at  = is_int( $raw_checked ) ? $raw_checked : ( is_numeric( $raw_checked ) ? (int) $raw_checked : 0 );
		$raw_mislab  = is_array( $data['mislabels'] ?? null ) ? $data['mislabels'] : array();
		return new self( self::string_keyed( $data['signals'] ), $checked_at, self::normalize_mislabels( $raw_mislab ) );
	}

	/**
	 * @return array{signals: ?array<string, mixed>, checked_at: int, mislabels: array<string, list<array{code: string, message: string}>>}
	 */
	public function to_array(): array {
		return array(
			'signals'    => $this->signals,
			'checked_at' => $this->checked_at,
			'mislabels'  => $this->mislabels,
		);
	}

	public function with_inspection( LabelKind $kind, Inspection $inspection, int $checked_at ): self {
		$mislabels = $this->mislabels;
		if ( Inspection::BLOCK === $inspection->decision ) {
			$mislabels[ $kind->value ] = $inspection->reasons;
		} elseif ( Inspection::ALLOW === $inspection->decision ) {
			unset( $mislabels[ $kind->value ] );
		}
		$signals = $inspection->signals ? $inspection->signals : ( $this->signals ?? array() );
		return new self( $signals, $checked_at, $mislabels );
	}

	/**
	 * @return array<string, list<array{code: string, message: string}>>
	 */
	public function mislabels(): array {
		return $this->mislabels;
	}

	/**
	 * @return list<array{code: string, message: string}>|null
	 */
	public function mislabel_for( LabelKind $kind ): ?array {
		if ( isset( $this->mislabels[ $kind->value ] ) ) {
			return $this->mislabels[ $kind->value ];
		}
		if ( ! $kind->is_human() ) {
			return null;
		}
		foreach ( LabelKind::cases() as $candidate ) {
			if ( $candidate->is_human() && isset( $this->mislabels[ $candidate->value ] ) ) {
				return $this->mislabels[ $candidate->value ];
			}
		}
		return null;
	}

	public function is_known(): bool {
		return null !== $this->signals;
	}

	public function suggested_kind(): ?LabelKind {
		if ( ! $this->is_known() ) {
			return null;
		}
		$c2pa    = $this->c2pa();
		$sources = array_merge(
			self::strings_from( $c2pa['source_types'] ?? null ),
			self::strings_from( $this->signals['xmp_source_types'] ?? null )
		);
		$flat    = $this->signals['iptc_digital_source_type'] ?? null;
		if ( is_string( $flat ) && '' !== $flat ) {
			$sources[] = $flat;
		}
		// Prefer source terms because older inspections flagged every unknown term as an AI action.
		if ( array() !== $sources ) {
			return SourceRules::classify( $sources );
		}
		return ! empty( $c2pa['ai_actions'] ) ? LabelKind::AiGenerated : null;
	}

	public function has_ai_signal(): bool {
		return null !== $this->suggested_kind();
	}

	public function source(): ?string {
		return 'c2pa' === $this->source_kind()
			? mb_strimwidth( $this->generator(), 0, self::SOURCE_MAX_LENGTH, '…' )
			: null;
	}

	public function source_kind(): ?string {
		return '' !== $this->generator() ? 'c2pa' : null;
	}

	/**
	 * @param array<int|string, mixed> $validation_codes
	 */
	public function with_validation(
		string $validation_state,
		array $validation_codes = array(),
		?string $signer = null,
		?string $active_generator = null,
		?int $chain_length = null,
		?int $checked_at = null
	): self {
		$signals                  = $this->signals ?? array();
		$c2pa                     = $this->c2pa();
		$c2pa['present']          = $c2pa['present'] ?? ( 'absent' !== $validation_state && 'not_checked' !== $validation_state );
		$c2pa['validation_state'] = $validation_state;
		$c2pa['validation_codes'] = self::string_list( $validation_codes );
		if ( 'valid' === $validation_state ) {
			$c2pa['valid'] = true;
		} elseif ( 'invalid' === $validation_state ) {
			$c2pa['valid'] = false;
		}
		if ( null !== $signer && '' !== trim( $signer ) ) {
			$c2pa['signer'] = trim( $signer );
		}
		if ( null !== $active_generator && '' !== trim( $active_generator ) ) {
			$c2pa['generator']        = trim( $active_generator );
			$c2pa['active_generator'] = trim( $active_generator );
		}
		if ( null !== $chain_length && $chain_length >= 0 ) {
			$c2pa['chain_length'] = $chain_length;
		}
		$signals['c2pa'] = $c2pa;
		return new self( $signals, $checked_at ?? ( $this->checked_at > 0 ? $this->checked_at : time() ), $this->mislabels );
	}

	public function c2pa_state(): string {
		if ( ! $this->is_known() ) {
			return 'not_checked';
		}
		$c2pa = $this->c2pa();
		$v    = is_string( $c2pa['validation_state'] ?? null ) ? $c2pa['validation_state'] : '';
		if ( 'invalid' === $v || false === ( $c2pa['valid'] ?? null ) ) {
			return 'invalid';
		}
		if ( 'untrusted' === $v ) {
			return 'untrusted';
		}
		return empty( $c2pa['present'] ) && '' === $this->generator() ? 'absent' : 'present';
	}

	public function c2pa_generator(): ?string {
		$generator = $this->generator();
		return '' === $generator ? null : mb_strimwidth( $generator, 0, self::SOURCE_MAX_LENGTH, '…' );
	}

	public function c2pa_signer(): ?string {
		$raw_signer = $this->c2pa()['signer'] ?? null;
		$raw        = is_string( $raw_signer ) ? $this->clean_text( $raw_signer ) : '';
		return '' === $raw ? null : mb_strimwidth( $raw, 0, self::SOURCE_MAX_LENGTH, '…' );
	}

	public function c2pa_chain_length(): int {
		$raw_len = $this->c2pa()['chain_length'] ?? 0;
		$len     = is_int( $raw_len ) ? $raw_len : ( is_numeric( $raw_len ) ? (int) $raw_len : 0 );
		if ( $len > 0 ) {
			return $len;
		}
		return in_array( $this->c2pa_state(), array( 'present', 'invalid', 'untrusted' ), true ) ? 1 : 0;
	}

	public function validation_state(): string {
		if ( ! $this->is_known() ) {
			return 'not_checked';
		}
		$c2pa = $this->c2pa();
		$v    = is_string( $c2pa['validation_state'] ?? null ) ? $c2pa['validation_state'] : '';
		if ( in_array( $v, array( 'valid', 'untrusted', 'invalid', 'unverified_local', 'absent' ), true ) ) {
			return $v;
		}
		if ( false === ( $c2pa['valid'] ?? null ) ) {
			return 'invalid';
		}
		return empty( $c2pa['present'] ) && '' === $this->generator() ? 'absent' : 'unverified_local';
	}

	/**
	 * @return list<string>
	 */
	public function validation_codes(): array {
		$codes = $this->c2pa()['validation_codes'] ?? null;
		return is_array( $codes ) ? self::string_list( $codes ) : array();
	}

	/**
	 * Concept 1 of AD5: structured upload provenance separate from hypertyr Check Results
	 * and hypertyr-issued credentials.
	 *
	 * @return array{present: bool, state: string, active_generator: ?string, signer: ?string, chain_length: int, validation_state: string, validation_codes: list<string>, ai_declared: bool}
	 */
	public function source_provenance(): array {
		$state = $this->c2pa_state();
		return array(
			'present'          => in_array( $state, array( 'present', 'invalid', 'untrusted' ), true ),
			'state'            => $state,
			'active_generator' => $this->c2pa_generator(),
			'signer'           => $this->c2pa_signer(),
			'chain_length'     => $this->c2pa_chain_length(),
			'validation_state' => $this->validation_state(),
			'validation_codes' => $this->validation_codes(),
			'ai_declared'      => $this->has_ai_signal(),
		);
	}

	private function generator(): string {
		$c2pa = $this->c2pa();
		$raw  = $c2pa['active_generator'] ?? ( $c2pa['generator'] ?? '' );
		return is_string( $raw ) ? $this->clean_text( $raw ) : '';
	}

	private function clean_text( string $value ): string {
		return sanitize_text_field( $value );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function c2pa(): array {
		$c2pa = $this->signals['c2pa'] ?? null;
		return is_array( $c2pa ) ? self::string_keyed( $c2pa ) : array();
	}

	/**
	 * @param array<int|string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function string_keyed( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private static function strings_from( mixed $raw ): array {
		return is_array( $raw ) ? array_values( array_filter( $raw, 'is_string' ) ) : array();
	}

	/**
	 * @param array<int|string, mixed> $values
	 * @return list<string>
	 */
	private static function string_list( array $values ): array {
		$out = array();
		foreach ( $values as $value ) {
			if ( is_string( $value ) && '' !== $value ) {
				$out[] = $value;
			} elseif ( is_int( $value ) || is_float( $value ) ) {
				$out[] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * @param array<int|string, mixed> $raw
	 * @return array<string, list<array{code: string, message: string}>>
	 */
	private static function normalize_mislabels( array $raw ): array {
		$out = array();
		foreach ( $raw as $kind => $entries ) {
			if ( ! is_string( $kind ) || ! is_array( $entries ) ) {
				continue;
			}
			$list = array();
			foreach ( $entries as $entry ) {
				if ( is_array( $entry ) ) {
					$list[] = array(
						'code'    => is_string( $entry['code'] ?? null ) ? $entry['code'] : '',
						'message' => is_string( $entry['message'] ?? null ) ? $entry['message'] : '',
					);
				}
			}
			$out[ $kind ] = $list;
		}
		return $out;
	}
}
