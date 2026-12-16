<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Label\LabelError;
use Hypertyr\Media\PublicFacts;
use Hypertyr\Media\RenderVersion;

final class FactsController {

	public static function register(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			'/facts/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'show' ),
				'permission_callback' => '__return_true',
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

	public static function show( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$raw_id = $request->get_param( 'id' );
		$id     = is_int( $raw_id ) || is_numeric( $raw_id ) ? (int) $raw_id : 0;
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
			return new \WP_Error( 'hypertyr_no_facts', __( 'This image carries no hypertyr Label.', 'hypertyr' ), array( 'status' => 404 ) );
		}
		$version  = $facts['render_version'];
		$response = rest_ensure_response( $facts );
		$public   = PublicFacts::is_public( $id );
		$current  = $public && '' !== $version && $version === $request->get_param( RenderVersion::QUERY ) && PublicFacts::facts_version() === $request->get_param( PublicFacts::QUERY );
		$response->header( 'Cache-Control', $current ? 'public, max-age=300' : ( $public ? 'no-store' : 'private, no-store' ) );
		return $response;
	}
}
