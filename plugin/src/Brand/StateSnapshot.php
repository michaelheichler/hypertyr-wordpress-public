<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class StateSnapshot {

	public function __construct(
		public readonly SiteBrandState $state,
		public readonly ?string $raw_value
	) {}
}
