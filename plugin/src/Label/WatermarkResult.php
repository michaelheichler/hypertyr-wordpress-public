<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class WatermarkResult {

	public function __construct(
		public readonly WatermarkStatus $status,
		public readonly string $mark_id = '',
		public readonly string $scheme = '',
		public readonly string $error = '',
		public readonly int $retry_after = 0
	) {}

	public static function off(): self {
		return new self( WatermarkStatus::Off );
	}

	public static function applied( string $mark_id, string $scheme ): self {
		return new self( WatermarkStatus::Applied, $mark_id, $scheme );
	}

	public static function pending( int $retry_after ): self {
		return new self( WatermarkStatus::Pending, retry_after: $retry_after );
	}

	public static function failed( string $error ): self {
		return new self( WatermarkStatus::Failed, error: $error );
	}
}
