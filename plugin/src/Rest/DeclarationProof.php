<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Api\ApiError;

final class DeclarationProof {

	private const ROUTE = '/declarations/confirm';
	private const TTL   = 60;

	public static function register(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'permission_callback' => array( self::class, 'consume' ),
				'callback'            => array( self::class, 'confirm' ),
			)
		);
	}

	/**
	 * @template T
	 * @param callable(array<string, string>): T $send
	 * @return T
	 */
	public static function request( string $path, string $body, callable $send ): mixed {
		$url    = self::url();
		$token  = bin2hex( random_bytes( 32 ) );
		$digest = hash( 'sha256', $path . "\n" . $body );
		$key    = self::key( $url, $token, $digest );
		if ( ! self::available() || ! set_transient( $key, time() + self::TTL, self::TTL ) ) {
			throw new ApiError( 'declaration_proof_unavailable' );
		}
		try {
			return $send(
				array(
					'X-Hypertyr-Declaration-Callback' => $url,
					'X-Hypertyr-Declaration-Token'    => $token,
				)
			);
		} finally {
			delete_transient( $key );
		}
	}

	public static function consume( \WP_REST_Request $request ): bool {
		$data = $request->get_json_params();
		if ( ! is_ssl() || ! is_array( $data ) || 3 !== count( $data ) || ! self::valid_hex( $data['challenge'] ?? null ) ) {
			return false;
		}
		$token  = $data['token'] ?? null;
		$digest = $data['digest'] ?? null;
		if ( ! self::valid_hex( $token ) || ! self::valid_hex( $digest ) ) {
			return false;
		}
		$key     = self::key( self::url(), $token, $digest );
		$expires = get_transient( $key );
		return is_numeric( $expires ) && (int) $expires > time() && delete_transient( $key );
	}

	public static function confirm( \WP_REST_Request $request ): \WP_REST_Response {
		/** @var array{token: string, challenge: string} $data */
		$data = $request->get_json_params();
		return new \WP_REST_Response(
			array( 'proof' => hash( 'sha256', $data['token'] . $data['challenge'] ) ),
			200,
			array( 'Cache-Control' => 'no-store' )
		);
	}

	public static function available(): bool {
		$url = self::url();
		return str_starts_with( $url, 'https://' ) && wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST );
	}

	private static function url(): string {
		return rest_url( SiteController::NAMESPACE . self::ROUTE );
	}

	private static function key( string $url, string $token, string $digest ): string {
		return 'hypertyr_proof_' . hash( 'sha256', $url . "\n" . $token . "\n" . $digest );
	}

	/** @phpstan-assert-if-true string $value */
	private static function valid_hex( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $value );
	}
}
