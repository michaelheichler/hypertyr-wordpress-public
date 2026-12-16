<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class VerifiedManifest {

	public readonly string $manifest_sha256;

	/**
	 * @param list<AssetRecord> $assets
	 */
	public function __construct(
		public readonly int $schema,
		public readonly int $serial,
		public readonly string $key_id,
		public readonly string $plugin_min,
		public readonly string $plugin_max,
		public readonly int $pack_length,
		public readonly string $pack_sha256,
		public readonly string $manifest_bytes,
		public readonly string $signature,
		private readonly array $assets
	) {
		$this->manifest_sha256 = hash( 'sha256', $manifest_bytes );
	}

	/**
	 * @return list<AssetRecord>
	 */
	public function assets(): array {
		return $this->assets;
	}

	public function canonical_assets_json(): string {
		$records = array_map(
			static fn ( AssetRecord $asset ): array => $asset->to_canonical_array(),
			$this->assets
		);
		return json_encode( $records, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}
}
