<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ResolvedAsset {

	public function __construct(
		public readonly int $site_id,
		public readonly string $release_id,
		public readonly int $serial,
		public readonly string $manifest_sha256,
		public readonly string $id,
		public readonly string $mime,
		public readonly string $sha256,
		public readonly string $path,
		public readonly string $bytes
	) {}
}
