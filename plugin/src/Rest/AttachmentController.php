<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\StepRetry;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\LabelRequest;
use Hypertyr\Label\LabelService;
use Hypertyr\Label\PanelSave;
use Hypertyr\Label\Placement;
use Hypertyr\Label\VerifiedPills;
use Hypertyr\Label\WithdrawnPills;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Protect\MatchingRoutes;
use Hypertyr\Check\CheckService;
use Hypertyr\Wizard\WizardService;

final class AttachmentController {

	public static function register(): void {
		$base = '/attachments/(?P<id>\d+)';
		self::route( $base, 'GET', array( self::class, 'show' ) );
		self::route( $base . '/refresh', 'POST', array( self::class, 'refresh' ) );
		self::route( $base . '/label', 'POST', array( self::class, 'label' ) );
		self::route( $base . '/label', 'DELETE', array( self::class, 'unlabel' ) );
		self::route( $base . '/check-preview', 'GET', array( self::class, 'check_preview' ) );
		self::route( $base . '/test', 'POST', array( self::class, 'test' ) );
		self::route( $base . '/certificate', 'POST', array( self::class, 'certificate' ) );
		self::route( $base . '/result-label', 'POST', array( self::class, 'result_label' ) );
		self::route( $base . '/creator', 'POST', array( self::class, 'creator' ) );
		self::route( $base . '/rights', 'POST', array( self::class, 'rights' ) );
		self::route( $base . '/retry', 'POST', array( self::class, 'retry_step' ) );
		self::route( $base . '/duplicates', 'GET', array( self::class, 'duplicates' ) );
		MatchingRoutes::register();
	}

	public static function duplicates( \WP_REST_Request $request ): \WP_REST_Response {
		return MatchingRoutes::cached_duplicates( $request );
	}

	public static function retry_step( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::int_param( $request, 'id' );
		return Errors::respond(
			static function () use ( $id, $request ): array {
				StepRetry::dispatch( $id, self::string_param( $request, 'check_id' ), restart_token: self::string_param( $request, 'restart_token' ) );
				AttachmentState::forget_cached_meta( $id );
				return AttachmentState::editor_view( $id );
			}
		);
	}

	public static function rights( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id      = self::int_param( $request, 'id' );
		$json    = $request->get_json_params();
		$changes = array_intersect_key( is_array( $json ) ? $json : array(), array_flip( Rights::FLAGS ) );
		return Errors::respond(
			static function () use ( $id, $changes ): array {
				Rights::update( $id, $changes );
				if ( null !== AttachmentState::label_state( $id ) ) {
					Jobs::schedule_credit_render( $id );
				}
				return AttachmentState::editor_view( $id );
			}
		);
	}

	public static function creator( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::int_param( $request, 'id' );
		if ( Authorship::save_owner( $id, self::string_param( $request, 'creator' ) ) && null !== AttachmentState::label_state( $id ) ) {
			Jobs::schedule_credit_render( $id );
		}
		return rest_ensure_response( AttachmentState::editor_view( $id ) );
	}

	public static function show( \WP_REST_Request $request ): \WP_REST_Response {
		$id = self::int_param( $request, 'id' );
		WithdrawnPills::check( $id );
		return rest_ensure_response( AttachmentState::editor_view( $id ) );
	}

	public static function refresh( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::int_param( $request, 'id' );
		return Errors::respond(
			static function () use ( $id ): array {
				CheckService::create()->refresh_if_due( $id );
				return AttachmentState::editor_view( $id );
			}
		);
	}

