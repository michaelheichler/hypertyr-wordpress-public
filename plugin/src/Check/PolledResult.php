<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Api\Client;
use Hypertyr\Media\AttachmentState;

final class PolledResult {

	private const BANDS  = array( 'clear', 'leaning' );
	private const CAUSES = array( 'unsupported_image', 'inconsistent_evidence', 'too_few_traces', 'analysis_unavailable' );

	/**
	 * @param array<int|string, mixed> $test
	 * @param array<string, mixed>     $result
	 * @return array<int|string, mixed>
	 */
	public static function merge( array $test, array $result ): array {
		$raw_status     = $result['status'] ?? ( $test['status'] ?? '' );
		$status         = CheckStatus::from_backend( is_string( $raw_status ) ? $raw_status : '' );
		$test['status'] = $status->value;
		if ( CheckStatus::Complete !== $status ) {
			return $test;
		}
		$test                = self::decision( $test, $result );
		$test['finished_at'] = time();
		$raw_cert_id         = $result['certificate_id'] ?? null;
		if ( is_string( $raw_cert_id ) && '' !== $raw_cert_id ) {
			$cert_id = sanitize_text_field( $raw_cert_id );
			if ( '' !== $cert_id ) {
				$test['certificate_id']  = $cert_id;
				$test['certificate_url'] = Client::public_url( '/c/' . rawurlencode( $cert_id ) );
				$test['published']       = false;
			}
		}
		return $test;
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @param array<string, mixed>     $result
	 * @return array<int|string, mixed>
	 */
	private static function decision( array $test, array $result ): array {
		$band            = $result['band'] ?? null;
		$raw_tier        = $result['result_tier'] ?? null;
		$raw_verdict     = $result['verdict'] ?? null;
		$tier            = ResultTier::from_backend( is_string( $raw_tier ) ? $raw_tier : '' );
		$test['verdict'] = ( $tier?->verdict() ?? CheckVerdict::from_backend( is_string( $raw_verdict ) ? $raw_verdict : '' ) )->value;
		$test['band']    = in_array( $band, self::BANDS, true ) ? $band : null;
		if ( null !== $tier ) {
			$test['result_tier'] = $tier->value;
		}
		$test['choices']       = ResultTier::choices_for( array_merge( $test, array( 'choices' => $result['choices'] ?? null ) ) );
		$test['label_variant'] = ResultTier::label_variant_for( $test );
		$test['cause']         = ResultTier::Diffuse === ResultTier::of( $test ) && in_array( $result['cause'] ?? null, self::CAUSES, true ) ? $result['cause'] : null;
		foreach ( UnisonoPassport::extract( $result ) as $key => $value ) {
			if ( null !== $value ) {
				$test[ $key ] = $value;
			} else {
				unset( $test[ $key ] );
			}
		}
		if ( 'ram_only' === ( $result['zero_retention_mode'] ?? null ) ) {
			$test['zero_retention_mode'] = 'ram_only';
		}
		if ( is_string( $result['model_version'] ?? null ) && '' !== trim( $result['model_version'] ) ) {
			$test['model_version'] = sanitize_text_field( $result['model_version'] );
		}
		return $test;
	}

	/**
	 * @param array<string, mixed> $result
	 */
	public static function record_origin( int $id, array $result ): void {
		$origin = is_array( $result['origin'] ?? null ) ? $result['origin'] : null;
		$c2pa   = is_array( $origin['c2pa'] ?? null ) ? $origin['c2pa'] : ( is_array( $result['c2pa'] ?? null ) ? $result['c2pa'] : null );
		if ( null === $c2pa ) {
			return;
		}
		$state = is_string( $c2pa['validation_state'] ?? null ) ? $c2pa['validation_state'] : '';
		if ( '' === $state && isset( $c2pa['valid'] ) ) {
			$state = true === $c2pa['valid'] ? 'valid' : 'invalid';
		}
		if ( '' === $state ) {
			return;
		}
		$codes  = is_array( $c2pa['validation_codes'] ?? null ) ? $c2pa['validation_codes'] : array();
		$signer = is_string( $c2pa['signer'] ?? null ) ? $c2pa['signer'] : null;
		$gen    = is_string( $c2pa['active_generator'] ?? null ) ? $c2pa['active_generator'] : ( is_string( $c2pa['generator'] ?? null ) ? $c2pa['generator'] : null );
		$chain  = is_numeric( $c2pa['chain_length'] ?? null ) ? (int) $c2pa['chain_length'] : null;
		AttachmentState::save_provenance( $id, AttachmentState::provenance( $id )->with_validation( $state, $codes, $signer, $gen, $chain ) );
	}
}
