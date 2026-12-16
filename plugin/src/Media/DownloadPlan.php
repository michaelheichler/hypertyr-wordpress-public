<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Label\QrMatrix;

final class DownloadPlan {

	private function __construct(
		public readonly bool $copies,
		public readonly ?QrMatrix $qr
	) {}

	// Because the facts hide every download of a withdrawn Publication.
	public static function withheld(): self {
		return new self( false, null );
	}

	public static function offered( ?QrMatrix $qr = null ): self {
		return new self( true, $qr );
	}
}
