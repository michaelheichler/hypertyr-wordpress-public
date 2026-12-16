<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Analytics\InteractionEvents;

final class AnalyticsController {

	public const PATH = '/analytics';

	public static function register(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			self::PATH,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'collect' ),
				'permission_callback' => static fn (): bool => current_user_can( 'upload_files' ),
			)
		);
	}

	public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
		$body = (array) ( $request->get_json_params() ?? json_decode( (string) $request->get_body(), true ) ?? array() );
		return new \WP_REST_Response( array( 'accepted' => InteractionEvents::accept( $body ) ), 202 );
	}
}
