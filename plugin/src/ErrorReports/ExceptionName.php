<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

// Because a third-party class name can name a customer, only own and PHP classes pass.
final class ExceptionName {

	// Because a fatal can name a class that no longer loads, PHP's own names stay listed.
	public const INTERNAL = array(
		'ArgumentCountError',
		'ArithmeticError',
		'AssertionError',
		'BadFunctionCallException',
		'BadMethodCallException',
		'CompileError',
		'DivisionByZeroError',
		'DomainException',
		'Error',
		'ErrorException',
		'Exception',
		'InvalidArgumentException',
		'JsonException',
		'LengthException',
		'LogicException',
		'OutOfBoundsException',
		'OutOfRangeException',
		'OverflowException',
		'ParseError',
		'RangeException',
		'RuntimeException',
		'TypeError',
		'UnderflowException',
		'UnexpectedValueException',
		'UnhandledMatchError',
		'ValueError',
	);

	private const OWN_PREFIX = 'Hypertyr\\';

	public static function shareable( ?string $name ): ?string {
		$name = null === $name ? '' : ltrim( $name, '\\' );
		if ( '' === $name ) {
			return null;
		}
		if ( str_starts_with( $name, self::OWN_PREFIX ) || in_array( $name, self::INTERNAL, true ) ) {
			return $name;
		}
		return self::internal( $name ) ? $name : null;
	}

	private static function internal( string $name ): bool {
		if ( ! class_exists( $name, false ) && ! interface_exists( $name, false ) ) {
			return false;
		}
		return ( new \ReflectionClass( $name ) )->isInternal();
	}
}
