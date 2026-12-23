<?php

declare(strict_types=1);

namespace Hypertyr\Api;

use Hypertyr\Connection\Connection;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Rest\DeclarationProof;
use Hypertyr\Support\PluginInfo;

final class Client {

	private const TIMEOUT        = 20;
	private const PUBLIC_TIMEOUT = 4;
	private const UPLOAD_TIMEOUT = 60;

	public function __construct( private readonly ?string $key ) {}

	public static function base_url(): string {
		return untrailingslashit( (string) apply_filters( 'hypertyr_api_base', PluginInfo::api_base() ) );
	}

	public static function is_trusted_base( string $url ): bool {
		$base   = untrailingslashit( PluginInfo::api_base() );
		$origin = wp_parse_url( $base );
		if ( ! is_array( $origin ) || empty( $origin['host'] ) || empty( $origin['scheme'] ) ) {
			return false;
		}
		if ( array_intersect( array( 'user', 'pass', 'query', 'fragment' ), array_keys( $origin ) ) ) {
			return false;
		}
		if ( $url !== $base && ! str_starts_with( $url, $base . '/' ) ) {
			return false;
		}
		if ( 'https' === $origin['scheme'] ) {
			return true;
		}
		return 'http' === $origin['scheme']
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			&& in_array( $origin['host'], array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	public static function public_url( string $path ): string {
		$base = defined( 'HYPERTYR_PUBLIC_BASE' ) ? HYPERTYR_PUBLIC_BASE : PluginInfo::api_base();
		return untrailingslashit( (string) apply_filters( 'hypertyr_public_base', $base ) ) . $path;
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	public function get_json( string $path, array $query = array() ): array {
		$url = self::base_url() . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		return $this->decode( $this->send( 'GET', $url, array() ) );
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<string, mixed>
	 */
	public function get_public_json( string $path, array $query = array(), ?int $timeout = null ): array {
		$url = self::base_url() . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		return $this->decode(
			$this->send(
				'GET',
				$url,
				array(
					'anonymous' => true,
					'timeout'   => $timeout ?? self::PUBLIC_TIMEOUT,
				)
			)
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function post_json( string $path, array $payload ): array {
		return $this->decode( $this->send( 'POST', self::base_url() . $path, self::json_args( $payload ) ) );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function patch_json( string $path, array $payload ): array {
		return $this->decode( $this->send( 'PATCH', self::base_url() . $path, self::json_args( $payload ) ) );
	}

	/**
	 * @param array<string, scalar> $fields
	 * @return array<string, mixed>
	 */
	public function post_form( string $path, array $fields ): array {
		return $this->decode(
			$this->send(
				'POST',
				self::base_url() . $path,
				array(
					'body'      => $fields,
					'anonymous' => true,
				)
			)
		);
	}

	/** @param array<string, string> $headers */
	public function post_multipart( string $path, Multipart $form, array $headers = array() ): Response {
		return $this->send(
			'POST',
			self::base_url() . $path,
			array(
				'headers' => array( 'Content-Type' => $form->content_type() ) + $headers,
				'body'    => $form->body(),
				'timeout' => self::UPLOAD_TIMEOUT,
			)
		);
	}

	/** @param array<string, mixed> $payload */
	public function post_raw( string $path, array $payload ): Response {
		return $this->send( 'POST', self::base_url() . $path, self::json_args( $payload, self::UPLOAD_TIMEOUT ) );
	}

	public function publish_certificate( string $certificate_id ): void {
		$this->post_json( '/api/integrations/wordpress/certificates/' . rawurlencode( $certificate_id ) . '/publish', array() );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function sign_declaration( array $payload ): array {
		if ( null === $this->key ) {
			if ( isset( $payload['sanitized_manifest_store_b64'] ) ) {
				throw new ApiError( 'declaration_chain_unavailable' );
			}
			$fields = array( 'asset_sha256', 'mime_type', 'insert_offset', 'extra_exclusions', 'training_mining_prohibited', 'attachment_hash', 'declared_label', 'declarant_role', 'source_ai_declared' );
			$result = $this->free_declaration( 'sign', array_intersect_key( $payload, array_flip( $fields ) ) );
			if ( ! self::free_id( $result['declaration_id'] ?? null ) || ( $result['declared_label'] ?? null ) !== $payload['declared_label'] ) {
				throw new ApiError( 'invalid_declaration' );
			}
			return $result;
		}
		return $this->post_json( '/api/integrations/wordpress/declarations/sign', $payload );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function free_declaration( string $operation, array $payload ): array {
		$path = '/api/integrations/wordpress/declarations/free/' . $operation;
		$args = self::json_args( $payload );
		return DeclarationProof::request(
			$path,
			$args['body'],
			function ( array $headers ) use ( $args, $path ): array {
				$args['anonymous'] = true;
				$args['headers']  += $headers;
				return $this->decode( $this->send( 'POST', self::base_url() . $path, $args ) );
			}
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function sign_certificate_copy( string $certificate_id, array $payload ): array {
		return $this->post_json( '/api/integrations/wordpress/certificates/' . rawurlencode( $certificate_id ) . '/sign-copy', $payload );
	}

	private static function free_id( mixed $id ): bool {
		return is_string( $id ) && 1 === preg_match( '/\Adecl-free-[a-f0-9]{16}\z/', $id );
	}

	/** @return array<string, mixed> */
	public function withdraw_declaration( string $declaration_id ): array {
		if ( self::free_id( $declaration_id ) ) {
			$result = $this->free_declaration( 'withdraw', array( 'declaration_id' => $declaration_id ) );
			if ( 'withdrawn' !== ( $result['status'] ?? null ) || ( $result['declaration_id'] ?? null ) !== $declaration_id ) {
				throw new ApiError( 'invalid_withdrawal' );
			}
			return $result;
		}
		return $this->post_json( '/api/integrations/wordpress/declarations/' . rawurlencode( $declaration_id ) . '/withdraw', array() );
	}

	/** @return array<string, mixed> */
	public function site_trust_challenge(): array {
		return $this->post_json( '/api/integrations/wordpress/site/trust/challenge', array() );
	}

	/** @return array<string, mixed> */
	public function site_trust_verify(): array {
		return $this->post_json( '/api/integrations/wordpress/site/trust/verify', array() );
	}

	/** @return array<string, mixed> */
	public function site_notifications(): array {
		return $this->get_json( '/api/integrations/wordpress/site/notifications' );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_site_notifications( array $payload ): array {
		return $this->patch_json( '/api/integrations/wordpress/site/notifications', $payload );
	}

	/** @param array<string, string> $fields */
	public function watermark_download( string $path, array $fields ): Response {
		$form   = ImageFiles::form( $path );
		$fields = array_filter( $fields, static fn ( string $value ): bool => '' !== $value ) + array( 'locale' => str_replace( '_', '-', determine_locale() ) );
		foreach ( $fields as $name => $value ) {
			$form->field( $name, $value );
		}
		return $this->post_multipart( '/api/integrations/wordpress/watermark', $form );
	}

	public function delete( string $path ): void {
		$this->send( 'DELETE', self::base_url() . $path, array() );
	}

	/** @return array<string, mixed> */
	public function decode( Response $response ): array {
		if ( '' === $response->body ) {
			return array();
		}
		$data = json_decode( $response->body, true );
		return is_array( $data ) ? array_filter( $data, 'is_string', ARRAY_FILTER_USE_KEY ) : array();
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array{headers: array<string, string>, body: string, timeout?: int}
	 */
	private static function json_args( array $payload, ?int $timeout = null ): array {
		$encoded = wp_json_encode( $payload );
		if ( ! is_string( $encoded ) ) {
			throw new ApiError( esc_html( ApiError::SERVER ), esc_html__( 'The request payload could not be encoded as JSON.', 'hypertyr' ) );
		}
		$args = array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => $encoded,
		);
		if ( null !== $timeout ) {
			$args['timeout'] = $timeout;
		}
		return $args;
	}

	/**
	 * @param array{anonymous?: bool, timeout?: int, headers?: array<string, string>, body?: string|array<string, scalar>} $args
	 */
	private function send( string $method, string $url, array $args ): Response {
		$authenticated = empty( $args['anonymous'] );
		if ( $authenticated && null === $this->key ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		if ( ! self::is_trusted_base( $url ) ) {
			throw new ApiError( 'insecure_base', esc_html__( 'The hypertyr address must use https.', 'hypertyr' ) );
		}
		$request = array(
			'method'      => $method,
			'redirection' => 0,
			'timeout'     => $args['timeout'] ?? self::TIMEOUT,
			'headers'     => array_merge( $this->site_headers( $authenticated ), $args['headers'] ?? array() ),
		);
		if ( array_key_exists( 'body', $args ) ) {
			$request['body'] = $args['body'];
		}
		$raw = wp_remote_request( $url, $request );
		if ( is_wp_error( $raw ) ) {
			$failure = ApiError::from_transport( $raw );
			throw $failure;
		}
		$response = $this->to_response( $raw );
		if ( $response->status >= 300 ) {
			$error = $this->error_from( $response );
			// Because a mistyped key must not lock the saved connection.
			if ( $authenticated && $error->is_auth_failure() && Connection::key() === $this->key ) {
				do_action( 'hypertyr_key_rejected', $error );
			}
			throw $error;
		}
		return $response;
	}

	/** @param array<mixed> $raw */
	private function to_response( array $raw ): Response {
		$raw_headers = wp_remote_retrieve_headers( $raw );
		$headers     = is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' )
			? (array) $raw_headers->getAll()
			: (array) $raw_headers;
		return new Response(
			(int) wp_remote_retrieve_response_code( $raw ),
			(string) wp_remote_retrieve_body( $raw ),
			array_change_key_case( $headers, CASE_LOWER )
		);
	}

	private function error_from( Response $response ): ApiError {
		$data    = json_decode( $response->body, true );
		$detail  = is_array( $data ) && is_string( $data['detail'] ?? null ) ? $data['detail'] : '';
		$message = is_array( $data ) && is_string( $data['message'] ?? null ) ? $data['message'] : '';
		if ( '' === $message && '' !== $detail ) {
			$message = $detail;
		}
		$code = match ( true ) {
			401 === $response->status => ApiError::INVALID_KEY,
			429 === $response->status => ApiError::RATE_LIMITED,
			503 === $response->status && ApiError::INTAKE_WAIT === $detail => ApiError::INTAKE_WAIT,
			$response->status >= 500  => ApiError::SERVER,
			$response->status >= 300 && $response->status < 400 => 'unexpected_redirect',
			'' !== $detail            => $detail,
			is_array( $data ) && is_string( $data['error'] ?? null ) => $data['error'],
			default                   => 'http_' . $response->status,
		};
		return new ApiError( $code, $message, $response->status, (int) $response->header( 'retry-after' ) );
	}

	/** @return array<string, string> */
	private function site_headers( bool $authenticated ): array {
		if ( ! $authenticated ) {
			return array( 'Accept' => 'application/json' );
		}
		return array(
			'Accept'                    => 'application/json',
			'Authorization'             => 'Bearer ' . (string) $this->key,
			'Accept-Language'           => str_replace( '_', '-', determine_locale() ),
			'X-Hypertyr-Site-Url'       => home_url(),
			'X-Hypertyr-Site-Name'      => wp_strip_all_tags( get_bloginfo( 'name' ) ),
			'X-Hypertyr-Plugin-Version' => PluginInfo::VERSION,
			'X-Hypertyr-WP-Version'     => get_bloginfo( 'version' ),
			'X-Hypertyr-Multisite'      => is_multisite() ? '1' : '0',
			'X-Hypertyr-Source'         => 'wordpress',
		);
	}
}
