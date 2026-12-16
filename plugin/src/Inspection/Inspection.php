<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

final class Inspection {

	public const ALLOW = 'allow';
	public const BLOCK = 'block';

	/**
	 * @param list<array{code: string, message: string}> $reasons
	 * @param array<string, mixed>                       $signals
	 */
	private function __construct(
		public readonly string $decision,
		public readonly array $reasons,
		public readonly array $signals
	) {}

	/**
	 * @param array<string, mixed> $signals
	 */
	public static function allowed( array $signals = array() ): self {
		return new self( self::ALLOW, array(), $signals );
	}

	/**
	 * @param array<int|string, mixed> $reasons
	 * @param array<string, mixed>     $signals
	 */
	public static function blocked( array $reasons, array $signals ): self {
		$messages = array();
		foreach ( $reasons as $reason ) {
			$normalized = self::normalize_reason( $reason );
			if ( null !== $normalized ) {
				$messages[] = $normalized;
			}
		}
		return new self( self::BLOCK, $messages, $signals );
	}

	public function is_allowed(): bool {
		return self::ALLOW === $this->decision;
	}

	/**
	 * @return array{code: string, message: string}|null
	 */
	private static function normalize_reason( mixed $reason ): ?array {
		if ( ! is_array( $reason ) ) {
			return null;
		}
		$raw_message = $reason['message'] ?? '';
		$message     = is_string( $raw_message ) ? sanitize_text_field( $raw_message ) : '';
		if ( '' === $message ) {
			return null;
		}
		$raw_code = $reason['code'] ?? '';
		return array(
			'code'    => is_string( $raw_code ) ? sanitize_key( $raw_code ) : '',
			'message' => $message,
		);
	}
}
