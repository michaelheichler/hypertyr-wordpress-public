<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ConnectedBundleParts {

	public function __construct(
		public readonly string $header_bytes,
		public readonly string $companion_frame_bytes,
		public readonly string $payload_bytes
	) {}
}
