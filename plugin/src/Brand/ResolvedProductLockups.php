<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ResolvedProductLockups {

	public function __construct(
		public readonly int $site_id,
		public readonly string $release_id,
		public readonly int $serial,
		public readonly string $manifest_sha256,
		public readonly string $lockup_frame_sha256,
		public readonly string $path,
		public readonly ProductLockupPaths $paths,
		public readonly ?string $detect_inline = null
	) {}

	/**
	 * @return array{CERT: list<string>, MARK: list<string>, PROTECT: list<string>}
	 */
	public function paths_array(): array {
		return $this->paths->to_canonical_array();
	}
}
