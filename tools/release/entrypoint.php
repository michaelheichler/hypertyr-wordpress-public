<?php

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'HYPERTYR_FILE', __FILE__ );
define( 'HYPERTYR_DIR', plugin_dir_path( __FILE__ ) );
define( 'HYPERTYR_URL', plugin_dir_url( __FILE__ ) );

if ( ! defined( 'HYPERTYR_API_BASE' ) ) {
	define( 'HYPERTYR_API_BASE', 'https://app.hypertyr.de' );
}

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'Hypertyr\\' ) ) {
			return;
		}
		$relative = str_replace( '\\', '/', substr( $class_name, strlen( 'Hypertyr\\' ) ) );
		$path     = HYPERTYR_DIR . 'src/' . $relative . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

define( 'HYPERTYR_VERSION', Hypertyr\Support\PluginInfo::VERSION );

require_once Hypertyr\Support\PluginInfo::action_scheduler_path( HYPERTYR_DIR );

register_activation_hook( __FILE__, array( Hypertyr\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Hypertyr\Lifecycle::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Hypertyr\Plugin::class, 'boot' ) );
