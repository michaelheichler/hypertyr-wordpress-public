<?php

declare(strict_types=1);

namespace Hypertyr\Support;

final class PluginInfo {

	public const VERSION = '1.0.0';

	private const DEFAULT_API_BASE = 'https://app.hypertyr.de';

	public static function file(): string {
		return dirname( __DIR__, 2 ) . '/hypertyr.php';
	}

	public static function dir(): string {
		return plugin_dir_path( self::file() );
	}

	public static function url(): string {
		return plugin_dir_url( self::file() );
	}

	public static function api_base(): string {
		return defined( 'HYPERTYR_API_BASE' ) ? (string) HYPERTYR_API_BASE : self::DEFAULT_API_BASE;
	}

	public static function action_scheduler_path( ?string $base_dir = null ): string {
		$root   = null !== $base_dir ? rtrim( $base_dir, '/\\' ) . '/' : dirname( __DIR__, 2 ) . '/';
		$vendor = $root . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
		if ( is_readable( $vendor ) ) {
			return $vendor;
		}
		return $root . 'lib/action-scheduler/action-scheduler.php';
	}
}
