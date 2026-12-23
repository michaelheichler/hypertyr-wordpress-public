<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;

// A protection request never updates the connection or forwards visitor headers.
final class ProtectionClient {

	private const PREFIX = '/api/integrations/wordpress/protection/';
	private const LIMIT  = 32768;

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	public static function request( string $operation, array $data ): array {
		$account = Connection::effective_account();
		$key     = Connection::key();
		$url     = Client::base_url() . self::PREFIX . $operation;
		if ( ! $account->can( 'download_protection' ) || '' === $account->site_id || null === $key || '' === $key || ! Client::is_trusted_base( $url ) ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		$body = wp_json_encode( array( 'site_id' => $account->site_id ) + $data );
		if ( false === $body ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		$response = wp_remote_post(
			$url,
			array(
				'headers'             => array(
					'Authorization' => 'Bearer ' . $key,
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'Cache-Control' => 'no-store',
				),
				'user-agent'          => 'hypertyr-wordpress',
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => self::LIMIT + 1,
				'body'                => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			$failure = ApiError::from_transport( $response );
			throw $failure;
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( 403 === $status || 401 === $status ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		$raw = wp_remote_retrieve_body( $response );
		if ( 200 !== $status || strlen( $raw ) > self::LIMIT ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		$result = json_decode( $raw, true );
		if ( ! is_array( $result ) || ( $result['site_id'] ?? null ) !== $account->site_id || Connection::key() !== $key ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		return array_filter( $result, 'is_string', ARRAY_FILTER_USE_KEY );
	}
}
