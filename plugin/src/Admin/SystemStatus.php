<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Connection\Connection;
use Hypertyr\Connection\ConnectionState;
use Hypertyr\Support\PluginInfo;

final class SystemStatus {

	public const HEALTH_PATH       = '/api/health/ready';
	public const SERVICE_TRANSIENT = 'hypertyr_service_status_cache';
	private const CACHE_TTL        = 60;

	/**
	 * @param callable|null             $health_probe
	 * @param array<string, mixed>|null $update_override
	 * @return array<string, mixed>
	 */
	public static function snapshot(
		bool $force = false,
		?callable $health_probe = null,
		?array $update_override = null
	): array {
		$update    = $update_override ?? self::local_plugin_info();
		$service   = self::check_service( $force, $health_probe );
		$changelog = $update['changelog'] ?? array();

		return array(
			'plugin'     => array(
				'installed_version' => is_string( $update['installed_version'] ?? null ) ? $update['installed_version'] : '',
				'latest_version'    => isset( $update['latest_version'] ) && is_string( $update['latest_version'] ) ? $update['latest_version'] : null,
				'update_available'  => ! empty( $update['update_available'] ),
				'update_status'     => is_string( $update['update_status'] ?? null ) ? $update['update_status'] : 'unavailable',
				'released_at'       => is_string( $update['released_at'] ?? null ) ? $update['released_at'] : '',
				'changelog'         => is_array( $changelog ) ? array_values( array_filter( $changelog, 'is_string' ) ) : array(),
				'update_url'        => isset( $update['update_url'] ) && is_string( $update['update_url'] ) ? $update['update_url'] : null,
			),
			'service'    => array(
				'online'            => (bool) $service['online'],
				'connection_status' => self::connection_status(),
			),
			'checked_at' => (int) $service['checked_at'],
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function local_plugin_info(): array {
		return array(
			'installed_version' => defined( 'HYPERTYR_VERSION' ) ? (string) HYPERTYR_VERSION : PluginInfo::VERSION,
			'latest_version'    => null,
			'update_available'  => false,
			'update_status'     => 'unavailable',
			'released_at'       => '',
			'changelog'         => array(),
			'update_url'        => null,
		);
	}

	/**
	 * @return array{online: bool, checked_at: int}
	 */
	private static function check_service( bool $force, ?callable $health_probe ): array {
		if ( null !== $health_probe ) {
			return array(
				'online'     => self::run_probe( $health_probe ),
				'checked_at' => time(),
			);
		}
		if ( ! Connection::is_usable() ) {
			return array(
				'online'     => false,
				'checked_at' => time(),
			);
		}
		$cached = $force ? null : self::cached_service();
		if ( null !== $cached ) {
			return $cached;
		}
		$result = array(
			'online'     => self::probe_remote_health(),
			'checked_at' => time(),
		);
		set_transient( self::SERVICE_TRANSIENT, $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * @return array{online: bool, checked_at: int}|null
	 */
	private static function cached_service(): ?array {
		$cached = get_transient( self::SERVICE_TRANSIENT );
		if ( ! is_array( $cached ) || ! isset( $cached['online'], $cached['checked_at'] ) ) {
			return null;
		}
		return array(
			'online'     => (bool) $cached['online'],
			'checked_at' => (int) $cached['checked_at'],
		);
	}

	private static function run_probe( callable $health_probe ): bool {
		try {
			return (bool) $health_probe();
		} catch ( \Throwable ) {
			return false;
		}
	}

	private static function probe_remote_health(): bool {
		try {
			$payload = Connection::client()->get_public_json( self::HEALTH_PATH, array(), 4 );
			$status  = $payload['status'] ?? null;
			return is_string( $status ) && in_array( strtolower( $status ), array( 'ok', 'ready', 'healthy' ), true );
		} catch ( \Throwable ) {
			return false;
		}
	}

	private static function connection_status(): string {
		return match ( Connection::state() ) {
			ConnectionState::Connected    => 'connected',
			ConnectionState::Disconnected => 'disconnected',
			default                       => 'attention',
		};
	}
}
