<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Brand\ArtworkSync;
use Hypertyr\ErrorReports\ErrorLog;
use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\ArtworkSchedule;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Support\Crypto;

final class Connection {

	public const GRACE_PERIOD = 7 * DAY_IN_SECONDS;
	private const SITE_ROUTE  = '/api/integrations/wordpress/site';

	private static ?\Closure $client_factory = null;

	public static function use_client_factory( ?\Closure $factory ): void {
		self::$client_factory = $factory;
	}

	public static function client( ?string $key = null ): Client {
		$key = $key ?? ( self::is_usable() ? self::store()->key() : null );
		return null === self::$client_factory ? new Client( $key ) : ( self::$client_factory )( $key );
	}

	public static function key(): ?string {
		return self::is_usable() ? self::store()->key() : null;
	}

	public static function state(): ConnectionState {
		return self::state_of( self::store()->read() );
	}

	/** @param array<mixed> $data */
	public static function state_of( array $data, ?string $home = null ): ConnectionState {
		if ( empty( $data['key'] ) ) {
			return ConnectionState::Disconnected;
		}
		if ( ! empty( $data['revoked'] ) ) {
			return ConnectionState::Revoked;
		}
		if ( array_key_exists( 'home', $data ) && ( ! is_string( $data['home'] ) || '' === $data['home'] || ( $home ?? get_option( 'home' ) ) !== $data['home'] ) ) {
			return ConnectionState::KeyUnreadable;
		}
		if ( ! is_string( $data['key'] ) || null === Crypto::open( $data['key'] ) ) {
			return ConnectionState::KeyUnreadable;
		}
		$ends = self::grace_end( $data );
		if ( null === $ends ) {
			return ConnectionState::Connected;
		}
		return time() > $ends ? ConnectionState::Expired : ConnectionState::Grace;
	}

	public static function grace_ends_at(): ?int {
		return self::grace_end( self::store()->read() );
	}

	/** @param array<mixed> $data */
	private static function grace_end( array $data ): ?int {
		$failing_since = self::int_value( $data['failing_since'] ?? 0 );
		return 0 === $failing_since ? null : $failing_since + self::GRACE_PERIOD;
	}

	public static function is_usable(): bool {
		return self::state()->is_usable();
	}

	public static function account(): Account {
		$site = self::store()->read()['site'] ?? array();
		return Account::from_array( is_array( $site ) ? $site : array() );
	}

	// Because a locked or missing link must not unlock backend capabilities.
	public static function effective_account(): Account {
		return self::is_usable() ? self::account() : Account::local();
	}

	public static function service(): string {
		return match ( self::state() ) {
			ConnectionState::Connected     => 'ready',
			ConnectionState::Grace         => 'unreachable',
			ConnectionState::Expired       => 'paused',
			ConnectionState::Disconnected  => 'local',
			default                        => 'reconnect',
		};
	}

	/**
	 * @return array{state: string, account: Account, connected_at: int, checked_at: int, grace_ends: int, method: string}
	 */
	public static function summary(): array {
		$data = self::store()->read();
		return array(
			'state'        => self::state()->value,
			'account'      => self::account(),
			'connected_at' => self::int_value( $data['connected_at'] ?? 0 ),
			'checked_at'   => self::int_value( $data['checked_at'] ?? 0 ),
			'grace_ends'   => (int) self::grace_ends_at(),
			'method'       => is_string( $data['method'] ?? null ) ? $data['method'] : '',
		);
	}

	public static function has_scope( string $scope ): bool {
		return self::is_usable() && self::account()->has_scope( $scope );
	}

	public static function can_match(): bool {
		return self::is_usable() && self::account()->can_match();
	}

	public static function needs_reconnect_for_matching(): bool {
		return self::is_usable() && self::account()->can( 'protect' ) && ! self::account()->has_scope( Account::SCOPE_INSPECT );
	}

	/** @param array<int, string>|null $granted_scopes */
	public static function connect( SiteKey $key, ConnectionMethod $method, ?array $granted_scopes = null ): Account {
		try {
			$account = Account::from_array( self::fetch_site( self::client( $key->value ) ) );
		} catch ( ApiError $error ) {
			// Because the exchange revoked the old key, only this one still works.
			if ( ConnectionMethod::OAuth === $method && ! $error->is_auth_failure() && ApiError::PLAN_REQUIRED !== $error->detail ) {
				self::store()->save_unconfirmed( $key, Account::local()->with_scopes( $granted_scopes ?? array() ), $method );
			}
			throw $error;
		}
		if ( array() === $account->scopes && null !== $granted_scopes ) {
			$account = $account->with_scopes( $granted_scopes );
		}
		self::store()->save_key( $key, $account, $method );
		self::announce( $account );
		return $account;
	}

