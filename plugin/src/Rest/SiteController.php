<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Admin\ClientState;
use Hypertyr\Admin\Overview;
use Hypertyr\Admin\SystemStatus;
use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Rights;
use Hypertyr\Check\CheckService;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionMethod;
use Hypertyr\Connection\SiteKey;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelService;
use Hypertyr\Support\PlanSettings;
use Hypertyr\Support\Settings;
use Hypertyr\Wizard\UploaderPreference;

final class SiteController {

	public const NAMESPACE = 'hypertyr/v1';

	private const ARGS = array(
		'POST /connection' => array(
			'key' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		),
		'POST /uploader'   => array(
			'core' => array(
				'type'     => 'boolean',
				'required' => true,
			),
		),
	);

	public static function register(): void {
		self::route( 'GET /state', 'upload_files', static fn () => rest_ensure_response( ClientState::build() ) );
		self::route( 'GET /overview', 'manage_options', static fn () => rest_ensure_response( Overview::build() ) );
		self::route( 'GET /system-status', 'manage_options', static fn () => rest_ensure_response( SystemStatus::snapshot( false ) ) );
		self::route( 'POST /system-status/check', 'manage_options', static fn () => rest_ensure_response( SystemStatus::snapshot( true ) ) );
		self::route( 'POST /connection', 'manage_options', array( self::class, 'connect' ) );
		self::route( 'DELETE /connection', 'manage_options', array( self::class, 'disconnect' ) );
		self::route( 'POST /connection/refresh', 'manage_options', array( self::class, 'refresh' ) );
		self::route( 'POST /site/trust/challenge', 'manage_options', array( self::class, 'trust_challenge' ) );
		self::route( 'POST /site/trust/verify', 'manage_options', array( self::class, 'trust_verify' ) );
		self::route( 'GET /site/notifications', 'manage_options', array( self::class, 'site_notifications' ) );
		self::route( 'POST /site/notifications', 'manage_options', array( self::class, 'update_site_notifications' ) );
		self::route( 'POST /settings', 'manage_options', array( self::class, 'settings' ) );
		self::route( 'POST /labels/remove-all', 'manage_options', array( self::class, 'remove_all_labels' ) );
		self::route( 'POST /uploader', 'upload_files', array( self::class, 'uploader' ) );
		self::route( 'GET /quota', CheckService::capability( ... ), static fn () => Errors::respond( static fn (): array => CheckService::create()->quota() ) );
	}

	public static function connect( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( Connection::is_usable() && ConnectionMethod::OAuth->value === ( Connection::summary()['method'] ?? '' ) ) {
			return new \WP_Error(
				'hypertyr_login_connected',
				__( 'The site is connected via hypertyr login. Disconnect first before entering a Site key.', 'hypertyr' ),
				array( 'status' => 409 )
			);
		}
		$raw_key = $request->get_param( 'key' );
		$key     = is_string( $raw_key ) ? $raw_key : '';
		return Errors::respond(
			static function () use ( $key ): array {
				Connection::connect( SiteKey::parse( $key ), ConnectionMethod::Key );
				Config::refresh();
				return ClientState::build();
			}
		);
	}

