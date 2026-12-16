<?php

declare(strict_types=1);

namespace Hypertyr\Config;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;

final class Config {

	private const TTL           = DAY_IN_SECONDS;
	private const RETRY_BACKOFF = HOUR_IN_SECONDS;

	/** @var array<string, array<string, mixed>> */
	private static array $memo = array();

	/** @return array<string, mixed> */
	public static function get(): array {
		$language = self::language();
		if ( ! isset( self::$memo[ $language ] ) ) {
			$store                   = new ConfigStore();
			$cached                  = $store->entry( $language )['config'] ?? array();
			self::$memo[ $language ] = array_replace_recursive( $store->bundled( $language ), $cached );
		}
		return self::$memo[ $language ];
	}

	public static function text( string $key ): string {
		$texts = self::get()['texts'] ?? null;
		return is_array( $texts ) && is_string( $texts[ $key ] ?? null ) ? $texts[ $key ] : '';
	}

	public static function link( string $key ): string {
		$links = self::get()['links'] ?? null;
		return is_array( $links ) && is_string( $links[ $key ] ?? null ) ? $links[ $key ] : '';
	}

	public static function refresh_if_stale(): void {
		$entry = ( new ConfigStore() )->entry( self::language() );
		$due   = time() - ( $entry['fetched_at'] ?? 0 ) > self::TTL;
		$calm  = time() - ( $entry['failed_at'] ?? 0 ) > self::RETRY_BACKOFF;
		if ( $due && $calm ) {
			self::refresh();
		}
	}

	/** @return array<string, mixed>|null */
	public static function refresh( ?Client $client = null ): ?array {
		$language = self::language();
		unset( self::$memo[ $language ] );
		if ( ! Connection::is_usable() ) {
			return null;
		}
		$store = new ConfigStore();
		try {
			$config = ( $client ?? Connection::client() )->get_json( '/api/integrations/wordpress/config', array( 'locale' => 'de' === $language ? 'de_DE' : 'en_US' ) );
		} catch ( ApiError ) {
			$store->mark_failed( $language );
			return null;
		}
		if ( ! isset( $config['texts'] ) || ! is_array( $config['texts'] ) ) {
			$store->mark_failed( $language );
			return null;
		}
		$store->save( $language, $config );
		return $config;
	}

	public static function language(): string {
		$locale = is_admin() ? get_user_locale() : determine_locale();
		return str_starts_with( $locale, 'de' ) ? 'de' : 'en';
	}

	public static function forget(): void {
		self::$memo = array();
	}
}
