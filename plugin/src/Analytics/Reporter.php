<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;

// Because reporting must never disturb the site, every failure stays silent.
/**
 * @phpstan-import-type ReportableCounts from AnalyticsQueue
 * @phpstan-type ReportPayload array{schema: int, counts: ReportableCounts}
 * @phpstan-type RequestArgs array{timeout: int, blocking: bool, redirection: int, headers: array<string, string>, body: string}
 */
final class Reporter {

	public const ROUTE             = '/api/v1/public/wordpress/analytics';
	public const FORGET_ROUTE      = '/api/v1/public/wordpress/analytics/forget';
	public const SCHEMA            = 2;
	public const TIMEOUT           = 3;
	public const MAX_BATCHES       = 10;
	private const DROP_CODES       = array( 200, 202, 204, 400, 413 );
	private const FORGET_DONE_CODE = array( 200, 202, 204, 400, 404 );

	public static function flush( bool $blocking = true ): int {
		$chunks = self::prepare_chunks();
		if ( array() === $chunks || ! self::trusted() ) {
			return 0;
		}
		$sent = 0;
		foreach ( $chunks as $chunk ) {
			if ( ! self::send( $chunk, $blocking ) ) {
				break;
			}
			$sent += self::total( $chunk );
		}
		return $sent;
	}

	/**
	 * @param ReportableCounts $counts
	 * @return ReportPayload
	 */
	public static function payload( array $counts ): array {
		return array(
			'schema' => self::SCHEMA,
			'counts' => $counts,
		);
	}

	// Because erasure cannot retry without the legacy id, keep it until the server confirms.
	public static function forget(): void {
		$install = InstallId::existing();
		AnalyticsQueue::clear();
		if ( '' === $install ) {
			InstallId::forget();
			return;
		}
		if ( ! Connection::is_usable() || ! self::trusted() ) {
			InstallId::mark_forget_pending();
			return;
		}
		$response = wp_remote_post( Client::base_url() . self::FORGET_ROUTE, self::request( array( 'install_id' => $install ), true ) );
		if ( ! is_wp_error( $response ) && in_array( (int) wp_remote_retrieve_response_code( $response ), self::FORGET_DONE_CODE, true ) ) {
			InstallId::forget();
			return;
		}
		InstallId::mark_forget_pending();
	}

	/** @return list<ReportableCounts> */
	private static function prepare_chunks(): array {
		if ( ! Connection::is_usable() ) {
			AnalyticsQueue::clear();
			return array();
		}
		if ( ! Consent::any() ) {
			AnalyticsQueue::clear();
			if ( InstallId::forget_pending() ) {
				self::forget();
			}
			return array();
		}
		if ( ! Consent::interaction() ) {
			AnalyticsQueue::keep_only_site();
		}
		return array_slice( AnalyticsQueue::chunks( AnalyticsQueue::reportable( Consent::interaction() ) ), 0, self::MAX_BATCHES );
	}

	/** @param ReportableCounts $counts */
	private static function send( array $counts, bool $blocking ): bool {
		$response = wp_remote_post( Client::base_url() . self::ROUTE, self::request( self::payload( $counts ), $blocking ) );
		if ( ! $blocking ) {
			AnalyticsQueue::subtract( $counts );
			return true;
		}
		if ( is_wp_error( $response ) || ! in_array( (int) wp_remote_retrieve_response_code( $response ), self::DROP_CODES, true ) ) {
			return false;
		}
		AnalyticsQueue::subtract( $counts );
		return true;
	}

	/**
	 * @param array<string, mixed> $body
	 * @return RequestArgs
	 */
	private static function request( array $body, bool $blocking ): array {
		return array(
			'timeout'     => self::TIMEOUT,
			'blocking'    => $blocking,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => (string) wp_json_encode( $body ),
		);
	}

	/** @param ReportableCounts $counts */
	private static function total( array $counts ): int {
		$sum = 0;
		foreach ( $counts as $metrics ) {
			if ( is_array( $metrics ) ) {
				$sum += array_sum( $metrics );
			}
		}
		return $sum;
	}

	private static function trusted(): bool {
		return Client::is_trusted_base( Client::base_url() );
	}
}
