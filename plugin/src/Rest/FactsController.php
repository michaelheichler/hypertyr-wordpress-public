<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Label\LabelError;
use Hypertyr\Media\PublicFacts;
use Hypertyr\Media\RenderVersion;

final class FactsController {

	public static function register(): void {
		add_filter( 'rest_post_dispatch', array( self::class, 'protect_errors' ), 10, 3 );
		register_rest_route(
			SiteController::NAMESPACE,
			'/facts/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'show' ),
				'permission_callback' => array( self::class, 'allowed' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	private static function attachment_id( \WP_REST_Request $request ): int {
		$id = $request->get_url_params()['id'] ?? null;
		return is_numeric( $id ) ? (int) $id : 0;
	}

	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'hypertyr_no_facts', __( 'This image carries no hypertyr Label.', 'hypertyr' ), array( 'status' => 404 ) );
	}

	public static function allowed( \WP_REST_Request $request ): bool|\WP_Error {
		$id = self::attachment_id( $request );
		if ( ! PublicFacts::can_view( $id ) ) {
			return self::unavailable();
		}
		// Restrict cookie-dependent responses because the REST server permits cross-origin reads.
		$origin = $request->get_header( 'origin' );
		if ( ! PublicFacts::is_public( $id ) && ( $request->has_param( '_jsonp' ) || ( $origin && ! str_starts_with( home_url( '/' ), $origin . '/' ) ) ) ) {
			return self::unavailable();
		}
		return true;
	}

	public static function protect_errors( \WP_HTTP_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_HTTP_Response {
		if ( ! str_starts_with( $request->get_route(), '/' . SiteController::NAMESPACE . '/facts/' ) ) {
			return $response;
		}
		if ( $response->get_status() >= 400 ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		}
		// WordPress moves response headers into the body for enveloped requests.
		if ( $request->has_param( '_envelope' ) ) {
			add_filter( 'rest_send_nocache_headers', '__return_true' );
		}
		return $response;
	}

	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::attachment_id( $request );
		try {
			$facts = PublicFacts::create()->for_attachment( $id );
		} catch ( LabelError $error ) {
			return new \WP_REST_Response(
				array(
					'code'    => $error->reason,
					'message' => $error->getMessage(),
				),
				503,
				array( 'Cache-Control' => 'no-store' )
			);
		}
		if ( null === $facts ) {
			return self::unavailable();
		}
		$version  = $facts['render_version'];
		$response = rest_ensure_response( $facts );
		$public   = PublicFacts::is_public( $id );
		$current  = $public && '' !== $version && $version === $request->get_param( RenderVersion::QUERY ) && PublicFacts::facts_version() === $request->get_param( PublicFacts::QUERY );
		$response->header( 'Cache-Control', $current ? 'public, max-age=300' : ( $public ? 'no-store' : 'private, no-store' ) );
		return $response;
	}
}
