<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Connection\Connection;
use Hypertyr\Support\PluginInfo;

final class Assets {

	private const ARTWORK = 'hypertyr-artwork';

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin' ) );
		add_action( 'wp_enqueue_media', array( self::class, 'enqueue_media' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue_editor' ) );
	}

	public static function enqueue_admin( string $hook ): void {
		if ( in_array( $hook, array( 'upload.php', 'post.php' ), true ) ) {
			self::enqueue_media();
		}
		if ( WizardScreen::takes_over( $hook ) || WizardScreen::offers_return( $hook ) ) {
			self::script( 'wizard' );
		}
		$pin = WizardPin::for_screen( $hook );
		if ( null !== $pin && self::bundle( 'pin' ) ) {
			wp_add_inline_script( 'hypertyr-pin', 'window.hypertyrPin = ' . wp_json_encode( $pin ) . ';', 'before' );
		}
	}

	public static function enqueue_settings(): void {
		if ( current_user_can( 'upload_files' )
			&& get_current_screen()?->id === get_plugin_page_hookname( SettingsPage::SETTINGS_SLUG, SettingsPage::SLUG )
			&& Connection::effective_account()->can( 'protect' )
		) {
			wp_enqueue_media();
		}
		self::script( 'settings' );
	}

	public static function enqueue_media(): void {
		if ( current_user_can( 'upload_files' ) ) {
			self::script( 'media' );
		}
		if ( did_action( 'wp_enqueue_media' ) ) {
			self::enqueue_wizard();
		}
	}

	public static function enqueue_editor(): void {
		if ( current_user_can( 'upload_files' ) ) {
			self::script( 'editor' );
		}
		self::enqueue_wizard();
	}

	// Because the media modal patches need what wp_enqueue_media() prepares.
	private static function enqueue_wizard(): void {
		if ( WizardScreen::active() ) {
			self::script( 'wizard', did_action( 'wp_enqueue_media' ) ? array( 'media-views' ) : array() );
		}
	}

	/**
	 * @param list<string> $extra_dependencies
	 */
	private static function script( string $entry, array $extra_dependencies = array() ): void {
		if ( is_admin() && ( 'settings' !== $entry || get_current_screen()?->id === get_plugin_page_hookname( SettingsPage::SETTINGS_SLUG, SettingsPage::SLUG ) ) ) {
			self::register_artwork();
			$extra_dependencies[] = self::ARTWORK;
		}
		if ( self::bundle( $entry, $extra_dependencies ) ) {
			wp_add_inline_script( 'hypertyr-' . $entry, 'window.hypertyrState = ' . wp_json_encode( ClientState::build( 'settings' === $entry ) ) . ';', 'before' );
		}
	}

	private static function register_artwork(): void {
		if ( wp_script_is( self::ARTWORK, 'registered' ) ) {
			return;
		}
		wp_register_script( self::ARTWORK, false, array(), PluginInfo::VERSION, true );
		$artwork = array( 'productPaths' => DisplayArtwork::for_current_site()->product_paths() );
		wp_add_inline_script( self::ARTWORK, 'window.hypertyrArtwork = ' . wp_json_encode( $artwork ) . ';', 'before' );
	}

	/**
	 * @param list<string> $extra_dependencies
	 */
	private static function bundle( string $entry, array $extra_dependencies = array() ): bool {
		$handle = 'hypertyr-' . $entry;
		if ( wp_script_is( $handle, 'enqueued' ) ) {
			return false;
		}
		$dir   = PluginInfo::dir();
		$url   = PluginInfo::url();
		$asset = require $dir . "assets/dist/{$entry}.asset.php";
		wp_enqueue_script( $handle, $url . "assets/dist/{$entry}.js", array_merge( $asset['dependencies'], $extra_dependencies ), $asset['version'], true );
		wp_set_script_translations( $handle, 'hypertyr', $dir . 'languages' );
		if ( is_readable( $dir . "assets/dist/{$entry}.css" ) ) {
			$styles = array_values( array_intersect( array( 'wp-components' ), $asset['dependencies'] ) );
			wp_enqueue_style( $handle, $url . "assets/dist/{$entry}.css", $styles, $asset['version'] );
		}
		return true;
	}
}
