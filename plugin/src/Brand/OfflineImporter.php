<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class OfflineImporter {

	private const REGULAR_FILE_MASK = 0170000;
	private const REGULAR_FILE_TYPE = 0100000;

	private readonly StagingWriter $staging_writer;

	public function __construct(
		private readonly PackVerifier $verifier,
		?StagingWriter $staging_writer = null
	) {
		$this->staging_writer = $staging_writer ?? new StagingWriter();
	}

	public static function create(): self {
		return new self( PackVerifier::create(), new StagingWriter() );
	}

	public function verify_bytes( string $pack_bytes, TrustProfile $profile ): VerifiedPack {
		return $this->verifier->verify_pack_bytes( $pack_bytes, $profile );
	}

	public function verify_file( string $pack_path, TrustProfile $profile ): VerifiedPack {
		$this->assert_regular_source_path( $pack_path );
		$handle = StagingWriter::run_quiet( static fn () => fopen( $pack_path, 'rb' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! is_resource( $handle ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Pack source file could not be opened.' );
		}
		try {
			$file_size       = $this->assert_regular_stream_size( $handle );
			$manifest_length = PackVerifier::read_manifest_length(
				$this->read_header_bytes( $handle, PackLimits::HEADER_LENGTH_BYTES )
			);
			$header_length   = PackLimits::HEADER_LENGTH_BYTES + $manifest_length + PackLimits::SIGNATURE_BYTES;
			if ( $header_length > $file_size ) {
				throw new BrandVerificationException( 'invalid_header', 'Pack file is truncated inside the signed header.' );
			}
			$manifest_bytes = $this->read_header_bytes( $handle, $manifest_length );
			$signature      = $this->read_header_bytes( $handle, PackLimits::SIGNATURE_BYTES );
			$manifest       = $this->verifier->verify_header_parts( $manifest_bytes, $signature, $profile );
			if ( $file_size !== $header_length + $manifest->pack_length ) {
				throw new BrandVerificationException( 'payload_mismatch', 'Pack file size does not match signed header and payload length.' );
			}
			return $this->verifier->verify_payload_stream( $manifest, $handle );
		} finally {
			StagingWriter::run_quiet( static fn (): bool => fclose( $handle ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	public function import_file( string $pack_path, string $staging_dir, TrustProfile $profile ): VerifiedPack {
		$pack = $this->verify_file( $pack_path, $profile );
		$this->staging_writer->write( $pack, $staging_dir );
		return $pack;
	}

	public function import_bytes( string $pack_bytes, string $staging_dir, TrustProfile $profile ): VerifiedPack {
		$pack = $this->verify_bytes( $pack_bytes, $profile );
		$this->staging_writer->write( $pack, $staging_dir );
		return $pack;
	}

	private function assert_regular_source_path( string $pack_path ): void {
		if ( '' === $pack_path || str_contains( $pack_path, "\0" ) || StagingWriter::has_stream_wrapper( $pack_path ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Pack source path is empty, invalid, or uses a stream wrapper.' );
		}
		clearstatcache( true, $pack_path );
		$stat = StagingWriter::run_quiet( static fn (): array|false => lstat( $pack_path ) );
		if ( ! is_array( $stat ) || self::REGULAR_FILE_TYPE !== ( (int) $stat['mode'] & self::REGULAR_FILE_MASK ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline pack source must be a readable regular file.' );
		}
		$size = (int) $stat['size'];
		if ( $size < PackLimits::MIN_HEADER_BYTES || $size > PackLimits::MAX_FILE_BYTES || ! is_readable( $pack_path ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Offline pack source size or readability is outside allowed bounds.' );
		}
	}

	/**
	 * @param resource $handle
	 */
	private function assert_regular_stream_size( $handle ): int {
		$stat = StagingWriter::run_quiet( static fn (): array|false => fstat( $handle ) );
		if ( ! is_array( $stat ) || self::REGULAR_FILE_TYPE !== ( (int) $stat['mode'] & self::REGULAR_FILE_MASK ) ) {
			throw new BrandVerificationException( 'invalid_source', 'Opened pack stream is not a regular file.' );
		}
		$size = (int) $stat['size'];
		if ( $size < PackLimits::MIN_HEADER_BYTES || $size > PackLimits::MAX_FILE_BYTES ) {
			throw new BrandVerificationException( 'invalid_source', 'Opened pack file size is outside allowed bounds.' );
		}
		return $size;
	}

	/**
	 * @param resource $handle
	 */
	private function read_header_bytes( $handle, int $expected_length ): string {
		try {
			return PackVerifier::read_exact_bytes( $handle, $expected_length );
		} catch ( BrandVerificationException ) {
			throw new BrandVerificationException( 'invalid_header', 'Unexpected end of pack while reading signed header.' );
		}
	}
}
