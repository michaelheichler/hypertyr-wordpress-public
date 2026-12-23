<?php

declare(strict_types=1);

namespace Hypertyr\Check;

enum CheckStatus: string {

	case Queued     = 'queued';
	case Processing = 'processing';
	case Complete   = 'complete';
	case Failed     = 'failed';

	/**
	 * @param array<int|string, mixed> $test
	 */
	public static function of( array $test ): ?self {
		$status = $test['status'] ?? null;
		return is_string( $status ) ? self::tryFrom( $status ) : null;
	}

	public static function from_backend( string $status ): self {
		return match ( $status ) {
			'queued' => self::Queued,
			'complete' => self::Complete,
			'failed', 'error' => self::Failed,
			default => self::Processing,
		};
	}

	public function is_pending(): bool {
		return self::Queued === $this || self::Processing === $this;
	}
}
