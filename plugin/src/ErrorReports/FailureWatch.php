<?php

declare(strict_types=1);

namespace Hypertyr\ErrorReports;

use Hypertyr\Jobs\Jobs;

// Because every hypertyr request passes the core HTTP hooks, one watcher sees all.
/** @phpstan-import-type Record from FailureRecord */
final class FailureWatch {

	/** @var list<array{url: string, started: float}> */
	private static array $open = array();

	private static bool $registered = false;

	// Because a memory fatal leaves no room, freeing this reserve lets the log write.
	private static ?string $reserve = null;

	public const RESERVE_BYTES = 65536;

	public static function register(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		self::$reserve    = str_repeat( "\0", self::RESERVE_BYTES );
		add_filter( 'pre_http_request', array( self::class, 'before_request' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( self::class, 'after_request' ), 10, 5 );
		add_action( 'action_scheduler_failed_execution', array( self::class, 'job_failed' ), 10, 2 );
		register_shutdown_function( array( self::class, 'at_shutdown' ) );
	}

	/** @param array<mixed> $args */
	public static function before_request( mixed $pre, array $args, string $url ): mixed {
		self::quietly( static fn () => self::open_request( $pre, $args, $url ) );
		return $pre;
	}

	// Because http_api_debug passes response, context, transport, arguments and URL.
	public static function after_request( mixed ...$hook_args ): void {
		self::quietly( static fn () => self::close_request( $hook_args ) );
	}

	public static function job_failed( mixed $action_id, mixed $error ): void {
		self::quietly(
			static function () use ( $action_id, $error ): void {
				if ( $error instanceof \Throwable && self::hypertyr_action( $action_id ) ) {
					self::store( PhpFailure::from_throwable( $error, 'background_step' ) );
				}
			}
		);
	}

	// Because a step that ends in a handled error never reaches Action Scheduler.
	public static function step_failed( \Throwable $error ): void {
		self::quietly( static fn () => self::store( PhpFailure::from_throwable( $error, 'background_step' ) ) );
	}

	public static function reserved_bytes(): int {
		return null === self::$reserve ? 0 : strlen( self::$reserve );
	}

	public static function at_shutdown(): void {
		self::$reserve = null;
		self::quietly( static fn () => self::store( PhpFailure::from_fatal( error_get_last(), self::context() ) ) );
	}

	// Because logging must never break the request, the job batch or the step record.
	private static function quietly( \Closure $work ): void {
		try {
			$work();
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @param array<mixed> $args */
	private static function open_request( mixed $pre, array $args, string $url ): void {
		if ( null === HttpFailure::hypertyr_path( $url ) ) {
			return;
		}
		if ( false === $pre ) {
			self::$open[] = array(
				'url'     => $url,
				'started' => microtime( true ),
			);
		} elseif ( $pre instanceof \WP_Error ) {
			self::store( self::blocked( $url, self::method( $args ) ) );
		}
	}

	/** @param array<int, mixed> $hook_args */
	private static function close_request( array $hook_args ): void {
		$response = $hook_args[0] ?? null;
		$args     = $hook_args[3] ?? array();
		$url      = $hook_args[4] ?? '';
		$open     = end( self::$open );
		if ( false === $open || ( is_string( $url ) && '' !== $url && $url !== $open['url'] ) ) {
			return;
		}
		array_pop( self::$open );
		if ( ! is_array( $response ) && ! $response instanceof \WP_Error ) {
			return;
		}
		$request = array(
			'url'         => $open['url'],
			'method'      => self::method( is_array( $args ) ? $args : array() ),
			'duration_ms' => (int) round( ( microtime( true ) - $open['started'] ) * 1000 ),
		);
		$record  = HttpFailure::classify( $response, $request );
		if ( null !== $record ) {
			self::store( $record );
			return;
		}
		if ( is_array( $response ) ) {
			ErrorReport::after_contact( $request['url'] );
		}
	}

	/** @param Record|null $record */
	private static function store( ?array $record ): void {
		if ( null !== $record ) {
			ErrorLog::add( $record );
		}
	}

	/** @return Record|null */
	private static function blocked( string $url, string $method ): ?array {
		$path = (string) HttpFailure::hypertyr_path( $url );
		if ( str_starts_with( $path, ErrorReport::ROUTE ) ) {
			return null;
		}
		return FailureRecord::create(
			array(
				'side'      => 'site',
				'class'     => 'blocked_request',
				'operation' => HttpFailure::operation( $path, $method ),
			)
		);
	}

	/** @param array<mixed> $args */
	private static function method( array $args ): string {
		return is_string( $args['method'] ?? null ) ? $args['method'] : 'GET';
	}

	private static function hypertyr_action( mixed $action_id ): bool {
		if ( ! class_exists( '\ActionScheduler' ) || ! is_numeric( $action_id ) ) {
			return false;
		}
		$action = \ActionScheduler::store()->fetch_action( (string) $action_id );
		return Jobs::GROUP === $action->get_group() || str_starts_with( $action->get_hook(), 'hypertyr_' );
	}

	private static function context(): string {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest_request';
		}
		if ( wp_doing_cron() || did_action( 'action_scheduler_before_execute' ) > 0 ) {
			return 'background_step';
		}
		return is_admin() ? 'admin_page' : 'site_page';
	}
}
