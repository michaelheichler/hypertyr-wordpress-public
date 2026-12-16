<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Label\LabelKind;
use Hypertyr\Wizard\WizardAccess;
use Hypertyr\Wizard\WizardService;
use Hypertyr\Wizard\WizardSession;

final class WizardController {

	public const SCOPE_PARAM = 'only';

	public static function register(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			'/wizard',
			array(
				self::endpoint( 'GET', 'show' ),
				self::endpoint( 'POST', 'start' ) + array(
					'args' => array(
						'replace' => self::flag(),
					),
				),
				self::endpoint( 'DELETE', 'finish' ) + array(
					'args' => array(
						'settled_only' => self::flag(),
					),
				),
			)
		);
		register_rest_route(
			SiteController::NAMESPACE,
			'/wizard/pin',
			array( 'permission_callback' => array( WizardAccess::class, 'can_label' ) ) + self::endpoint( 'GET', 'pin' )
		);
		self::register_decisions();
	}

	private static function register_decisions(): void {
		register_rest_route(
			SiteController::NAMESPACE,
			'/wizard/decisions',
			array( 'permission_callback' => array( WizardAccess::class, 'can_label' ) ) + self::endpoint( 'POST', 'decide' ) + array(
				'args' => array(
					'decisions' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => self::decision_schema(),
					),
				),
			)
		);
	}

	// Because the server refuses a decision made on a Check that a newer one replaced.
	/**
	 * @return array<string, mixed>
	 */
	private static function decision_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'                  => array(
					'type'     => 'integer',
					'required' => true,
				),
				'kind'                => array(
					'type' => array( 'string', 'null' ),
				),
				'keep_mislabel'       => array( 'type' => 'boolean' ),
				'verified_pill'       => array( 'type' => 'boolean' ),
				'check'               => array( 'type' => 'boolean' ),
				'check_id'            => array(
					'type'     => array( 'string', 'null' ),
					'required' => true,
				),
				'publish_certificate' => array( 'type' => 'boolean' ),
				'creator'             => array(
					'type'      => 'string',
					'maxLength' => 400,
				),
				'rights'              => array(
					'type'       => 'object',
					'properties' => array(
						'copyright'          => array( 'type' => 'boolean' ),
						'ai_training_optout' => array( 'type' => 'boolean' ),
					),
				),
			),
		);
	}

	public static function show( \WP_REST_Request $request ): \WP_REST_Response {
		return self::read( WizardSession::current( get_current_user_id() ), self::scope( $request ) );
	}

	public static function pin(): \WP_REST_Response {
		return rest_ensure_response( WizardService::pin( WizardSession::for_pin( get_current_user_id() ) ) );
	}

	public static function start( \WP_REST_Request $request ): \WP_REST_Response {
		$service = WizardService::for_current_user();
		$session = $service->start( get_current_user_id(), (bool) $request['replace'] );
		return rest_ensure_response( $service->read( $session, self::scope( $request ) ) );
	}

	// Because images of an earlier batch may still wait for the Wizard Pin.
	public static function finish( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id = get_current_user_id();
		$session = WizardSession::current( $user_id );
		if ( null !== $session && $request['settled_only'] && ! WizardService::is_settled( $session ) ) {
			return self::read( $session, self::scope( $request ) );
		}
		WizardSession::end( $user_id );
		return self::read( null );
	}

	public static function decide( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$session = WizardSession::current( get_current_user_id() );
		if ( null === $session ) {
			return new \WP_Error( 'hypertyr_no_wizard', __( 'No Upload Wizard is open.', 'hypertyr' ), array( 'status' => 404 ) );
		}
		$raw_decisions = $request->get_param( 'decisions' );
		$decisions     = array();
		foreach ( is_array( $raw_decisions ) ? $raw_decisions : array() as $decision ) {
			if ( ! is_array( $decision ) ) {
				continue;
			}
			$kind = $decision['kind'] ?? null;
			if ( null !== $kind && ( ! is_string( $kind ) || null === LabelKind::tryFrom( $kind ) ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'The Label is unknown.', 'hypertyr' ), array( 'status' => 400 ) );
			}
			$decisions[] = $decision;
		}
		return Errors::respond(
			static function () use ( $session, $decisions, $request ): \WP_REST_Response {
				WizardService::for_current_user()->decide( $session, $decisions );
				return self::read( $session, self::scope( $request ) );
			}
		);
	}

	/**
	 * @param list<int>|null $only
	 */
	private static function read( ?WizardSession $session, ?array $only = null ): \WP_REST_Response {
		return rest_ensure_response( WizardService::for_current_user()->read( $session, $only ) );
	}

	// Because the Wizard Pin resumes the whole session, a missing scope shows every image.
	/**
	 * @return list<int>|null
	 */
	private static function scope( \WP_REST_Request $request ): ?array {
		$only = $request->get_param( self::SCOPE_PARAM );
		if ( null === $only ) {
			return null;
		}
		$parts = is_array( $only ) ? $only : ( is_string( $only ) ? explode( ',', $only ) : ( is_int( $only ) ? array( $only ) : array() ) );
		$ids   = array();
		foreach ( $parts as $part ) {
			if ( ! is_int( $part ) && ! is_numeric( $part ) ) {
				continue;
			}
			$id = (int) $part;
			if ( 0 !== $id ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * @return array{type: string, default: bool}
	 */
	private static function flag(): array {
		return array(
			'type'    => 'boolean',
			'default' => false,
		);
	}

	/**
	 * @return array{methods: string, callback: array{class-string<self>, string}, permission_callback: array{class-string<WizardAccess>, string}}
	 */
	private static function endpoint( string $method, string $callback ): array {
		return array(
			'methods'             => $method,
			'callback'            => array( self::class, $callback ),
			'permission_callback' => array( WizardAccess::class, 'can_upload' ),
		);
	}
}
