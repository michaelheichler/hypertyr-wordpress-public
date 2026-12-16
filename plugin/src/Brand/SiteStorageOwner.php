<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SiteStorageOwner {

	public function __construct(
		private readonly int $site_id,
		private readonly ?string $installation_key
	) {}

	public function claim_empty_directory( string $site ): void {
		if ( $this->is_empty( $site ) ) {
			PrivateFileOps::create_private_file( $this->marker_path( $site ), $this->expected_marker( $site ) );
		}
		$this->assert_owned( $site );
	}

	public function is_empty( string $site ): bool {
		$entries = StagingWriter::run_quiet( static fn (): array|false => scandir( $site ) );
		return array( '.', '..' ) === $entries;
	}

	public function assert_owned( string $site ): void {
		$expected = $this->expected_marker( $site );
		try {
			$actual = PrivateFileOps::read_bounded_regular_file( $this->marker_path( $site ), strlen( $expected ) );
		} catch ( BrandVerificationException ) {
			throw new BrandVerificationException( 'invalid_destination', 'Private storage ownership evidence is missing or unsafe.' );
		}
		if ( ! hash_equals( $expected, $actual ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'Private storage does not belong to this installation and site.' );
		}
	}

	private function marker_path( string $site ): string {
		return $site . DIRECTORY_SEPARATOR . ReleaseRepository::OWNER_MARKER_FILE;
	}

	private function expected_marker( string $site ): string {
		$key = $this->installation_key ?? $this->local_key();
		if ( '' === $key ) {
			throw new BrandVerificationException( 'invalid_destination', 'Private storage requires an installation key.' );
		}
		$binding = hash_hmac( 'sha256', "hypertyr-brand-owner-v2\0" . $this->site_id . "\0" . $site, $key );
		return sprintf( '{"schema":2,"site_id":%d,"binding":"%s"}', $this->site_id, $binding );
	}

	private function local_key(): string {
		if ( ! function_exists( 'get_current_blog_id' ) ) {
			// Standalone imports share a process key because no persistent WordPress identity exists.
			static $process_key;
			return $process_key ??= random_bytes( 32 );
		}

		WordPressSiteLock::assert_current_site( $this->site_id );
		/** @var \wpdb|null $wpdb */
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! function_exists( 'wp_salt' ) || ! defined( 'DB_HOST' ) || ! defined( 'DB_NAME' ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'WordPress storage identity is unavailable.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Because URL filters can reflect the request host.
		$url = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'siteurl' ) );
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'WordPress storage requires a stored site URL.' );
		}
		$salt = wp_salt( 'auth' );
		if ( '' === $salt || ! is_string( DB_HOST ) || ! is_string( DB_NAME ) ) {
			throw new BrandVerificationException( 'invalid_destination', 'WordPress storage identity is incomplete.' );
		}
		$context = array( ABSPATH, DB_HOST, DB_NAME, $wpdb->options, rtrim( trim( $url ), '/' ) );
		return hash_hmac( 'sha256', implode( "\0", $context ), $salt, true );
	}
}