	// Because the panel has one Save (ruling of 2026-11-23), the image renders once.
	public static function label( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id     = self::int_param( $request, 'id' );
		$size   = null === $request['size'] ? null : self::int_param( $request, 'size' );
		$label  = null === $request['kind'] ? null : LabelRequest::of( LabelKind::from( self::string_param( $request, 'kind' ) ) )
			->keeping_mislabel( (bool) $request['keep_mislabel'] )
			->as_owner_relabel();
		$rights = array();
		foreach ( Rights::FLAGS as $flag ) {
			if ( null !== $request[ $flag ] ) {
				$rights[ $flag ] = (bool) $request[ $flag ];
			}
		}
		$restore = (bool) $request['restore'];
		if ( $restore && null !== $label ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'One save either restores the hypertyr Label or sets another Label.', 'hypertyr' ),
				array(
					'status' => 400,
					'params' => array( 'restore' ),
				)
			);
		}
		$creator = is_string( $request['creator'] ) ? $request['creator'] : null;
		$save    = new PanelSave( $label, $size, $creator, $rights, $restore );
		if ( $save->is_empty() ) {
			return self::missing( 'kind' );
		}
		return Errors::respond(
			static function () use ( $id, $save, $request ): \WP_REST_Response {
				$save->save( $id, self::string_param( $request, 'check_id' ) );
				return self::label_response( $id );
			}
		);
	}

	private static function missing( string $param ): \WP_Error {
		return new \WP_Error(
			'rest_missing_callback_param',
			__( 'The request names neither a Label nor a size.', 'hypertyr' ),
			array(
				'status' => 400,
				'params' => array( $param ),
			)
		);
	}

	public static function unlabel( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::int_param( $request, 'id' );
		return Errors::respond(
			static function () use ( $id ): array {
				LabelService::create()->remove( $id );
				return AttachmentState::editor_view( $id );
			}
		);
	}

	public static function check_preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::int_param( $request, 'id' );
		return Errors::respond( static fn (): array => WizardService::for_current_user()->check_preview( $id ) );
	}

	public static function test( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = self::int_param( $request, 'id' );
		return Errors::respond(
			static function () use ( $id, $request ): array {
				$publish = $request->get_param( 'publish_certificate' );
				$publish = is_bool( $publish ) ? $publish : null;
				if ( $request->has_param( 'check_id' ) ) {
					CheckService::create()->start_for_hypertyr_label( $id, $publish, self::string_param( $request, 'check_id' ) );
				} else {
					CheckService::create()->start( $id, $publish );
				}
				return AttachmentState::editor_view( $id );
			}
		);
	}

	public static function certificate( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id      = self::int_param( $request, 'id' );
		$replace = (bool) $request['confirm_conflict'];
		return Errors::respond(
			static function () use ( $id, $replace, $request ): \WP_REST_Response {
				VerifiedPills::create()->apply_verified_pill( $id, $replace, self::string_param( $request, 'check_id' ) );
				return self::label_response( $id );
			}
		);
	}

	public static function result_label( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id            = self::int_param( $request, 'id' );
		$label_request = LabelRequest::of( LabelKind::from( self::string_param( $request, 'kind' ) ) )
			->keeping_mislabel( (bool) $request['keep_mislabel'] );
		return Errors::respond(
			static function () use ( $id, $label_request, $request ): \WP_REST_Response {
				$check = \Hypertyr\Check\CheckIdentity::displayed( $id, self::string_param( $request, 'check_id' ) );
				ChosenLabels::create()->apply_for_result( $id, $label_request, $check );
				return self::label_response( $id );
			}
		);
	}

	private static function label_response( int $id ): \WP_REST_Response {
		return new \WP_REST_Response( AttachmentState::editor_view( $id ), 200 );
	}

	public static function can_edit( \WP_REST_Request $request ): bool {
		if ( ! empty( $request['restore'] ) && ! Connection::effective_account()->can( 'tests' ) ) {
			return false;
		}
		if ( ! empty( $request['ai_training_optout'] ) && ! Connection::effective_account()->can( 'protect' ) ) {
			return false;
		}
		$id = self::int_param( $request, 'id' );
		return current_user_can( 'upload_files' ) && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id );
	}

	public static function can_apply_result( \WP_REST_Request $request ): bool {
		return self::can_edit( $request ) && Connection::effective_account()->can( 'tests' );
	}

	public static function can_test( \WP_REST_Request $request ): bool {
		return self::can_apply_result( $request ) && current_user_can( CheckService::capability() );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private static function label_args( bool $resizable ): array {
		$args = array(
			'kind'          => array(
				'type'     => 'string',
				'required' => ! $resizable,
				'enum'     => LabelKind::values(),
			),
			'keep_mislabel' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
		if ( ! $resizable ) {
			return $args;
		}
		$args['size']    = array(
			'type'    => 'integer',
			'minimum' => Placement::SIZE_MIN,
			'maximum' => Placement::SIZE_MAX,
		);
		$args['creator'] = array( 'type' => 'string' );
		$args['restore'] = array(
			'type'    => 'boolean',
			'default' => false,
		);
		foreach ( Rights::FLAGS as $flag ) {
			$args[ $flag ] = array( 'type' => 'boolean' );
		}
		return $args;
	}

	/** @return array<string, array<string, mixed>> */
	private static function check_args( string $path, string $method ): array {
		if ( 'POST' !== $method || ! preg_match( '#/(test|result-label|certificate|label|retry)$#', $path ) ) {
			return array();
		}
		$required = str_ends_with( $path, '/result-label' ) || str_ends_with( $path, '/certificate' );
		$args     = array(
			'check_id' => array(
				'type'      => $required ? 'string' : array( 'string', 'null' ),
				'required'  => $required,
				'minLength' => 1,
			),
		);
		if ( str_ends_with( $path, '/test' ) ) {
			$args['publish_certificate'] = array( 'type' => 'boolean' );
		}
		if ( str_ends_with( $path, '/retry' ) ) {
			$args['restart_token'] = array(
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$',
			);
		}
		return $args;
	}

	/**
	 * @param non-falsy-string $path
	 */
	private static function route( string $path, string $method, callable $callback ): void {
		$args = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		) + self::check_args( $path, $method );
		if ( str_ends_with( $path, '/creator' ) ) {
			$args['creator'] = array(
				'type'     => 'string',
				'required' => true,
			);
		}
		if ( str_ends_with( $path, '/certificate' ) ) {
			$args['confirm_conflict'] = array(
				'type'    => 'boolean',
				'default' => false,
			);
		}
		if ( preg_match( '#/(result-)?label$#', $path ) && 'POST' === $method ) {
			$args += self::label_args( str_ends_with( $path, '/label' ) && ! str_ends_with( $path, '/result-label' ) );
		}
		$permission = match ( true ) {
			str_ends_with( $path, '/test' ), str_ends_with( $path, '/check-preview' ) => 'can_test',
			str_ends_with( $path, '/certificate' ), str_ends_with( $path, '/result-label' ) => 'can_apply_result',
			default => 'can_edit',
		};
		register_rest_route(
			SiteController::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => $callback,
				'args'                => $args,
				'permission_callback' => array( self::class, $permission ),
			)
		);
	}

	private static function int_param( \WP_REST_Request $request, string $key ): int {
		$value = $request->get_param( $key );
		return is_int( $value ) || is_numeric( $value ) ? (int) $value : 0;
	}

	private static function string_param( \WP_REST_Request $request, string $key ): string {
		$value = $request->get_param( $key );
		return is_string( $value ) ? $value : '';
	}
}
