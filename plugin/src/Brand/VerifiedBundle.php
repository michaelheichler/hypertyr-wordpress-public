<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class VerifiedBundle {

	public function __construct(
		public readonly VerifiedPack $pack,
		public readonly VerifiedProductLockups $lockups
	) {}
}
