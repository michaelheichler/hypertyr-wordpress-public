<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Api\Multipart;
use Hypertyr\Api\Response;
use Hypertyr\Connection\Connection;
use Hypertyr\Support\PluginInfo;

final class MatchingClient {

	public const BASE_PATH        = '/api/integrations/wordpress/matching';
	public const ALLOWED_KINDS    = array( 'exact', 'reencoded', 'cropped' );
	private const TIMEOUT         = 20;
	private const UPLOAD_TIMEOUT  = 60;
	private const COMPARE_TIMEOUT = 30;

	public function __construct(
		private readonly ?string $key,
		private readonly ?\Closure $transport = null
	) {}

	public static function create(): self {
		return new self( Connection::key() );
	}

	public function quota(): MatchingQuota {
		return MatchingQuota::from_array( $this->decode_object( $this->send( 'GET', self::BASE_PATH . '/quota' ) ) );
	}

	/**
	 * @param array{filename: string, bytes: string, mime: string} $file
	 * @return array{fingerprint: string, quota: MatchingQuota}
	 */
	public function fingerprint( array $file, string $operation_id ): array {
		$this->assert_operation_id( $operation_id );
		$form        = ( new Multipart() )
			->file( $file['filename'], $file['bytes'], $file['mime'] )
			->field( 'operation_id', $operation_id );
		$headers     = array(
			'Content-Type'            => $form->content_type(),
			'X-Hypertyr-Operation-Id' => $operation_id,
		);
		$data        = $this->decode_object(
			$this->send(
				'POST',
				self::BASE_PATH . '/fingerprint',
				array(
					'headers' => $headers,
					'body'    => $form->body(),
					'timeout' => self::UPLOAD_TIMEOUT,
				)
			)
		);
		$fingerprint = $data['fingerprint'] ?? null;
		$quota_raw   = $data['quota'] ?? null;
		if ( ! is_string( $fingerprint ) || ! MatchingStore::is_valid_opaque_fingerprint( $fingerprint ) || ! is_array( $quota_raw ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), esc_html__( 'The hypertyr matching service returned an incomplete fingerprint response.', 'hypertyr' ), 503 );
		}
		return array(
			'fingerprint' => $fingerprint,
			'quota'       => MatchingQuota::from_array( $quota_raw ),
		);
	}

	/**
	 * @param list<array{attachment_id: int, fingerprint: string}> $candidates
	 * @return array{matches: list<array{attachment_id: int, kind: string}>, quota: MatchingQuota}
	 */
	public function compare( string $operation_id, string $fingerprint, array $candidates ): array {
		$this->assert_operation_id( $operation_id );
		if ( ! MatchingStore::is_valid_opaque_fingerprint( $fingerprint ) ) {
			throw new MatchingError( esc_html( MatchingError::INVALID_FINGERPRINT ), '', 400 );
		}
		[ $payload, $allowed_ids ] = $this->clean_candidates( $candidates );
		$encoded                   = wp_json_encode(
			array(
				'operation_id' => $operation_id,
				'fingerprint'  => $fingerprint,
				'candidates'   => $payload,
			)
		);
		if ( ! is_string( $encoded ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		$headers     = array(
			'Content-Type'            => 'application/json',
			'X-Hypertyr-Operation-Id' => $operation_id,
		);
		$data        = $this->decode_object(
			$this->send(
				'POST',
				self::BASE_PATH . '/compare',
				array(
					'headers' => $headers,
					'body'    => $encoded,
					'timeout' => self::COMPARE_TIMEOUT,
				)
			)
		);
		$raw_matches = $data['matches'] ?? null;
		$quota_raw   = $data['quota'] ?? null;
		if ( ! is_array( $raw_matches ) || ! is_array( $quota_raw ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), esc_html__( 'The hypertyr matching service returned an incomplete comparison response.', 'hypertyr' ), 503 );
		}
		return array(
			'matches' => $this->parse_matches( $raw_matches, $allowed_ids ),
			'quota'   => MatchingQuota::from_array( $quota_raw ),
		);
	}

	private function assert_operation_id( string $operation_id ): void {
		if ( ! MatchingStore::is_valid_uuid_v4( $operation_id ) ) {
			throw new MatchingError( esc_html( MatchingError::OPERATION_CONFLICT ), esc_html__( 'The matching operation identifier is invalid.', 'hypertyr' ), 409 );
		}
	}

	/**
	 * @param list<array{attachment_id: int, fingerprint: string}> $candidates
	 * @return array{0: list<array{attachment_id: int, fingerprint: string}>, 1: array<int, true>}
	 */
	private function clean_candidates( array $candidates ): array {
		$allowed = array();
		$payload = array();
		foreach ( $candidates as $candidate ) {
			$cid = $candidate['attachment_id'];
			$cfp = $candidate['fingerprint'];
			if ( $cid <= 0 || ! MatchingStore::is_valid_opaque_fingerprint( $cfp ) ) {
				continue;
			}
			$allowed[ $cid ] = true;
			$payload[]       = array(
				'attachment_id' => $cid,
				'fingerprint'   => $cfp,
			);
		}
		if ( count( $payload ) > MatchingQuota::SERVER_MAX_CANDIDATES ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		return array( $payload, $allowed );
	}

	/**
	 * @param array<mixed>     $raw_matches
	 * @param array<int, true> $allowed_ids
	 * @return list<array{attachment_id: int, kind: string}>
	 */
	private function parse_matches( array $raw_matches, array $allowed_ids ): array {
		$matches = array();
		$seen    = array();
		foreach ( $raw_matches as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$matched_id = $item['attachment_id'] ?? null;
			$kind       = $item['kind'] ?? null;
			if ( ! is_int( $matched_id ) || ! isset( $allowed_ids[ $matched_id ] ) || isset( $seen[ $matched_id ] ) ) {
				continue;
			}
			if ( ! is_string( $kind ) || ! in_array( $kind, self::ALLOWED_KINDS, true ) ) {
				continue;
			}
			$seen[ $matched_id ] = true;
			$matches[]           = array(
				'attachment_id' => $matched_id,
				'kind'          => $kind,
			);
		}
		return $matches;
	}

	/** @param array<string, mixed> $args */
	private function send( string $method, string $path, array $args = array() ): Response {
		if ( null === $this->key || '' === $this->key ) {
			throw new MatchingError( esc_html( MatchingError::NOT_CONNECTED ), '', 409 );
		}
		$url = Client::base_url() . $path;
		if ( ! Client::is_trusted_base( $url ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), esc_html__( 'The hypertyr address must use https.', 'hypertyr' ), 503 );
		}
		$extra   = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
		$request = array(
			'method'      => $method,
			'redirection' => 0,
			'timeout'     => is_int( $args['timeout'] ?? null ) ? $args['timeout'] : self::TIMEOUT,
			'headers'     => array_merge( $this->site_headers(), $extra ),
		);
		if ( is_string( $args['body'] ?? null ) ) {
			$request['body'] = $args['body'];
		}
		$raw = null === $this->transport ? wp_remote_request( $url, $request ) : ( $this->transport )( $url, $request );
		if ( $raw instanceof \WP_Error ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), esc_html( $raw->get_error_message() ), 503 );
		}
		if ( ! is_array( $raw ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		$response = $this->to_response( $raw );
		if ( $response->status >= 300 ) {
			$error = $this->error_from( $response );
			if ( $error->is_auth_failure() && function_exists( 'do_action' ) ) {
				do_action( 'hypertyr_key_rejected', new ApiError( $error->detail, $error->getMessage(), $response->status ) );
			}
			throw $error;
		}
		return $response;
	}

	/** @param array<mixed> $raw */
	private function to_response( array $raw ): Response {
		if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
			$status      = (int) wp_remote_retrieve_response_code( $raw );
			$body        = (string) wp_remote_retrieve_body( $raw );
			$raw_headers = wp_remote_retrieve_headers( $raw );
			$headers     = is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' )
				? (array) $raw_headers->getAll()
				: (array) $raw_headers;
			return new Response( $status, $body, array_change_key_case( $headers, CASE_LOWER ) );
		}
		$status  = is_array( $raw['response'] ?? null ) && is_numeric( $raw['response']['code'] ?? null )
			? (int) $raw['response']['code']
			: 0;
		$body    = is_string( $raw['body'] ?? null ) ? $raw['body'] : '';
		$headers = is_array( $raw['headers'] ?? null ) ? $raw['headers'] : array();
		return new Response( $status, $body, array_change_key_case( $headers, CASE_LOWER ) );
	}

	/** @return array<string, mixed> */
	private function decode_object( Response $response ): array {
		if ( '' === $response->body ) {
			return array();
		}
		$decoded = json_decode( $response->body, true );
		if ( ! is_array( $decoded ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		$object = array();
		foreach ( $decoded as $key => $value ) {
			if ( ! is_string( $key ) ) {
				throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
			}
			$object[ $key ] = $value;
		}
		return $object;
	}

	private function error_from( Response $response ): MatchingError {
		$data        = json_decode( $response->body, true );
		$detail      = is_array( $data ) && is_string( $data['detail'] ?? null ) ? sanitize_key( $data['detail'] ) : '';
		$message     = is_array( $data ) && is_string( $data['message'] ?? null ) ? $data['message'] : '';
		$retry_after = max( 0, (int) $response->header( 'retry-after' ) );

		$code = match ( true ) {
			401 === $response->status && MatchingError::KEY_REVOKED === $detail => MatchingError::KEY_REVOKED,
			401 === $response->status => MatchingError::INVALID_KEY,
			403 === $response->status && MatchingError::TIER_NOT_ALLOWED === $detail => MatchingError::TIER_NOT_ALLOWED,
			403 === $response->status && MatchingError::MISSING_SCOPE === $detail => MatchingError::MISSING_SCOPE,
			403 === $response->status => MatchingError::TIER_NOT_ALLOWED,
			400 === $response->status && MatchingError::INVALID_FINGERPRINT === $detail => MatchingError::INVALID_FINGERPRINT,
			409 === $response->status && MatchingError::OPERATION_CONFLICT === $detail => MatchingError::OPERATION_CONFLICT,
			429 === $response->status && MatchingError::MATCHING_QUOTA_EXCEEDED === $detail => MatchingError::MATCHING_QUOTA_EXCEEDED,
			429 === $response->status => MatchingError::RATE_LIMITED,
			503 === $response->status && MatchingError::MATCHING_UNAVAILABLE === $detail => MatchingError::MATCHING_UNAVAILABLE,
			$response->status >= 500 || ( $response->status >= 300 && $response->status < 400 ) => MatchingError::MATCHING_UNAVAILABLE,
			'' !== $detail => $detail,
			default => MatchingError::MATCHING_UNAVAILABLE,
		};

		$details = $this->extract_error_details( $code, $data );
		return new MatchingError( esc_html( $code ), esc_html( $message ), $response->status, $retry_after, $details );
	}

	/** @return array<string, mixed> */
	private function extract_error_details( string $code, mixed $data ): array {
		if ( MatchingError::MATCHING_QUOTA_EXCEEDED !== $code || ! is_array( $data ) || ! is_array( $data['quota'] ?? null ) ) {
			return array();
		}
		try {
			return array( 'quota' => MatchingQuota::from_array( $data['quota'] )->to_array() );
		} catch ( MatchingError ) {
			return array();
		}
	}

	/** @return array<string, string> */
	private function site_headers(): array {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : 'en_US';
		return array(
			'Accept'                    => 'application/json',
			'Accept-Language'           => str_replace( '_', '-', $locale ),
			'Authorization'             => 'Bearer ' . (string) $this->key,
			'X-Hypertyr-Site-Url'       => function_exists( 'home_url' ) ? home_url() : '',
			'X-Hypertyr-Site-Name'      => function_exists( 'get_bloginfo' ) ? wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) : '',
			'X-Hypertyr-Plugin-Version' => PluginInfo::VERSION,
			'X-Hypertyr-WP-Version'     => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			'X-Hypertyr-Multisite'      => function_exists( 'is_multisite' ) && is_multisite() ? '1' : '0',
			'X-Hypertyr-Source'         => 'wordpress',
		);
	}
}
