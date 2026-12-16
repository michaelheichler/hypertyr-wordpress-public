<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class BundleVerifier {

	private const REGULAR_FILE_MASK = 0170000;
	private const REGULAR_FILE_TYPE = 0100000;

	public function __construct(
		private readonly PackVerifier $pack_verifier,
		private readonly ProductLockupVerifier $lockup_verifier
	) {}

	public static function create( ?ProductLockupTrust $trust = null ): self {
		return new self(
			PackVerifier::create(),
			ProductLockupVerifier::create( $trust )
		);
	}

	public function verify_bundle_bytes( string $bundle_bytes, TrustProfile $profile ): VerifiedBundle {
		$split         = $this->lockup_verifier->split_offline_bundle( $bundle_bytes );
		$pack_bytes    = $split->pack_bytes;
		$manifest_len  = PackVerifier::read_manifest_length( substr( $pack_bytes, 0, PackLimits::HEADER_LENGTH_BYTES ) );
		$header_length = PackLimits::HEADER_LENGTH_BYTES + $manifest_len + PackLimits::SIGNATURE_BYTES;
		if ( $header_length > strlen( $pack_bytes ) ) {
			throw new BrandVerificationException( 'invalid_header', 'Offline bundle is truncated inside the primary signed header.' );
		}
		return $this->verify_connected(
			new ConnectedBundleParts(
				substr( $pack_bytes, 0, $header_length ),
				$split->companion_frame_bytes(),
				substr( $pack_bytes, $header_length )
			),
			$profile
		);
	}

	public function verify_connected( ConnectedBundleParts $parts, TrustProfile $profile ): VerifiedBundle {
		$manifest = $this->pack_verifier->verify_header( $parts->header_bytes, $profile );
		$lockups  = $this->lockup_verifier->verify_frame( $parts->companion_frame_bytes, $manifest, $profile );
		$pack     = $this->pack_verifier->verify_payload( $manifest, $parts->payload_bytes );
		return new VerifiedBundle( $pack, $lockups );
	}

	public function verify_bundle_file( string $bundle_path, TrustProfile $profile ): VerifiedBundle {
		$lstat  = $this->assert_regular_source_path( $bundle_path );
		$handle = StagingWriter::run_quiet( static fn () => fopen( $bundle_path, 'rb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! is_resource( $handle ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline bundle source file could not be opened.' );
		}
		try {
			return $this->verify_bundle_stream( $handle, $lstat, $profile );
		} finally {
			StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/**
	 * @param resource               $handle
	 * @param array<int|string, int> $lstat
	 */
	private function verify_bundle_stream( $handle, array $lstat, TrustProfile $profile ): VerifiedBundle {
		$file_size      = $this->assert_regular_stream_size( $handle, $lstat );
		$companion      = $this->lockup_verifier->read_offline_bundle_companion( $handle, $file_size );
		$companion_len  = strlen( $companion->frame_bytes );
		$primary_header = $this->read_primary_header( $handle, $file_size - $companion_len );
		$manifest       = $this->pack_verifier->verify_header_parts( $primary_header['manifest'], $primary_header['signature'], $profile );
		$lockups        = $this->lockup_verifier->verify_frame( $companion->frame_bytes, $manifest, $profile );
		if ( $file_size !== $companion_len + $primary_header['length'] + $manifest->pack_length ) {
			throw new BrandVerificationException( 'payload_mismatch', 'Offline bundle file size does not match signed companion, header, and payload length.' );
		}
		$pack = $this->pack_verifier->verify_payload_stream( $manifest, $handle );
		return new VerifiedBundle( $pack, $lockups );
	}

	/**
	 * @return array<int|string, int>
	 */
	private function assert_regular_source_path( string $bundle_path ): array {
		if ( '' === $bundle_path || str_contains( $bundle_path, "\0" ) || StagingWriter::has_stream_wrapper( $bundle_path ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline bundle source path is empty, invalid, or uses a stream wrapper.' );
		}
		clearstatcache( true, $bundle_path );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $bundle_path ) );
		if ( ! is_array( $stat ) || self::REGULAR_FILE_TYPE !== ( (int) $stat['mode'] & self::REGULAR_FILE_MASK ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline bundle source must be a readable regular file.' );
		}
		$size = (int) $stat['size'];
		if ( $size < ProductLockupLimits::MIN_BUNDLE_BYTES || $size > ProductLockupLimits::MAX_BUNDLE_BYTES || ! is_readable( $bundle_path ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline bundle source size or readability is outside allowed bounds.' );
		}
		return $stat;
	}

	/**
	 * @param resource               $handle
	 * @param array<int|string, int> $lstat
	 */
	private function assert_regular_stream_size( $handle, array $lstat ): int {
		$stat = StagingWriter::run_quiet( static fn (): array|false => fstat( $handle ) );
		if ( ! is_array( $stat )
			|| self::REGULAR_FILE_TYPE !== ( (int) $stat['mode'] & self::REGULAR_FILE_MASK )
			|| (int) $stat['dev'] !== $lstat['dev']
			|| (int) $stat['ino'] !== $lstat['ino'] ) {
			throw new BrandVerificationException( 'invalid_source', 'Opened offline bundle stream is not the expected regular file.' );
		}
		$size = (int) $stat['size'];
		if ( $size < ProductLockupLimits::MIN_BUNDLE_BYTES || $size > ProductLockupLimits::MAX_BUNDLE_BYTES ) {
			throw new BrandVerificationException( 'invalid_source', 'Opened offline bundle file size is outside allowed bounds.' );
		}
		return $size;
	}

	/**
	 * @param resource $handle
	 * @return array{manifest: string, signature: string, length: int}
	 */
	private function read_primary_header( $handle, int $remaining_bytes ): array {
		$manifest_len  = PackVerifier::read_manifest_length( $this->read_header_bytes( $handle, PackLimits::HEADER_LENGTH_BYTES ) );
		$header_length = PackLimits::HEADER_LENGTH_BYTES + $manifest_len + PackLimits::SIGNATURE_BYTES;
		if ( $header_length > $remaining_bytes ) {
			throw new BrandVerificationException( 'invalid_header', 'Offline bundle file is truncated inside the primary signed header.' );
		}
		return array(
			'manifest'  => $this->read_header_bytes( $handle, $manifest_len ),
			'signature' => $this->read_header_bytes( $handle, PackLimits::SIGNATURE_BYTES ),
			'length'    => $header_length,
		);
	}

	/**
	 * @param resource $handle
	 */
	private function read_header_bytes( $handle, int $expected_length ): string {
		try {
			return PackVerifier::read_exact_bytes( $handle, $expected_length );
		} catch ( BrandVerificationException ) {
			throw new BrandVerificationException( 'invalid_header', 'Unexpected end of bundle while reading primary signed header.' );
		}
	}
}
