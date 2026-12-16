<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ActivationResult {

	public function __construct(
		public readonly ReleasePointer $active,
		public readonly ?ReleasePointer $previous,
		public readonly int $highest_accepted_serial,
		public readonly bool $idempotent
	) {}
}
