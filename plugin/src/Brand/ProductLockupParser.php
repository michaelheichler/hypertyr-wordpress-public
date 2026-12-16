<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupParser {

	private const KEY_ID_PATTERN = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
	private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';
	private const ASCII_PATTERN  = '/\A[\x20-\x7E]+\z/';
	private const TOP_KEYS       = array(
		'key_id',
		'manifest_sha256',
		'pack_sha256',
		'paths',
		'schema',
		'serial',
	);
	private const PATH_KEYS      = array( 'CERT', 'MARK', 'PROTECT' );

	public function __construct(
		private readonly SvgPathDataValidator $path_validator = new SvgPathDataValidator()
	) {}

	public function extract_key_id( string $json_bytes ): string {
		$decoded = $this->decode_raw_json( $json_bytes );
		$key_id  = $decoded['key_id'] ?? null;
		if ( ! is_string( $key_id ) || 1 !== preg_match( self::KEY_ID_PATTERN, $key_id ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion key_id is missing or malformed.' );
		}
		return $key_id;
	}

	public function parse_verified( ProductLockupFrame $frame ): VerifiedProductLockups {
		$decoded = $this->decode_raw_json( $frame->json_bytes );
		$schema  = $this->read_schema( $decoded['schema'] ?? null );
		$keys    = ProductLockupLimits::SCHEMA_VERSION === $schema ? array( 'detect_inline', ...self::TOP_KEYS ) : self::TOP_KEYS;
		$this->assert_exact_keys( $decoded, $keys );
		$detect_inline   = ProductLockupLimits::SCHEMA_VERSION === $schema ? $this->read_detect_inline( $decoded['detect_inline'] ) : null;
		$key_id          = $this->read_pattern_string( $decoded['key_id'], self::KEY_ID_PATTERN );
		$manifest_sha256 = $this->read_pattern_string( $decoded['manifest_sha256'], self::SHA256_PATTERN );
		$pack_sha256     = $this->read_pattern_string( $decoded['pack_sha256'], self::SHA256_PATTERN );
		$serial          = $this->read_positive_int( $decoded['serial'], PackLimits::MAX_SERIAL );
		$paths           = $this->parse_paths( $decoded['paths'] );
		$this->assert_canonical_encoding( $frame->json_bytes, $decoded );
		$this->validate_all_paths( $paths );
		return new VerifiedProductLockups(
			$schema,
			$serial,
			$key_id,
			$manifest_sha256,
			$pack_sha256,
			$paths,
			$frame,
			$detect_inline
		);
	}

	public function parse_packaged_paths( string $json ): ProductLockupPaths {
		if ( strlen( $json ) !== ProductLockupLimits::RELEASE_CANONICAL_PATHS_LENGTH || ! hash_equals( ProductLockupLimits::RELEASE_CANONICAL_PATHS_SHA256, hash( 'sha256', $json ) ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'The product names differ from the original artwork.' );
		}
		$paths = $this->parse_paths( $this->decode_raw_json( $json ) );
		$this->validate_all_paths( $paths );
		return $paths;
	}

	private function read_detect_inline( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Inline DETECT geometry must be a path string.' );
		}
		$this->path_validator->validate( $value );
		return $value;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decode_raw_json( string $json_bytes ): array {
		$length = strlen( $json_bytes );
		if ( $length < ProductLockupLimits::MIN_JSON_BYTES || $length > ProductLockupLimits::MAX_JSON_BYTES ) {
			throw new BrandVerificationException( 'invalid_header', 'Product lockup companion JSON length is outside allowed bounds.' );
		}
		if ( 1 !== preg_match( self::ASCII_PATTERN, $json_bytes ) || str_contains( $json_bytes, '\\' ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion JSON must use plain printable ASCII without escapes.' );
		}
		try {
			$decoded = json_decode( $json_bytes, true, 8, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion payload is not valid JSON.' );
		}
		if ( ! is_array( $decoded ) || array_is_list( $decoded ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion root must be a JSON object.' );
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
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion keys are missing, unknown, or unsorted.' );
		}
	}

	private function read_schema( mixed $value ): int {
		if ( ! is_int( $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion schema must be an integer.' );
		}
		if ( ProductLockupLimits::SCHEMA_VERSION !== $value && ProductLockupLimits::LEGACY_SCHEMA_VERSION !== $value ) {
			throw new BrandVerificationException( 'unsupported_schema', 'Product lockup companion schema version is not supported.' );
		}
		return $value;
	}

	private function read_positive_int( mixed $value, int $max ): int {
		if ( ! is_int( $value ) || $value < 1 || $value > $max ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion integer field is outside allowed bounds.' );
		}
		return $value;
	}

	private function read_pattern_string( mixed $value, string $pattern ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( $pattern, $value ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion string field does not match required format.' );
		}
		return $value;
	}

	private function parse_paths( mixed $raw_paths ): ProductLockupPaths {
		if ( ! is_array( $raw_paths ) || array_is_list( $raw_paths ) ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion paths must be a JSON object.' );
		}
		$this->assert_exact_keys( $raw_paths, self::PATH_KEYS );
		$cert    = $this->parse_path_group( $raw_paths['CERT'], ProductLockupLimits::CERT_PATH_COUNT );
		$mark    = $this->parse_path_group( $raw_paths['MARK'], ProductLockupLimits::MARK_PATH_COUNT );
		$protect = $this->parse_path_group( $raw_paths['PROTECT'], ProductLockupLimits::PROTECT_PATH_COUNT );
		return new ProductLockupPaths( $cert, $mark, $protect );
	}

	/**
	 * @return list<string>
	 */
	private function parse_path_group( mixed $raw_group, int $expected_count ): array {
		if ( ! is_array( $raw_group ) || ! array_is_list( $raw_group ) || count( $raw_group ) !== $expected_count ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup path group must be an array with the exact required length.' );
		}
		$result = array();
		foreach ( $raw_group as $entry ) {
			if ( ! is_string( $entry ) ) {
				throw new BrandVerificationException( 'invalid_manifest', 'Every product lockup path entry must be a string.' );
			}
			$result[] = $entry;
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $canonical
	 */
	private function assert_canonical_encoding( string $json_bytes, array $canonical ): void {
		$expected = json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		if ( $json_bytes !== $expected ) {
			throw new BrandVerificationException( 'invalid_manifest', 'Product lockup companion bytes do not match canonical JSON encoding.' );
		}
	}

	private function validate_all_paths( ProductLockupPaths $paths ): void {
		foreach ( $paths->to_canonical_array() as $group_paths ) {
			foreach ( $group_paths as $path_value ) {
				$this->path_validator->validate( $path_value );
			}
		}
	}
}
