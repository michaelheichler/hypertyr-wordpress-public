<?php

declare(strict_types=1);

namespace Hypertyr\Label;

final class QrPill {

	public function __construct(
		public readonly Placement $placement,
		public readonly QrMatrix $qr
	) {}
}
