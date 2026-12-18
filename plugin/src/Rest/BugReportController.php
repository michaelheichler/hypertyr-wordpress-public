<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\ErrorReports\ConsentResult;
use Hypertyr\ErrorReports\ErrorLog;
use Hypertyr\ErrorReports\ErrorReport;

// Because an unconnected site sends nothing without consent, this route demands it.
final class BugReportController {

	public const PATH = '/bug-report';

	public static function register(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			self::PATH,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'summary' ),
					'permission_callback' => array( self::class, 'allowed' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'send' ),
					'permission_callback' => array( self::class, 'allowed' ),
					'args'                => self::send_args(),
				),
			)
		);
	}

	public static function allowed(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function summary(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'records' => ErrorLog::count() ), 200 );
	}

	public static function send( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( true !== $request->get_param( 'consent' ) ) {
			return new \WP_Error( 'hypertyr_consent_required', __( 'The report needs consent.', 'hypertyr' ), array( 'status' => 400 ) );
		}
		$description = $request->get_param( 'description' );
		$result      = ErrorReport::send_consent( is_string( $description ) ? $description : '' );
		return match ( $result ) {
			ConsentResult::Sent    => new \WP_REST_Response( array( 'sent' => true ), 202 ),
			ConsentResult::Nothing => new \WP_Error( 'hypertyr_report_empty', __( 'The report is empty.', 'hypertyr' ), array( 'status' => 422 ) ),
			ConsentResult::Failed  => new \WP_Error( 'hypertyr_report_failed', __( 'The report could not be sent.', 'hypertyr' ), array( 'status' => 502 ) ),
		};
	}

	/** @return array<string, array<string, mixed>> */
	private static function send_args(): array {
		return array(
			'consent'     => array(
				'type'     => 'boolean',
				'required' => true,
			),
			'description' => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => ErrorReport::MAX_DESCRIPTION,
			),
		);
	}
}
