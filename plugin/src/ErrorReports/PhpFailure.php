<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

use Hypertyr\Api\ApiError;
use Hypertyr\Support\PluginInfo;

// Because only hypertyr code is in scope, a fault outside the plugin folder stays out.
/**
 * @phpstan-import-type Record from FailureRecord
 * @phpstan-type FatalError array{type: int, message: string, file: string, line: int}
 */
final class PhpFailure {

	private const FATAL_TYPES = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

	/** @return Record|null */
	public static function from_throwable( \Throwable $error, string $operation ): ?array {
		// Because the request layer already logged each ApiError, a second record adds noise.
		if ( $error instanceof ApiError ) {
			return null;
		}
		$location = self::location( $error->getFile(), $error->getLine() ) ?? self::trace_location( $error->getTrace() );
		if ( null === $location ) {
			return null;
		}
		return FailureRecord::create(
			array(
				'side'      => 'site',
				'class'     => 'php_exception',
				'operation' => $operation,
				'exception' => ExceptionName::shareable( get_class( $error ) ),
				'location'  => $location,
			)
		);
	}

	/**
	 * @param array<mixed>|null $error the result of error_get_last()
	 * @return Record|null
	 */
	public static function from_fatal( ?array $error, string $operation ): ?array {
		if ( null === $error || ! in_array( $error['type'] ?? null, self::FATAL_TYPES, true ) ) {
			return null;
		}
		$message  = is_string( $error['message'] ?? null ) ? $error['message'] : '';
		$location = self::location( is_string( $error['file'] ?? null ) ? $error['file'] : '', is_int( $error['line'] ?? null ) ? $error['line'] : 0 );
		$thrown   = preg_match( '/\AUncaught ([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)/', $message, $match ) ? $match[1] : null;
		if ( null !== $thrown ) {
			$location ??= self::message_location( $message );
		}
		if ( null === $location ) {
			return null;
		}
		return FailureRecord::create( self::fatal_fields( $message, $thrown, $location ) + array( 'operation' => $operation ) );
	}

	public static function relative( string $file ): ?string {
		$root = wp_normalize_path( trailingslashit( dirname( PluginInfo::file() ) ) );
		$path = wp_normalize_path( $file );
		if ( '' === $file || ! str_starts_with( $path, $root ) || str_contains( $path, '/../' ) ) {
			return null;
		}
		return substr( $path, strlen( $root ) );
	}

	/** @return array{side: string, class: string, exception?: ?string, location?: string} */
	private static function fatal_fields( string $message, ?string $thrown, string $location ): array {
		if ( str_starts_with( $message, 'Allowed memory size' ) || str_starts_with( $message, 'Out of memory' ) ) {
			return array(
				'side'  => 'site',
				'class' => 'memory_limit',
			);
		}
		if ( str_starts_with( $message, 'Maximum execution time' ) ) {
			return array(
				'side'  => 'site',
				'class' => 'time_limit',
			);
		}
		return array(
			'side'      => 'site',
			'class'     => null === $thrown ? 'php_error' : 'php_exception',
			'exception' => ExceptionName::shareable( $thrown ),
			'location'  => $location,
		);
	}

	// Because the backend accepts only src, lib and the two root files as a location.
	public static function location( string $file, int $line ): ?string {
		$relative = self::relative( $file );
		if ( null === $relative || $line <= 0 ) {
			return null;
		}
		$location = $relative . ':' . $line;
		return 1 === preg_match( FailureRecord::PLACE_PATTERN, $location ) ? $location : null;
	}

	/** @param array<int, array<string, mixed>> $trace */
	private static function trace_location( array $trace ): ?string {
		foreach ( $trace as $frame ) {
			$found = self::location( is_string( $frame['file'] ?? null ) ? $frame['file'] : '', is_int( $frame['line'] ?? null ) ? $frame['line'] : 0 );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}

	private static function message_location( string $message ): ?string {
		preg_match_all( '/^#\d+ (.+?)\((\d+)\):/m', $message, $frames, PREG_SET_ORDER );
		foreach ( $frames as $frame ) {
			$found = self::location( $frame[1], (int) $frame[2] );
			if ( null !== $found ) {
				return $found;
			}
		}
		return null;
	}
}
