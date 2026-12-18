<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

use Hypertyr\Api\Client;
use Hypertyr\Support\PluginInfo;

// Because a fault points to the site or the backend, each record names a side.
/**
 * @phpstan-import-type Record from FailureRecord
 * @phpstan-type Request array{url: string, method: string, duration_ms: ?int}
 */
final class HttpFailure {

	public const REFERENCE_HEADER = 'x-hypertyr-reference';

	private const TIMEOUT_CODES = array( 28 );
	private const DNS_CODES     = array( 5, 6 );
	private const TLS_CODES     = array( 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91, 98 );

	private const BINARY_PREFIXES = array(
		ExpectedAnswer::ARTWORK_PREFIX,
		'/api/verifications/export/',
	);

	private const OPERATION_PREFIXES = array(
		'/api/verifications/export/'                => 'certificate',
		'/api/results/'                             => 'result_poll',
		'/api/integrations/wordpress/certificates/' => 'certificate',
		'/api/v1/public/facts/'                     => 'certificate',
		'/api/integrations/wordpress/declarations/' => 'declaration_sign',
		'/api/integrations/wordpress/watermark'     => 'watermark',
		'/api/integrations/wordpress/brand-assets/' => 'artwork_download',
		'/api/integrations/wordpress/protection/'   => 'protection_sync',
		'/api/integrations/wordpress/matching'      => 'matching',
		'/api/v1/public/wordpress/analytics'        => 'analytics',
		'/api/integrations/wordpress/site'          => 'account_state',
		'/api/integrations/wordpress/config'        => 'account_state',
		'/api/oauth/'                               => 'account_state',
		'/api/health/'                              => 'service_status',
	);

	/** @return ?string the path below the hypertyr base, or null for any other host */
	public static function hypertyr_path( string $url ): ?string {
		$target = wp_parse_url( $url );
		if ( ! is_array( $target ) || empty( $target['host'] ) ) {
			return null;
		}
		foreach ( array( Client::base_url(), PluginInfo::api_base(), Client::public_url( '' ) ) as $base ) {
			$origin = wp_parse_url( $base );
			if ( is_array( $origin ) && strtolower( (string) ( $origin['host'] ?? '' ) ) === strtolower( $target['host'] ) ) {
				return '/' . ltrim( (string) ( $target['path'] ?? '' ), '/' );
			}
		}
		return null;
	}

	public static function operation( string $path, string $method ): string {
		if ( str_starts_with( $path, '/api/verifications/' ) && str_ends_with( $path, '/certify' ) ) {
			return 'certificate';
		}
		if ( '/api/verifications' === rtrim( $path, '/' ) && 'POST' === strtoupper( $method ) ) {
			return 'check_submit';
		}
		foreach ( self::OPERATION_PREFIXES as $prefix => $operation ) {
			if ( str_starts_with( $path, $prefix ) ) {
				return $operation;
			}
		}
		return 'other_request';
	}

	/**
	 * @param array<mixed>|\WP_Error $response
	 * @param Request $request
	 * @return Record|null
	 */
	public static function classify( array|\WP_Error $response, array $request ): ?array {
		$path = self::hypertyr_path( $request['url'] );
		if ( null === $path || str_starts_with( $path, ErrorReport::ROUTE ) ) {
			return null;
		}
		$fields = $response instanceof \WP_Error ? self::transport_fields( $response ) : self::answer_fields( $response, $path );
		if ( null === $fields ) {
			return null;
		}
		$fields['operation']   = self::operation( $path, $request['method'] );
		$fields['duration_ms'] = $request['duration_ms'];
		return FailureRecord::create( $fields );
	}

	/** @return array{side: string, class: string} */
	public static function transport_fields( \WP_Error $error ): array {
		$message = strtolower( $error->get_error_message() );
		if ( 'http_request_not_executed' === $error->get_error_code() || str_contains( $message, 'valid url' ) ) {
			return array(
				'side'  => 'site',
				'class' => 'blocked_request',
			);
		}
		return array(
			'side'  => 'network',
			'class' => self::network_class( $message ),
		);
	}

	private static function network_class( string $message ): string {
		$code = preg_match( '/curl error (\d+)/', $message, $match ) ? (int) $match[1] : 0;
		return match ( true ) {
			in_array( $code, self::TIMEOUT_CODES, true ), str_contains( $message, 'timed out' ) => 'timeout',
			in_array( $code, self::DNS_CODES, true ), str_contains( $message, 'resolve' ) => 'dns',
			in_array( $code, self::TLS_CODES, true ), str_contains( $message, 'ssl' ), str_contains( $message, 'certificate' ) => 'tls',
			// Because the contract has no wider class, refused covers other lost links.
			default => 'refused',
		};
	}

	/**
	 * @param array<mixed> $response
	 * @return array{side: string, class: string, status: int, ref: string}|null
	 */
	private static function answer_fields( array $response, string $path ): ?array {
		$status = (int) wp_remote_retrieve_response_code( $response );
		$found  = match ( true ) {
			$status >= 500 => array( 'backend', 'http_5xx' ),
			$status >= 400 && ExpectedAnswer::matches( $status, $path, (string) wp_remote_retrieve_body( $response ) ) => null,
			$status >= 400 => array( 'site', 'http_4xx' ),
			$status >= 300, ! self::valid_body( $response, $path ) => array( 'backend', 'invalid_response' ),
			default => null,
		};
		if ( null === $found ) {
			return null;
		}
		$ref = wp_remote_retrieve_header( $response, self::REFERENCE_HEADER );
		return array(
			'side'   => $found[0],
			'class'  => $found[1],
			'status' => $status,
			'ref'    => is_array( $ref ) ? (string) reset( $ref ) : $ref,
		);
	}

	/** @param array<mixed> $response */
	private static function valid_body( array $response, string $path ): bool {
		foreach ( self::BINARY_PREFIXES as $prefix ) {
			if ( str_starts_with( $path, $prefix ) ) {
				return true;
			}
		}
		$body = trim( (string) wp_remote_retrieve_body( $response ) );
		if ( '' === $body ) {
			return true;
		}
		json_decode( $body );
		return JSON_ERROR_NONE === json_last_error();
	}
}