	private static function announce( Account $account ): void {
		( new ArtworkSync() )->after_sign_in( $account );
		EventQueue::record( 'connected' );
	}

	public static function is_unconfirmed(): bool {
		return self::is_usable() && ! empty( self::store()->read()['unconfirmed'] );
	}

	// Because a foreign page can answer with 200, only a site record counts.
	/** @return array<string, mixed> */
	private static function fetch_site( Client $client ): array {
		try {
			$site = $client->get_json( self::SITE_ROUTE );
		} catch ( ApiError $error ) {
			// Because this route needs no paid feature, the account itself has no plan.
			throw ApiError::TIER === $error->detail ? new ApiError( esc_html( ApiError::PLAN_REQUIRED ), '', (int) $error->status ) : $error;
		}
		if ( ! is_string( $site['connected_site_id'] ?? null ) || '' === $site['connected_site_id'] ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		return $site;
	}

	public static function refresh(): Account {
		$data = self::store()->read();
		if ( ! self::state_of( $data )->is_usable() ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		try {
			$raw     = self::fetch_site( self::client() );
			$account = Account::from_array( $raw );
		} catch ( ApiError $error ) {
			if ( ApiError::PLAN_REQUIRED === $error->detail ) {
				self::sign_out();
			} else {
				self::store()->write( self::after_failure( $data, $error ) );
			}
			throw $error;
		}
		$account = self::preserve_token_scopes( $account, $raw, $data );
		return self::save_refresh( $data, $account );
	}

	/**
	 * @param array<string, mixed> $raw
	 * @param array<string, mixed> $data
	 */
	private static function preserve_token_scopes( Account $account, array $raw, array $data ): Account {
		if ( array_key_exists( 'scopes', $raw ) || array_key_exists( 'scope', $raw ) ) {
			return $account;
		}
		$site   = is_array( $data['site'] ?? null ) ? $data['site'] : array();
		$stored = Account::parse_scopes( $site['scopes'] ?? null );
		return array() === $stored ? $account : $account->with_scopes( $stored );
	}

	/** @param array<string, mixed> $data */
	private static function save_refresh( array $data, Account $account ): Account {
		$data['site']          = $account->to_array();
		$data['checked_at']    = time();
		$data['failing_since'] = 0;
		$data['revoked']       = false;
		$unconfirmed           = ! empty( $data['unconfirmed'] );
		unset( $data['unconfirmed'] );
		self::store()->write( $data );
		if ( $unconfirmed ) {
			self::announce( $account );
		} else {
			( new ArtworkSync() )->after_refresh( $account );
		}
		return $account;
	}

	public static function disconnect(): void {
		$expired = ConnectionState::Expired === self::state();
		try {
			self::client( $expired ? self::store()->key() : null )->delete( self::SITE_ROUTE );
		} catch ( ApiError $error ) {
			// Because grace already ended, an administrator can always leave.
			if ( ! $expired || ! $error->is_transient() ) {
				self::rethrow_unless_gone( $error );
			}
		}
		self::sign_out();
	}

	private static function sign_out(): void {
		do_action( ArtworkSchedule::CANCEL );
		EventQueue::record( 'disconnected' );
		EventQueue::clear();
		ErrorLog::clear();
		self::store()->forget();
	}

	public static function mark_revoked(): void {
		do_action( ArtworkSchedule::CANCEL );
		$data = self::store()->read();
		if ( ! empty( $data['key'] ) && empty( $data['revoked'] ) ) {
			$data['revoked'] = true;
			self::store()->write( $data );
		}
		EventQueue::clear();
		ErrorLog::clear();
	}

	/** @param array<mixed> $quota */
	public static function update_quota( array $quota ): void {
		$data         = self::store()->read();
		$data['site'] = self::account()->with_quota( $quota )->to_array();
		self::store()->write( $data );
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private static function after_failure( array $data, ApiError $error ): array {
		if ( $error->is_auth_failure() ) {
			$data['revoked'] = true;
		} elseif ( empty( $data['failing_since'] ) ) {
			$data['failing_since'] = time();
		}
		return $data;
	}

	private static function int_value( mixed $value ): int {
		return is_int( $value ) || is_float( $value ) || is_numeric( $value ) ? (int) $value : 0;
	}

	private static function rethrow_unless_gone( ApiError $error ): void {
		$already_gone = $error->is_auth_failure() || in_array( $error->detail, array( ApiError::NOT_CONNECTED, ApiError::TIER ), true );
		if ( ! $already_gone ) {
			throw $error;
		}
	}

	private static function store(): ConnectionStore {
		return new ConnectionStore();
	}
}
