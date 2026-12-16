<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class LabelError extends \RuntimeException {

	/**
	 * @param array<int|string, mixed> $context
	 */
	public function __construct(
		public readonly string $reason,
		string $message,
		public readonly array $context = array()
	) {
		parent::__construct( $message );
	}
}
