<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SvgPathDataValidator {

	private const ALLOWED_CHARS  = '/\A[MmZzLlHhVvCcSsQqTtAa0-9eE.,+\- ]+\z/';
	private const NUMBER_PATTERN = '/\G[+-]?(?:\d+\.\d+|\.\d+|\d+)(?:[eE][+-]?\d+)?/';
	private const FLAG_PATTERN   = '/\G[01]/';
	private const COMMAND_ARITY  = array(
		'Z' => 0,
		'z' => 0,
		'H' => 1,
		'h' => 1,
		'V' => 1,
		'v' => 1,
		'M' => 2,
		'm' => 2,
		'L' => 2,
		'l' => 2,
		'T' => 2,
		't' => 2,
		'S' => 4,
		's' => 4,
		'Q' => 4,
		'q' => 4,
		'C' => 6,
		'c' => 6,
		'A' => 7,
		'a' => 7,
	);

	public function validate( string $path ): void {
		$length = strlen( $path );
		if ( 0 === $length || $length > ProductLockupLimits::MAX_PATH_BYTES || trim( $path, ' ' ) !== $path ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG path data is empty, oversized, or padded with whitespace.' );
		}
		if ( 1 !== preg_match( self::ALLOWED_CHARS, $path ) || ( 'M' !== $path[0] && 'm' !== $path[0] ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG path data contains disallowed characters or does not start with a MoveTo command.' );
		}
		$offset = 0;
		while ( $offset < $length ) {
			$command = $path[ $offset ];
			if ( ! isset( self::COMMAND_ARITY[ $command ] ) ) {
				throw new BrandVerificationException( 'invalid_svg', 'SVG path data contains an unexpected token.' );
			}
			$offset = $this->consume_command_arguments( $path, $command, $offset + 1 );
		}
	}

	private function consume_command_arguments( string $path, string $command, int $offset ): int {
		$offset = $this->skip_spaces( $path, $offset );
		if ( 0 === self::COMMAND_ARITY[ $command ] ) {
			return $offset;
		}
		$length = strlen( $path );
		$offset = $this->consume_tuple( $path, $command, $offset );
		$offset = $this->skip_spaces( $path, $offset );
		while ( $offset < $length && ! isset( self::COMMAND_ARITY[ $path[ $offset ] ] ) ) {
			$offset = $this->skip_optional_comma( $path, $offset );
			$offset = $this->consume_tuple( $path, $command, $offset );
			$offset = $this->skip_spaces( $path, $offset );
		}
		return $offset;
	}

	private function consume_tuple( string $path, string $command, int $offset ): int {
		$arity  = self::COMMAND_ARITY[ $command ];
		$is_arc = 'A' === $command || 'a' === $command;
		for ( $index = 0; $index < $arity; $index++ ) {
			if ( $index > 0 ) {
				$offset = $this->skip_optional_comma( $path, $offset );
			}
			$is_flag = $is_arc && ( 3 === $index || 4 === $index );
			$offset  = $this->consume_token( $path, $is_flag, $offset );
		}
		return $offset;
	}

	private function consume_token( string $path, bool $is_flag, int $offset ): int {
		$pattern = $is_flag ? self::FLAG_PATTERN : self::NUMBER_PATTERN;
		if ( 1 !== preg_match( $pattern, $path, $matches, 0, $offset ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG path command argument is malformed or incomplete.' );
		}
		if ( ! $is_flag && ! is_finite( (float) $matches[0] ) ) {
			throw new BrandVerificationException( 'invalid_svg', 'SVG path coordinate is outside finite numeric bounds.' );
		}
		return $offset + strlen( $matches[0] );
	}

	private function skip_spaces( string $path, int $offset ): int {
		$length = strlen( $path );
		while ( $offset < $length && ' ' === $path[ $offset ] ) {
			++$offset;
		}
		return $offset;
	}

	private function skip_optional_comma( string $path, int $offset ): int {
		$offset = $this->skip_spaces( $path, $offset );
		if ( $offset < strlen( $path ) && ',' === $path[ $offset ] ) {
			return $this->skip_spaces( $path, $offset + 1 );
		}
		return $offset;
	}
}
