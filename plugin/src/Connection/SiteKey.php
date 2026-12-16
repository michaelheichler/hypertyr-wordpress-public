<?php

declare(strict_types=1);

namespace Hypertyr\Connection;

use Hypertyr\Api\ApiError;

final class SiteKey {

	private function __construct( public readonly string $value ) {}

	public static function parse( string $raw ): self {
		$key = trim( $raw );
		if ( ! preg_match( '/^htyr_live_[A-Za-z0-9_\-]{16,}$/', $key ) ) {
			throw new ApiError( esc_html( ApiError::INVALID_KEY ), esc_html__( 'This does not look like a hypertyr site key. Keys start with htyr_live_.', 'hypertyr' ) );
		}
		return new self( $key );
	}
}
