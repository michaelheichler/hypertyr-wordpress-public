<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

// Because records stay anonymous, only enums, numbers and checked names pass.
/**
 * @phpstan-type Record array{local_ref: string, ref: ?string, at: string, side: string, class: string, status: ?int, operation: string, duration_ms: ?int, attempts: int, exception: ?string, location: ?string}
 * @phpstan-type Fields array{side: string, class: string, operation: string, ref?: mixed, status?: mixed, duration_ms?: mixed, attempts?: mixed, exception?: mixed, location?: mixed}
 */
final class FailureRecord {

	public const SIDES = array( 'site', 'network', 'backend' );

	public const CLASSES = array(
		'timeout',
		'dns',
		'tls',
		'refused',
		'blocked_request',
		'http_4xx',
		'http_5xx',
		'invalid_response',
		'php_exception',
		'php_error',
		'memory_limit',
		'time_limit',
	);

	public const OPERATIONS = array(
		'check_submit',
		'result_poll',
		'certificate',
		'account_state',
		'service_status',
		'declaration_sign',
		'watermark',
		'artwork_download',
		'protection_sync',
		'matching',
		'analytics',
		'background_step',
		'rest_request',
		'admin_page',
		'site_page',
		'other_request',
	);

	public const PHP_CLASSES = array( 'php_exception', 'php_error' );

	private const MAX_DURATION_MS = 600000;
	private const MAX_ATTEMPTS    = 1000;
	private const REF_PATTERN     = '/\A[a-f0-9]{32}\z/';
	private const CLASS_PATTERN   = '/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/';
	public const PLACE_PATTERN    = '/\A(?:(?:src|lib)(?:\/[A-Za-z0-9_\-][A-Za-z0-9_\-.]*)+\.php|hypertyr\.php|uninstall\.php):[1-9][0-9]{0,6}\z/';
	private const AT_PATTERN      = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00Z\z/';
	private const UUID_PATTERN    = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

	/**
	 * @param Fields $fields
	 * @return Record|null
	 */
	public static function create( array $fields, int $now = 0 ): ?array {
		return self::clean(
			array(
				'local_ref' => wp_generate_uuid4(),
				'at'        => gmdate( 'Y-m-d\TH:i:00\Z', $now > 0 ? $now : time() ),
			) + $fields
		);
	}

	/**
	 * @param array<mixed> $raw
	 * @return Record|null
	 */
	public static function clean( array $raw ): ?array {
		$failure_class = $raw['class'] ?? null;
		$side          = $raw['side'] ?? null;
		$operation     = $raw['operation'] ?? null;
		$local_ref     = $raw['local_ref'] ?? null;
		$at            = $raw['at'] ?? null;
		if ( ! self::listed( $side, self::SIDES ) || ! self::listed( $failure_class, self::CLASSES ) || ! self::listed( $operation, self::OPERATIONS ) ) {
			return null;
		}
		if ( ! self::matches( $local_ref, self::UUID_PATTERN ) || ! self::matches( $at, self::AT_PATTERN ) ) {
			return null;
		}
		$php       = in_array( $failure_class, self::PHP_CLASSES, true );
		$ref       = $raw['ref'] ?? null;
		$exception = $raw['exception'] ?? null;
		$location  = $raw['location'] ?? null;
		return array(
			'local_ref'   => $local_ref,
			'ref'         => self::matches( $ref, self::REF_PATTERN ) ? $ref : null,
			'at'          => $at,
			'side'        => $side,
			'class'       => $failure_class,
			'status'      => self::bounded( $raw['status'] ?? null, 100, 599 ),
			'operation'   => $operation,
			'duration_ms' => self::bounded( $raw['duration_ms'] ?? null, 0, self::MAX_DURATION_MS ),
			'attempts'    => self::bounded( $raw['attempts'] ?? null, 1, self::MAX_ATTEMPTS ) ?? 1,
			'exception'   => $php && self::matches( $exception, self::CLASS_PATTERN ) ? self::short( $exception ) : null,
			'location'    => $php && self::matches( $location, self::PLACE_PATTERN ) ? $location : null,
		);
	}

	/** @param Record $record */
	public static function logged_at( array $record ): int {
		$time = strtotime( $record['at'] );
		return false === $time ? 0 : $time;
	}

	/**
	 * @param Record $earlier
	 * @param Record $later
	 */
	public static function repeats( array $earlier, array $later ): bool {
		foreach ( array( 'ref', 'side', 'class', 'status', 'operation', 'exception', 'location' ) as $field ) {
			if ( $earlier[ $field ] !== $later[ $field ] ) {
				return false;
			}
		}
		return null === $later['ref'];
	}

	/**
	 * @param list<string> $allowed
	 * @phpstan-assert-if-true string $value
	 */
	private static function listed( mixed $value, array $allowed ): bool {
		return is_string( $value ) && in_array( $value, $allowed, true );
	}

	/** @phpstan-assert-if-true string $value */
	private static function matches( mixed $value, string $pattern ): bool {
		return is_string( $value ) && 1 === preg_match( $pattern, $value );
	}

	private static function bounded( mixed $value, int $min, int $max ): ?int {
		if ( ! is_int( $value ) ) {
			return null;
		}
		return max( $min, min( $max, $value ) );
	}

	private static function short( string $class_name ): string {
		return substr( ltrim( $class_name, '\\' ), 0, 200 );
	}
}
