<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ManifestParser {

	private const KEY_ID_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
	private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';
	private const ASCII_PATTERN  = '/\A[\x20-\x7E]+\z/';
	private const TOP_KEYS       = array(
		'assets',
		'key_id',
		'pack_length',
		'pack_sha256',
		'plugin_max',
		'plugin_min',
		'schema',
		'serial',
	);
	private const ASSET_KEYS     = array( 'id', 'length', 'mime', 'sha256', 'variant' );

	public function extract_key_id( string $manifest_bytes ): string {
		$decoded = $this->decode_raw_json( $manifest_bytes );
		$key_id  = $decoded['key_id'] ?? null;
		if ( ! is_string( $key_id ) || 1 !== preg_match( self::KEY_ID_PATTERN, $key_id ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest key_id is missing or malformed.' );
		}
		return $key_id;
	}

	public function parse_verified( string $manifest_bytes, string $signature ): VerifiedManifest {
		$decoded = $this->decode_raw_json( $manifest_bytes );
		if ( array_key_exists( 'schema', $decoded ) ) {
			$this->read_schema( $decoded['schema'] );
		}
		$this->assert_exact_keys( $decoded, self::TOP_KEYS );
		$schema      = $this->read_schema( $decoded['schema'] );
		$key_id      = $this->read_pattern_string( $decoded['key_id'], self::KEY_ID_PATTERN );
		$serial      = $this->read_positive_int( $decoded['serial'], PackLimits::MAX_SERIAL );
		$pack_length = $this->read_positive_int( $decoded['pack_length'], PackLimits::MAX_PACK_BYTES );
		$pack_sha256 = $this->read_pattern_string( $decoded['pack_sha256'], self::SHA256_PATTERN );
		$plugin_min  = $this->read_version( $decoded['plugin_min'] );
		$plugin_max  = $this->read_version( $decoded['plugin_max'] );
		$this->assert_version_order( $plugin_min, $plugin_max );
		$assets = $this->parse_assets( $decoded['assets'], $pack_length );
		$this->assert_canonical_encoding(
			$manifest_bytes,
			array(
				'assets'      => array_map( static fn ( AssetRecord $item ): array => $item->to_canonical_array(), $assets ),
				'key_id'      => $key_id,
				'pack_length' => $pack_length,
				'pack_sha256' => $pack_sha256,
				'plugin_max'  => $plugin_max,
				'plugin_min'  => $plugin_min,
				'schema'      => $schema,
				'serial'      => $serial,
			)
		);
		return new VerifiedManifest(
			$schema,
			$serial,
			$key_id,
			$plugin_min,
			$plugin_max,
			$pack_length,
			$pack_sha256,
			$manifest_bytes,
			$signature,
			$assets
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decode_raw_json( string $manifest_bytes ): array {
		$length = strlen( $manifest_bytes );
		if ( $length < PackLimits::MIN_MANIFEST_BYTES || $length > PackLimits::MAX_MANIFEST_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Manifest byte length is outside allowed bounds.' );
		}
		if ( 1 !== preg_match( self::ASCII_PATTERN, $manifest_bytes ) || str_contains( $manifest_bytes, '\\' ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest must use plain printable ASCII without escapes.' );
		}
		try {
			$decoded = json_decode( $manifest_bytes, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest is not valid JSON.' );
		}
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest root must be a JSON object.' );
		}
		/** @var array<string, mixed> $decoded */
		return $decoded;
	}

	/**
	 * @param array<int|string, mixed> $record
	 * @param list<string>             $expected_keys
	 */
	private function assert_exact_keys( array $record, array $expected_keys ): void {
		if ( array_keys( $record ) !== $expected_keys ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest object keys are missing, unknown, or unsorted.' );
		}
	}

	private function read_schema( mixed $value ): int {
		if ( ! is_int( $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest schema must be an integer.' );
		}
		if ( PackLimits::SCHEMA_VERSION !== $value ) {
			throw new BrandVerificationException( 'unsupported_schema', 'Manifest schema version is not supported.' );
		}
		return $value;
	}

	private function read_positive_int( mixed $value, int $max ): int {
		if ( ! is_int( $value ) || $value < 1 || $value > $max ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest integer field is outside allowed bounds.' );
		}
		return $value;
	}

	private function read_pattern_string( mixed $value, string $pattern ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( $pattern, $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest string field does not match required format.' );
		}
		return $value;
	}

	private function read_version( mixed $value ): string {
		if ( ! is_string( $value ) || null === TrustProfile::parse_version_triple( $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest plugin version format is invalid.' );
		}
		return $value;
	}

	private function assert_version_order( string $plugin_min, string $plugin_max ): void {
		$min = TrustProfile::parse_version_triple( $plugin_min );
		$max = TrustProfile::parse_version_triple( $plugin_max );
		if ( null === $min || null === $max || TrustProfile::compare_versions( $min, $max ) > 0 ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest plugin_min cannot exceed plugin_max.' );
		}
	}

	/**
	 * @return list<AssetRecord>
	 */
	private function parse_assets( mixed $raw_assets, int $pack_length ): array {
		if ( ! is_array( $raw_assets ) || ! array_is_list( $raw_assets ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest assets field must be an array.' );
		}
		$count = count( $raw_assets );
		if ( $count < PackLimits::MIN_ASSETS || $count > PackLimits::MAX_ASSETS ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest asset count is outside allowed bounds.' );
		}
		$records      = array();
		$previous_id  = null;
		$total_length = 0;
		foreach ( $raw_assets as $entry ) {
			$asset = $this->parse_single_asset( $entry );
			if ( null !== $previous_id && strcmp( $previous_id, $asset->id ) >= 0 ) {
				throw new BrandVerificationException( 'invalid_manifest', 'Manifest assets must be distinct and sorted in ascending ASCII order.' );
			}
			$previous_id   = $asset->id;
			$total_length += $asset->length;
			$records[]     = $asset;
		}
		if ( $total_length !== $pack_length ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Sum of manifest asset lengths does not match pack_length.' );
		}
		return $records;
	}

	private function parse_single_asset( mixed $entry ): AssetRecord {
		if ( ! is_array( $entry ) || array_is_list( $entry ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest asset entry must be a JSON object.' );
		}
		$this->assert_exact_keys( $entry, self::ASSET_KEYS );
		$id      = is_string( $entry['id'] ) ? $entry['id'] : '';
		$variant = is_string( $entry['variant'] ) ? $entry['variant'] : '';
		$mime    = is_string( $entry['mime'] ) ? $entry['mime'] : '';
		AssetPathRules::validate( $id, $variant, $mime );
		$length = $this->read_positive_int( $entry['length'], PackLimits::MAX_ASSET_BYTES );
		$sha256 = $this->read_pattern_string( $entry['sha256'], self::SHA256_PATTERN );
		return new AssetRecord( $id, $length, $mime, $sha256, $variant );
	}

	/**
	 * @param array<string, mixed> $canonical
	 */
	private function assert_canonical_encoding( string $manifest_bytes, array $canonical ): void {
		$expected = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		if ( $manifest_bytes !== $expected ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Manifest bytes do not match canonical JSON encoding.' );
		}
	}
}
