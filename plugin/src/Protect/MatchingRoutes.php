<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Rest\AttachmentController;
use Hypertyr\Rest\SiteController;

final class MatchingRoutes {

	public static function register(): void {
		$id_arg = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);
		register_rest_route(
			SiteController::NAMESPACE,
			'/attachments/(?P<id>\d+)/duplicates',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'match_duplicates' ),
				'args'                => $id_arg + self::match_args(),
				'permission_callback' => array( AttachmentController::class, 'can_edit' ),
			)
		);
		register_rest_route(
			SiteController::NAMESPACE,
			'/matching/quota',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'quota' ),
				'permission_callback' => static fn (): bool => current_user_can( 'upload_files' ),
			)
		);
		register_rest_route(
			SiteController::NAMESPACE,
			'/matching/fingerprints',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'index_selected' ),
					'args'                => self::index_args(),
					'permission_callback' => static fn (): bool => current_user_can( 'upload_files' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( self::class, 'cancel_selected' ),
					'args'                => self::cancel_args(),
					'permission_callback' => static fn (): bool => current_user_can( 'upload_files' ),
				),
			)
		);
	}

	public static function cached_duplicates( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( MatchingService::create()->cached_duplicates( self::request_id( $request ) ) );
	}

	public static function quota(): \WP_REST_Response|\WP_Error {
		return self::respond( static fn (): array => MatchingService::create()->quota() );
	}

	public static function match_duplicates( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id      = self::request_id( $request );
		$options = array(
			'confirm'             => (bool) $request['confirm'],
			'preview_id'          => is_string( $request['preview_id'] ) ? $request['preview_id'] : null,
			'candidate_ids'       => is_array( $request['candidate_ids'] ) ? $request['candidate_ids'] : null,
			'allow_target_upload' => null === $request['allow_target_upload'] ? true : (bool) $request['allow_target_upload'],
			'force_refresh'       => (bool) $request['force_refresh'],
			'dry_run'             => (bool) $request['dry_run'],
			'max_cost'            => is_int( $request['max_cost'] ) ? $request['max_cost'] : null,
		);
		return self::respond( static fn (): array => MatchingService::create()->match_duplicates( $id, $options ) );
	}

	public static function index_selected( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$ids     = is_array( $request['attachment_ids'] ) ? MatchingCandidates::unique_positive_ids( $request['attachment_ids'] ) : array();
		$options = array(
			'confirm'       => (bool) $request['confirm'],
			'preview_id'    => is_string( $request['preview_id'] ) ? $request['preview_id'] : null,
			'mode'          => is_string( $request['mode'] ) ? $request['mode'] : 'async',
			'force_refresh' => (bool) $request['force_refresh'],
			'dry_run'       => (bool) $request['dry_run'],
			'max_cost'      => is_int( $request['max_cost'] ) ? $request['max_cost'] : null,
		);
		return self::respond( static fn (): array => MatchingIndexer::create()->index_selected( $ids, $options ) );
	}

	public static function cancel_selected( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$ids        = is_array( $request['attachment_ids'] ) ? MatchingCandidates::unique_positive_ids( $request['attachment_ids'] ) : array();
		$preview_id = is_string( $request['preview_id'] ) ? $request['preview_id'] : null;
		return self::respond( static fn (): array => MatchingIndexer::create()->cancel_selected( $ids, $preview_id ) );
	}

	private static function request_id( \WP_REST_Request $request ): int {
		$raw = $request['id'];
		return is_int( $raw ) || is_numeric( $raw ) ? (int) $raw : 0;
	}

	private static function respond( callable $action ): \WP_REST_Response|\WP_Error {
		try {
			return rest_ensure_response( $action() );
		} catch ( MatchingError $error ) {
			return $error->to_wp_error();
		}
	}

	/** @return array<string, mixed> */
	private static function match_args(): array {
		return array(
			'confirm'             => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'preview_id'          => array(
				'type'     => array( 'string', 'null' ),
				'required' => false,
				'default'  => null,
			),
			'candidate_ids'       => array(
				'type'     => array( 'array', 'null' ),
				'required' => false,
				'default'  => null,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'maxItems' => MatchingStore::MAX_CANDIDATES,
			),
			'allow_target_upload' => array(
				'type'    => 'boolean',
				'default' => true,
			),
			'force_refresh'       => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'dry_run'             => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'max_cost'            => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
				'default'  => null,
				'minimum'  => 0,
			),
		);
	}

	/** @return array<string, mixed> */
	private static function index_args(): array {
		return array(
			'attachment_ids' => array(
				'type'     => 'array',
				'required' => true,
				'minItems' => 1,
				'maxItems' => MatchingIndexer::MAX_SELECTION,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'confirm'        => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'preview_id'     => array(
				'type'     => array( 'string', 'null' ),
				'required' => false,
				'default'  => null,
			),
			'mode'           => array(
				'type'    => 'string',
				'enum'    => array( 'async', 'sync' ),
				'default' => 'async',
			),
			'force_refresh'  => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'dry_run'        => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'max_cost'       => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
				'default'  => null,
				'minimum'  => 0,
			),
		);
	}

	/** @return array<string, mixed> */
	private static function cancel_args(): array {
		return array(
			'attachment_ids' => array(
				'type'     => 'array',
				'required' => false,
				'default'  => array(),
				'maxItems' => MatchingIndexer::MAX_SELECTION,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'preview_id'     => array(
				'type'     => array( 'string', 'null' ),
				'required' => false,
				'default'  => null,
			),
		);
	}
}
