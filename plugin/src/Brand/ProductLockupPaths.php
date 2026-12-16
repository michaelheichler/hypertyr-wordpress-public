<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupPaths {

	/**
	 * @param list<string> $cert
	 * @param list<string> $mark
	 * @param list<string> $protect
	 */
	public function __construct(
		private readonly array $cert,
		private readonly array $mark,
		private readonly array $protect
	) {
		self::assert_group_count( $cert, ProductLockupLimits::CERT_PATH_COUNT );
		self::assert_group_count( $mark, ProductLockupLimits::MARK_PATH_COUNT );
		self::assert_group_count( $protect, ProductLockupLimits::PROTECT_PATH_COUNT );
	}

	/**
	 * @return list<string>
	 */
	public function cert(): array {
		return $this->cert;
	}

	/**
	 * @return list<string>
	 */
	public function mark(): array {
		return $this->mark;
	}

	/**
	 * @return list<string>
	 */
	public function protect(): array {
		return $this->protect;
	}

	/**
	 * @return list<string>
	 */
	public function for_product( string $product ): array {
		return match ( $product ) {
			'CERT'    => $this->cert,
			'MARK'    => $this->mark,
			'PROTECT' => $this->protect,
			default   => throw new \InvalidArgumentException( 'Unknown product lockup key.' ),
		};
	}

	/**
	 * @return array{CERT: list<string>, MARK: list<string>, PROTECT: list<string>}
	 */
	public function to_canonical_array(): array {
		return array(
			'CERT'    => $this->cert,
			'MARK'    => $this->mark,
			'PROTECT' => $this->protect,
		);
	}

	public function canonical_json(): string {
		return json_encode( $this->to_canonical_array(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
	}

	public function canonical_sha256(): string {
		return hash( 'sha256', $this->canonical_json() );
	}

	/**
	 * @param list<string> $paths
	 */
	private static function assert_group_count( array $paths, int $expected ): void {
		if ( ! array_is_list( $paths ) || count( $paths ) !== $expected ) {
			throw new \InvalidArgumentException( 'Product lockup path group does not match the required count.' );
		}
	}
}
