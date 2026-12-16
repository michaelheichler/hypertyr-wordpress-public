<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

use Hypertyr\Api\ApiError;
use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\ArtworkSchedule;
use Hypertyr\Rest\DeclarationProof;
use Hypertyr\Support\PluginInfo;

final class ArtworkDownload {

	private const PREFIX = '/api/integrations/wordpress/brand-assets/v2/';

	public function __construct(
		private readonly int $site_id,
		public readonly string $token
	) {}

	public function fetch( TrustProfile $profile ): ConnectedBundleParts {
		$header    = $this->get( 'manifests/latest', PackLimits::MAX_HEADER_BYTES );
		$manifest  = PackVerifier::create()->verify_header( $header, $profile );
		$companion = $this->get( 'lockups/' . $manifest->serial, ProductLockupLimits::MAX_FRAME_BYTES );
		ProductLockupVerifier::create()->verify_frame( $companion, $manifest, $profile );
		$payload = $this->get( 'objects/' . $manifest->pack_sha256, $manifest->pack_length );
		return new ConnectedBundleParts( $header, $companion, $payload );
	}

	public function assert_current(): void {
		WordPressSiteLock::assert_current_site( $this->site_id );
		if ( ArtworkSchedule::current() !== $this->token ) {
			throw new BrandVerificationException( 'cancelled', 'Artwork refresh was cancelled.' );
		}
	}

	private function get( string $path, int $limit ): string {
		$base = rtrim( PluginInfo::api_base(), '/' );
		if ( 1 !== preg_match( '~\Ahttps://[a-z0-9.-]+(?::[0-9]+)?\z~i', $base ) ) {
			throw new BrandVerificationException( 'invalid_service', 'Artwork service requires an HTTPS origin.' );
		}
		$this->assert_current();
		$key = Connection::key();
		if ( null === $key || '' === $key ) {
			throw new BrandVerificationException( 'service_unavailable', 'A connected site is required.' );
		}
		try {
			return DeclarationProof::request(
				self::PREFIX . $path,
				'',
				fn ( array $proof ): string => $this->request( $base . self::PREFIX . $path, $limit, $key, $proof )
			);
		} catch ( ApiError $error ) {
			throw new BrandVerificationException( 'service_unavailable', 'The site could not confirm the artwork request.' );
		}
	}

	/** @param array<string, string> $proof */
	private function request( string $url, int $limit, string $key, array $proof ): string {
		$response = wp_safe_remote_get(
			$url,
			array(
				'redirection'         => 0,
				'timeout'             => 20,
				'limit_response_size' => $limit + 1,
				'user-agent'          => 'hypertyr-artwork',
				'decompress'          => false,
				'headers'             => array(
					'Accept-Encoding' => 'identity',
					'Cache-Control'   => 'no-store',
					'Authorization'   => 'Bearer ' . $key,
				) + $proof,
			)
		);
		$this->assert_current();
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			throw new BrandVerificationException( 'service_unavailable', 'The artwork service request failed.' );
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > $limit || '' === $body ) {
			throw new BrandVerificationException( 'invalid_source', 'Artwork response size is outside protocol bounds.' );
		}
		return $body;
	}
}
