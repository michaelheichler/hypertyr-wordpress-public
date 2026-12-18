<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionState;

// Because plan limits and a revoked key are states, not faults, they stay unlogged.
final class ExpectedAnswer {

	public const ARTWORK_PREFIX = '/api/integrations/wordpress/brand-assets/';

	// Because the client reads every bare 429 as a rate limit, an empty code counts too.
	private const CODES = array(
		401 => array( 'key_revoked', 'invalid_key' ),
		403 => array( 'tier_not_allowed', 'monthly_upload_quota_exceeded' ),
		429 => array( 'rate_limited', '' ),
	);

	public static function matches( int $status, string $path, string $body ): bool {
		if ( 409 === $status || ( 404 === $status && str_starts_with( $path, self::ARTWORK_PREFIX ) ) ) {
			return true;
		}
		if ( 401 === $status && ConnectionState::Revoked === Connection::state() ) {
			return true;
		}
		return in_array( self::code( $body ), self::CODES[ $status ] ?? array(), true );
	}

	// Because only the decision needs the code, the record never stores it.
	public static function code( string $body ): string {
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$detail = $data['detail'] ?? null;
		foreach ( array( $detail, is_array( $detail ) ? ( $detail['code'] ?? null ) : null, $data['error'] ?? null, $data['code'] ?? null ) as $candidate ) {
			if ( is_string( $candidate ) && 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}
}
