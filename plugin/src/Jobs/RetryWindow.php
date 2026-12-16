<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

// Because D20 fails a retryable step one hour after its first attempt, the window opens before the first transfer and counts it.
/** @phpstan-type RetryEntry array{count: int, at: int, operation: string, message?: string} */
final class RetryWindow {

	private const TTL = 3600;

	/** @var RetryEntry */
	private array $entry;
	private readonly string $key;

	public function __construct( string $hook, private readonly int $attachment_id, string $operation ) {
		$this->key   = sanitize_key( $hook );
		$this->entry = self::entry_for( $this->stored()[ $this->key ] ?? null, $operation );
	}

	public function open_attempt(): ?int {
		if ( ! $this->open() ) {
			return null;
		}
		++$this->entry['count'];
		$this->save();
		return $this->deadline();
	}

	public function retry_at( int $delay, string $message ): ?int {
		if ( ! $this->open() ) {
			return null;
		}
		if ( '' !== $message ) {
			$this->entry['message'] = $message;
		}
		$this->save();
		return min( time() + $delay, $this->deadline() );
	}

	public function message(): string {
		$message = $this->entry['message'] ?? '';
		return '' !== $message ? $message : __( 'The hypertyr service rejected the request.', 'hypertyr' );
	}

	private function open(): bool {
		return $this->entry['count'] < StepFailures::MAX_RETRIES && time() < $this->deadline();
	}

	public function deadline(): int {
		return $this->entry['at'] + self::TTL;
	}

	public function follow( string $operation ): void {
		if ( $operation !== $this->entry['operation'] ) {
			$this->entry['operation'] = $operation;
			$this->save();
		}
	}

	/** @return RetryEntry */
	private static function entry_for( mixed $raw, string $operation ): array {
		if ( is_array( $raw ) && ( $raw['operation'] ?? null ) === $operation ) {
			$entry = array(
				'count'     => is_numeric( $raw['count'] ?? null ) ? (int) $raw['count'] : 0,
				'at'        => is_numeric( $raw['at'] ?? null ) ? (int) $raw['at'] : time(),
				'operation' => $operation,
			);
			if ( is_string( $raw['message'] ?? null ) ) {
				$entry['message'] = $raw['message'];
			}
			return $entry;
		}
		return array(
			'count'     => 0,
			'at'        => time(),
			'operation' => $operation,
		);
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_post_meta( $this->attachment_id, StepFailures::RETRY_META, true );
		return is_array( $stored ) ? array_filter( $stored, 'is_string', ARRAY_FILTER_USE_KEY ) : array();
	}

	private function save(): void {
		$stored               = $this->stored();
		$stored[ $this->key ] = $this->entry;
		update_post_meta( $this->attachment_id, StepFailures::RETRY_META, $stored );
	}
}
