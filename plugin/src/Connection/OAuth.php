<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Support\Crypto;

final class OAuth {

	public const CLIENT_ID       = 'hypertyr-wordpress';
	public const SCOPE_INSPECT   = Account::SCOPE_INSPECT;
	public const SCOPES          = 'wordpress:account wordpress:test wordpress:inspect wordpress:declare wordpress:watermark';
	public const START_ACTION    = 'hypertyr_connect';
	public const CALLBACK_ACTION = 'hypertyr_oauth_callback';
	private const TRANSIENT      = 'hypertyr_oauth_';

	public function __construct( private readonly string $return_url ) {}

	public function register(): void {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'start' ) );
		add_action( 'admin_post_' . self::CALLBACK_ACTION, array( $this, 'callback' ) );
	}

	public static function start_url(): string {
		return add_query_arg( '_wpnonce', wp_create_nonce( self::START_ACTION ), admin_url( 'admin-post.php?action=' . self::START_ACTION ) );
	}

	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION );
	}

	public static function authorize_url( string $state, string $verifier ): string {
		return add_query_arg(
			rawurlencode_deep(
				array(
					'response_type'         => 'code',
					'client_id'             => self::CLIENT_ID,
					'redirect_uri'          => self::redirect_uri(),
					'code_challenge'        => self::challenge( $verifier ),
					'code_challenge_method' => 'S256',
					'state'                 => $state,
					'scope'                 => self::SCOPES,
					'site_url'              => home_url(),
					'site_name'             => wp_strip_all_tags( get_bloginfo( 'name' ) ),
				)
			),
			Client::public_url( '/connect/authorize' )
		);
	}

	public static function challenge( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	public static function begin(): string {
		$verifier = self::base64url( random_bytes( 48 ) );
		$state    = self::base64url( random_bytes( 24 ) );
		set_transient(
			self::TRANSIENT . $state,
			array(
				'verifier' => $verifier,
				'user'     => get_current_user_id(),
			),
			10 * MINUTE_IN_SECONDS
		);
		return self::authorize_url( $state, $verifier );
	}

	public static function complete( string $state, string $code ): Account {
		$pending  = '' === $state ? false : get_transient( self::TRANSIENT . $state );
		$user     = is_array( $pending ) ? self::pending_user( $pending ) : -1;
		$verifier = is_array( $pending ) && is_string( $pending['verifier'] ?? null ) ? $pending['verifier'] : '';
		if ( ! is_array( $pending ) || get_current_user_id() !== $user || '' === $verifier || '' === $code ) {
			throw new ApiError( 'oauth_state' );
		}
		if ( ! delete_transient( self::TRANSIENT . $state ) ) {
			throw new ApiError( 'oauth_state' );
		}
		$token = self::exchange_token( $code, $verifier );
		return self::connect_token( $token );
	}

	/** @return array<string, mixed> */
	private static function exchange_token( string $code, string $verifier ): array {
		return Connection::client()->post_form(
			'/api/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => self::CLIENT_ID,
				'code_verifier' => $verifier,
			)
		);
	}

	/** @param array<string, mixed> $token */
	private static function connect_token( array $token ): Account {
		$scopes       = Account::parse_scopes( $token['scope'] ?? ( $token['scopes'] ?? null ) );
		$access_token = is_string( $token['access_token'] ?? null ) ? $token['access_token'] : '';
		return Connection::connect(
			SiteKey::parse( $access_token ),
			ConnectionMethod::OAuth,
			array() === $scopes ? null : $scopes
		);
	}

	public function start(): void {
		self::guard();
		check_admin_referer( self::START_ACTION );
		$url  = self::begin();
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		add_filter( 'allowed_redirect_hosts', static fn ( array $hosts ): array => array_merge( $hosts, array( $host ) ) );
		wp_safe_redirect( $url );
		exit;
	}

	public function callback(): void {
		self::guard();
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$error = isset( $_GET['error'] ) && is_string( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $error ) {
			self::clear_pending( $state );
			$this->finish( 'access_denied' === $error ? 'access_denied' : 'oauth_failed' );
		}
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		try {
			self::complete( $state, $code );
		} catch ( ApiError $failure ) {
			if ( Connection::is_unconfirmed() ) {
				Jobs::schedule_confirmation();
				$this->finish( 'unconfirmed' );
			}
			$this->finish( $failure->detail );
		}
		$this->finish( 'connected' );
	}

	public static function clear_pending( string $state ): void {
		if ( '' === $state ) {
			return;
		}
		$pending = get_transient( self::TRANSIENT . $state );
		if ( is_array( $pending ) && self::pending_user( $pending ) === get_current_user_id() ) {
			delete_transient( self::TRANSIENT . $state );
		}
	}

	/** @param array<mixed> $pending */
	private static function pending_user( array $pending ): int {
		$raw = $pending['user'] ?? null;
		return is_int( $raw ) || is_numeric( $raw ) ? (int) $raw : -1;
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only administrators may connect this site.', 'hypertyr' ), 403 );
		}
	}

	private function finish( string $outcome ): never {
		wp_safe_redirect( add_query_arg( 'hypertyr_notice', rawurlencode( $outcome ), $this->return_url ) );
		exit;
	}

	private static function base64url( string $bytes ): string {
		return Crypto::base64( $bytes, true );
	}
}
