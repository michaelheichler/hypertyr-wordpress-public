<?php

declare(strict_types=1);

namespace Hypertyr\Api;

final class Response {

	/** @param array<mixed> $headers */
	public function __construct(
		public readonly int $status,
		public readonly string $body,
		private readonly array $headers
	) {}

	public function header( string $name ): string {
		$value = $this->headers[ strtolower( $name ) ] ?? '';
		$first = is_array( $value ) ? reset( $value ) : $value;
		return is_scalar( $first ) && ! is_bool( $first ) ? (string) $first : '';
	}
}
