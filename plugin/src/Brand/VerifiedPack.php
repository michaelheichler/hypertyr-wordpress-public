<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class VerifiedPack {

	/**
	 * @param array<string, string> $files
	 */
	public function __construct(
		public readonly VerifiedManifest $manifest,
		private readonly array $files
	) {}

	/**
	 * @return array<string, string>
	 */
	public function files(): array {
		return $this->files;
	}

	public function bytes_of( string $id ): ?string {
		return $this->files[ $id ] ?? null;
	}
}
