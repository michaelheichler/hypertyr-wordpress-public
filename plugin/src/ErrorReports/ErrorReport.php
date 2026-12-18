<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

use Hypertyr\Admin\PhpSecurityNotice;
use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Support\PluginInfo;

// Because WordPress.org guideline 7 applies, only connected sites send on their own.
/**
 * @phpstan-import-type Record from FailureRecord
 * @phpstan-type Payload array{schema: int, source: string, plugin_version: string, wp_version: string, php_version: string, records: list<Record>, description: ?string}
 * @phpstan-type RequestArgs array{timeout: int, redirection: int, user-agent: string, headers: array<string, string>, body: string}
 */
final class ErrorReport {

	public const ROUTE           = '/api/v1/public/wordpress/error-reports';
	public const SCHEMA          = 1;
	public const MAX_BYTES       = 32768;
	public const MAX_DESCRIPTION = 1000;
	public const RETRY_GAP       = 15 * MINUTE_IN_SECONDS;
	public const TIMEOUT         = 5;
	public const ACCEPTED        = 202;
	public const UNKNOWN_VERSION = '0.0';
	private const FLOORS_METHOD  = 'accept_remote_floors';
	private const VERSION_PREFIX = '/\A\d{1,3}\.\d{1,3}(?!\d)(?:\.\d{1,3}(?!\d))?/';

	public static function send_automatic(): bool {
		if ( ! Connection::is_usable() || 0 === ErrorLog::count() ) {
			return false;
		}
		ErrorLog::mark_attempt();
		return self::send( 'automatic', null );
	}

	public static function send_consent( string $description ): ConsentResult {
		$clean = mb_substr( trim( sanitize_textarea_field( $description ) ), 0, self::MAX_DESCRIPTION );
		if ( '' === $clean && 0 === ErrorLog::count() ) {
			return ConsentResult::Nothing;
		}
		return self::send( 'consent', '' === $clean ? null : $clean ) ? ConsentResult::Sent : ConsentResult::Failed;
	}

	// Because the user must never wait, a successful contact only queues the send.
	public static function after_contact( string $url ): void {
		if ( str_starts_with( (string) HttpFailure::hypertyr_path( $url ), self::ROUTE ) || ! self::due() ) {
			return;
		}
		if ( did_action( 'action_scheduler_init' ) > 0 && ! as_has_scheduled_action( Jobs::SEND_ERRORS, array(), Jobs::GROUP ) ) {
			as_enqueue_async_action( Jobs::SEND_ERRORS, array(), Jobs::GROUP );
		}
	}

	/**
	 * @param list<Record> $records
	 * @return Payload
	 */
	public static function payload( string $source, ?string $description, array $records ): array {
		return array(
			'schema'         => self::SCHEMA,
			'source'         => $source,
			'plugin_version' => self::version( PluginInfo::VERSION ),
			'wp_version'     => self::version( (string) get_bloginfo( 'version' ) ),
			'php_version'    => self::version( PHP_VERSION ),
			'records'        => $records,
			'description'    => 'consent' === $source ? $description : null,
		);
	}

	/**
	 * @param Payload $payload
	 * @return Payload
	 */
	public static function fit( array $payload ): array {
		while ( array() !== $payload['records'] && self::size( $payload ) > self::MAX_BYTES ) {
			array_shift( $payload['records'] );
		}
		return $payload;
	}

	/** @param Payload $payload */
	private static function size( array $payload ): int {
		return strlen( (string) wp_json_encode( $payload ) );
	}

	/**
	 * @param array<mixed> $floors
	 * @return array<string, string>
	 */
	public static function clean_floors( array $floors ): array {
		$clean = array();
		foreach ( $floors as $branch => $patch ) {
			if ( is_string( $branch ) && is_string( $patch ) && preg_match( '/\A\d+\.\d+\z/', $branch ) && preg_match( '/\A\d+\.\d+\.\d+\z/', $patch ) ) {
				$clean[ $branch ] = $patch;
			}
		}
		return $clean;
	}

	private static function due(): bool {
		return Connection::is_usable() && ErrorLog::count() > 0 && time() - ErrorLog::attempted_at() >= self::RETRY_GAP;
	}

	private static function send( string $source, ?string $description ): bool {
		$payload = self::fit( self::payload( $source, $description, ErrorLog::records() ) );
		$answer  = self::post( $payload );
		if ( null === $answer ) {
			return false;
		}
		ErrorLog::forget( array_column( $payload['records'], 'local_ref' ) );
		self::pass_floors( $answer['php_floors'] ?? null, self::FLOORS_METHOD );
		return true;
	}

	/**
	 * @param Payload $payload
	 * @return array<mixed>|null
	 */
	private static function post( array $payload ): ?array {
		$url  = Client::base_url() . self::ROUTE;
		$body = wp_json_encode( $payload );
		if ( ! is_string( $body ) || ! Client::is_trusted_base( $url ) ) {
			return null;
		}
		$response = wp_remote_post( $url, self::request( $body ) );
		if ( is_wp_error( $response ) || self::ACCEPTED !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $answer ) ? $answer : array();
	}

	/** @return RequestArgs */
	private static function request( string $body ): array {
		return array(
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			// Because the core user agent names the site address, the report sends its own.
			'user-agent'  => 'hypertyr-wordpress/' . PluginInfo::VERSION,
			'headers'     => array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'        => $body,
		);
	}

	// Because the floors method ships on the PHP 8.3 branch, each branch works alone.
	private static function pass_floors( mixed $floors, string $method ): void {
		if ( is_array( $floors ) && method_exists( PhpSecurityNotice::class, $method ) ) {
			PhpSecurityNotice::$method( self::clean_floors( $floors ) );
		}
	}

	// Because the backend rejects a report whose version misses its pattern.
	public static function version( string $raw ): string {
		return preg_match( self::VERSION_PREFIX, $raw, $match ) ? $match[0] : self::UNKNOWN_VERSION;
	}
}
