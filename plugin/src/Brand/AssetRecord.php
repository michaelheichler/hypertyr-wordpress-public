<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class AssetRecord {

	public function __construct(
		public readonly string $id,
		public readonly int $length,
		public readonly string $mime,
		public readonly string $sha256,
		public readonly string $variant
	) {}

	/**
	 * @return array{id: string, length: int, mime: string, sha256: string, variant: string}
	 */
	public function to_canonical_array(): array {
		return array(
			'id'      => $this->id,
			'length'  => $this->length,
			'mime'    => $this->mime,
			'sha256'  => $this->sha256,
			'variant' => $this->variant,
		);
	}
}
