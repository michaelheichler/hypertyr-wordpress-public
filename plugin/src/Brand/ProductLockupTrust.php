<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class ProductLockupTrust {

	private const SHA256_PATTERN = '/\A[0-9a-f]{64}\z/';

	private function __construct(
		private readonly string $canonical_paths_sha256,
		private readonly ?int $canonical_paths_length,
		private readonly ?string $detect_inline_sha256,
		private readonly ?int $detect_inline_length = null
	) {}

	public static function release(): self {
		return new self(
			ProductLockupLimits::RELEASE_CANONICAL_PATHS_SHA256,
			ProductLockupLimits::RELEASE_CANONICAL_PATHS_LENGTH,
			ProductLockupLimits::RELEASE_DETECT_INLINE_SHA256,
			ProductLockupLimits::RELEASE_DETECT_INLINE_LENGTH
		);
	}

	public static function from_digest(
		string $canonical_paths_sha256,
		?int $canonical_paths_length = null,
		?string $detect_inline_sha256 = null
	): self {
		if ( 1 !== preg_match( self::SHA256_PATTERN, $canonical_paths_sha256 ) ) {
			throw new \InvalidArgumentException( 'Trusted lockup paths digest must be 64 lowercase hexadecimal characters.' );
		}
		if ( null !== $canonical_paths_length
			&& ( $canonical_paths_length < ProductLockupLimits::MIN_JSON_BYTES || $canonical_paths_length > ProductLockupLimits::MAX_JSON_BYTES ) ) {
			throw new \InvalidArgumentException( 'Trusted lockup paths byte length is outside protocol bounds.' );
		}
		if ( null !== $detect_inline_sha256 && 1 !== preg_match( self::SHA256_PATTERN, $detect_inline_sha256 ) ) {
			throw new \InvalidArgumentException( 'Trusted inline DETECT digest must be 64 lowercase hexadecimal characters.' );
		}
		return new self( $canonical_paths_sha256, $canonical_paths_length, $detect_inline_sha256 );
	}

	public function assert_companion( VerifiedProductLockups $verified ): void {
		$this->assert_matches( $verified->paths );
		if ( null === $this->detect_inline_sha256 ) {
			if ( ProductLockupLimits::LEGACY_SCHEMA_VERSION !== $verified->schema ) {
				throw new BrandVerificationException( 'integrity_failed', 'The trusted profile does not include inline DETECT geometry.' );
			}
			return;
		}
		$path = $verified->detect_inline;
		if ( ProductLockupLimits::SCHEMA_VERSION !== $verified->schema || null === $path
			|| ( null !== $this->detect_inline_length && strlen( $path ) !== $this->detect_inline_length )
			|| ! hash_equals( $this->detect_inline_sha256, hash( 'sha256', $path ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Inline DETECT geometry does not match the trusted profile.' );
		}
	}

	public function canonical_paths_sha256(): string {
		return $this->canonical_paths_sha256;
	}

	public function canonical_paths_length(): ?int {
		return $this->canonical_paths_length;
	}

	public function assert_matches( ProductLockupPaths $paths ): void {
		$canonical_json = $paths->canonical_json();
		if ( null !== $this->canonical_paths_length && strlen( $canonical_json ) !== $this->canonical_paths_length ) {
			throw new BrandVerificationException( 'integrity_failed', 'Product lockup canonical paths length does not match the pinned trust digest.' );
		}
		if ( ! hash_equals( $this->canonical_paths_sha256, hash( 'sha256', $canonical_json ) ) ) {
			throw new BrandVerificationException( 'integrity_failed', 'Product lockup canonical paths digest does not match the pinned trust digest.' );
		}
	}
}
