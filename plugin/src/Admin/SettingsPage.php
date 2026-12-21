<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Connection\Connection;
use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Support\PluginInfo;

final class SettingsPage {

	public const SLUG               = 'hypertyr';
	public const SETTINGS_SLUG      = 'hypertyr-settings';
	public const NOTIFICATIONS_SLUG = 'hypertyr-notifications';
	public const STATUS_SLUG        = 'hypertyr-status';
	public const VIEW_OVERVIEW      = 'overview';
	public const VIEW_SETTINGS      = 'settings';
	public const VIEW_NOTIFICATIONS = 'notifications';
	public const VIEW_STATUS        = 'status';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), PHP_INT_MAX );
		add_filter( 'plugin_action_links_' . plugin_basename( PluginInfo::file() ), array( self::class, 'action_links' ) );
		add_action( 'admin_notices', array( self::class, 'reconnect_notice' ) );
		add_action( 'admin_init', array( self::class, 'redirect_after_activation' ) );
	}

	public static function reconnect_notice(): void {
		$screen = get_current_screen();
		if ( ! current_user_can( 'manage_options' ) || ! Connection::state()->needs_reconnect() || ( $screen && str_contains( $screen->id, self::SLUG ) ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The hypertyr service can no longer use the key of this site. Labels already set stay in the images.', 'hypertyr' ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Connect again', 'hypertyr' ) . '</a></p></div>';
	}

	public static function url( string $slug = self::SLUG ): string {
		return admin_url( 'admin.php?page=' . $slug );
	}

	public static function menu(): void {
		$pages = array(
			add_menu_page(
				__( 'hypertyr', 'hypertyr' ),
				__( 'hypertyr', 'hypertyr' ),
				'manage_options',
				self::SLUG,
				array( self::class, 'render' ),
				self::menu_icon()
			),
			add_submenu_page( self::SLUG, __( 'hypertyr', 'hypertyr' ), __( 'Overview', 'hypertyr' ), 'manage_options', self::SLUG, array( self::class, 'render' ) ),
			add_submenu_page( self::SLUG, __( 'hypertyr Settings', 'hypertyr' ), __( 'Settings', 'hypertyr' ), 'manage_options', self::SETTINGS_SLUG, array( self::class, 'render_settings' ) ),
			add_submenu_page( self::SLUG, __( 'hypertyr Notifications', 'hypertyr' ), __( 'Notifications', 'hypertyr' ), 'manage_options', self::NOTIFICATIONS_SLUG, array( self::class, 'render_notifications' ) ),
			add_submenu_page( self::SLUG, __( 'hypertyr System status', 'hypertyr' ), __( 'System status', 'hypertyr' ), 'manage_options', self::STATUS_SLUG, array( self::class, 'render_status' ) ),
		);
		foreach ( array_unique( array_filter( $pages ) ) as $hook ) {
			add_action( 'load-' . $hook, array( Assets::class, 'enqueue_settings' ) );
		}
	}

	public static function render(): void {
		self::mount( self::VIEW_OVERVIEW, __( 'hypertyr', 'hypertyr' ) );
	}

	public static function render_settings(): void {
		self::mount( self::VIEW_SETTINGS, __( 'hypertyr Settings', 'hypertyr' ) );
	}

	public static function render_notifications(): void {
		self::mount( self::VIEW_NOTIFICATIONS, __( 'hypertyr Notifications', 'hypertyr' ) );
	}

	public static function render_status(): void {
		self::mount( self::VIEW_STATUS, __( 'hypertyr System status', 'hypertyr' ) );
	}

	private static function mount( string $view, string $title ): void {
		echo '<div class="wrap hypertyr-wrap"><h1 class="screen-reader-text">' . esc_html( $title ) . '</h1>';
		echo '<div id="hypertyr-settings" class="hypertyr-root" data-view="' . esc_attr( $view ) . '"></div>';
		echo '<noscript><p>' . esc_html__( 'The hypertyr settings need JavaScript.', 'hypertyr' ) . '</p></noscript></div>';
	}

	/**
	 * @param array<int|string, string> $links
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		return array_merge(
			array(
				'<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Overview', 'hypertyr' ) . '</a>',
				'<a href="' . esc_url( self::url( self::SETTINGS_SLUG ) ) . '">' . esc_html__( 'Settings', 'hypertyr' ) . '</a>',
			),
			$links
		);
	}

	public static function welcome_url(): string {
		return add_query_arg( 'hypertyr_welcome', '1', self::url() );
	}

	// Because a bulk, network or CLI activation has no owner looking at it.
	public static function redirect_after_activation(): void {
		if ( ! get_option( Welcome::OPTION ) ) {
			return;
		}
		delete_option( Welcome::OPTION );
		if ( wp_doing_ajax() || is_network_admin() || isset( $_GET['activate-multi'] ) || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		wp_safe_redirect( self::welcome_url() );
		exit;
	}

	public static function menu_icon(): string {
		$icon = DisplayArtwork::for_current_site()->svg_uri( DisplayArtwork::MENU );
		return '' === $icon ? 'none' : $icon;
	}
}