	public static function disconnect(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				Connection::disconnect();
				return ClientState::build();
			}
		);
	}

	public static function refresh(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				try {
					Connection::refresh();
				} catch ( ApiError $error ) {
					// Because the plugin signed out, the page needs the new state.
					if ( ApiError::PLAN_REQUIRED !== $error->detail ) {
						throw $error;
					}
				}
				Config::refresh();
				return ClientState::build();
			}
		);
	}

	public static function trust_challenge(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				$challenge = Connection::client()->site_trust_challenge();
				Connection::refresh();
				return array(
					'challenge' => $challenge,
					'state'     => ClientState::build(),
				);
			}
		);
	}

	public static function trust_verify(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				$trust = Connection::client()->site_trust_verify();
				Connection::refresh();
				return array(
					'trust' => $trust,
					'state' => ClientState::build(),
				);
			}
		);
	}

	public static function site_notifications(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				$raw = Connection::client()->site_notifications();
				return array(
					'notifications' => Account::clean_notifications( $raw ) ?? $raw,
				);
			}
		);
	}

	public static function update_site_notifications( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$payload = self::sanitize_site_notifications_payload( $request->get_params() );
		return Errors::respond(
			static function () use ( $payload ): array {
				$raw = Connection::client()->update_site_notifications( $payload );
				Connection::refresh();
				return array(
					'notifications' => Account::clean_notifications( $raw ) ?? $raw,
					'state'         => ClientState::build(),
				);
			}
		);
	}

	/**
	 * @param array<int|string, mixed> $input
	 * @return array{mode: string, connection_push: bool, connection_email: bool, failures_push: bool, failures_email: bool, batch_push: bool, batch_email: bool}
	 */
	public static function sanitize_site_notifications_payload( array $input ): array {
		return array(
			'mode'             => 'custom' === ( $input['mode'] ?? '' ) ? 'custom' : 'inherit',
			'connection_push'  => ! empty( $input['connection_push'] ),
			'connection_email' => array_key_exists( 'connection_email', $input ) ? (bool) $input['connection_email'] : true,
			'failures_push'    => array_key_exists( 'failures_push', $input ) ? (bool) $input['failures_push'] : true,
			'failures_email'   => array_key_exists( 'failures_email', $input ) ? (bool) $input['failures_email'] : true,
			'batch_push'       => array_key_exists( 'batch_push', $input ) ? (bool) $input['batch_push'] : true,
			'batch_email'      => array_key_exists( 'batch_email', $input ) ? (bool) $input['batch_email'] : true,
		);
	}

	public static function settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$input    = (array) $request->get_json_params();
		$apply_to = 'all' === ( $input['apply_to'] ?? null ) ? 'all' : 'new';
		$account  = Connection::effective_account();
		if ( ! PlanSettings::allows( $account, $input ) ) {
			return new \WP_Error( 'hypertyr_plan_required', __( 'Your plan does not include this setting.', 'hypertyr' ), array( 'status' => 403 ) );
		}
		return Errors::respond(
			static function () use ( $input, $apply_to, $account ): array {
				Settings::save( $input, $apply_to, publish_policy: true );
				return array( 'settings' => PlanSettings::visible( $account ) );
			}
		);
	}

	public static function remove_all_labels(): \WP_REST_Response|\WP_Error {
		return Errors::respond(
			static function (): array {
				$service = LabelService::create();
				$removed = 0;
				$kept    = 0;
				foreach ( Rights::labelled_ids() as $id ) {
					if ( 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
						++$kept;
						continue;
					}
					try {
						$service->remove( $id );
						++$removed;
					} catch ( LabelError ) {
						++$kept;
					}
				}
				return array(
					'removed' => $removed,
					'kept'    => $kept,
					'state'   => ClientState::build( true ),
				);
			}
		);
	}

	public static function uploader( \WP_REST_Request $request ): \WP_REST_Response {
		$user = get_current_user_id();
		UploaderPreference::choose_core( $user, (bool) $request['core'] );
		return rest_ensure_response( array( 'core' => UploaderPreference::prefers_core( $user ) ) );
	}

	/**
	 * @param array<string, mixed> $defaults
	 * @return array<string, array{type: string}>
	 */
	private static function boolean_args( array $defaults ): array {
		return array_fill_keys( array_keys( array_filter( $defaults, 'is_bool' ) ), array( 'type' => 'boolean' ) );
	}

	private static function route( string $endpoint, string|\Closure $capability, callable $callback ): void {
		$args = self::ARGS[ $endpoint ] ?? array();
		if ( 'POST /settings' === $endpoint ) {
			$args = self::boolean_args( Settings::defaults() );
		} elseif ( 'POST /site/notifications' === $endpoint ) {
			$args         = self::boolean_args( self::sanitize_site_notifications_payload( array() ) );
			$args['mode'] = array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array( 'custom', 'inherit' ),
			);
		}
		$parts = explode( ' ', $endpoint, 2 );
		if ( count( $parts ) < 2 || '' === $parts[1] || '0' === $parts[1] ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE,
			$parts[1],
			array(
				'methods'             => $parts[0],
				'callback'            => $callback,
				'args'                => $args,
				'permission_callback' => static fn (): bool => current_user_can( $capability instanceof \Closure ? $capability() : $capability ),
			)
		);
	}
}
