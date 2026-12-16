<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

final class PhpSecurityNotice {

	public const RECOMMENDED  = '8.4.27+ / 8.5.12+';
	public const DISMISS_META = 'hypertyr_php_notice_dismissed_at';
	public const DISMISS_TTL  = 30 * 86400;
	public const AJAX_ACTION  = 'hypertyr_dismiss_php_notice';

	private const PATCHED_FLOORS = array(
		'8.2' => '8.2.35',
		'8.3' => '8.3.36',
		'8.4' => '8.4.27',
		'8.5' => '8.5.12',
	);

	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'network_admin_notices', array( self::class, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'dismiss' ) );
	}

	public static function is_vulnerable( string $version = PHP_VERSION ): bool {
		$clean = self::normalize( $version );
		if ( version_compare( $clean, '8.2.0', '<' ) ) {
			return true;
		}
		if ( ! preg_match( '/^(\d+\.\d+)\./', $clean, $match ) ) {
			return false;
		}
		$branch = $match[1];
		if ( ! isset( self::PATCHED_FLOORS[ $branch ] ) ) {
			return version_compare( $clean, '8.6.0', '<' );
		}
		return version_compare( $clean, self::PATCHED_FLOORS[ $branch ], '<' );
	}

	public static function is_eol( string $version = PHP_VERSION ): bool {
		$clean = self::normalize( $version );
		return version_compare( $clean, '8.3.0', '<' );
	}

	public static function should_warn( string $version = PHP_VERSION ): bool {
		return self::is_vulnerable( $version ) || self::is_eol( $version );
	}

	public static function message( string $version = PHP_VERSION ): ?string {
		if ( ! self::should_warn( $version ) ) {
			return null;
		}
		$clean = self::normalize( $version );
		if ( self::is_vulnerable( $clean ) ) {
			return sprintf(
				/* translators: locales reorder %1$s PHP and %2$s target because grammar differs */
				__( 'This site runs PHP %1$s, which is affected by critical security vulnerabilities (including the October 2026 PHP2Shell remote code execution flaw) or has reached end of life. Updating to PHP %2$s is strongly recommended.', 'hypertyr' ),
				$clean,
				self::RECOMMENDED
			);
		}
		return sprintf(
			/* translators: locales reorder %1$s PHP and %2$s target because grammar differs */
			__( 'This site runs PHP %1$s, which is reaching end of life. Updating to PHP %2$s is recommended.', 'hypertyr' ),
			$clean,
			self::RECOMMENDED
		);
	}

	public static function is_dismissed( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$raw          = get_user_meta( $user_id, self::DISMISS_META, true );
		$dismissed_at = is_int( $raw ) || is_numeric( $raw ) ? (int) $raw : 0;
		return $dismissed_at > 0 && ( time() - $dismissed_at ) < self::DISMISS_TTL;
	}

	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::AJAX_ACTION, 'nonce' );
		update_user_meta( get_current_user_id(), self::DISMISS_META, time() );
		wp_send_json_success();
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( self::is_dismissed( get_current_user_id() ) ) {
			return;
		}
		$text = self::message( PHP_VERSION );
		if ( null === $text ) {
			return;
		}
		$level = self::is_vulnerable( PHP_VERSION ) ? 'notice-error' : 'notice-warning';
		$nonce = wp_create_nonce( self::AJAX_ACTION );
		echo '<div class="notice ' . esc_attr( $level ) . ' is-dismissible hypertyr-php-notice" data-hypertyr-php-nonce="' . esc_attr( $nonce ) . '"><p><strong>hypertyr:</strong> ' . esc_html( $text ) . '</p></div>';
		echo '<script>(function(){var n=document.querySelector(".hypertyr-php-notice[data-hypertyr-php-nonce]");if(!n)return;n.addEventListener("click",function(e){if(!e.target.closest(".notice-dismiss"))return;var f=new FormData();f.append("action","' . esc_js( self::AJAX_ACTION ) . '");f.append("nonce",n.getAttribute("data-hypertyr-php-nonce")||"");if(window.ajaxurl&&window.fetch){window.fetch(window.ajaxurl,{method:"POST",credentials:"same-origin",body:f});}});})();</script>';
	}

	private static function normalize( string $version ): string {
		if ( preg_match( '/^(\d+\.\d+\.\d+)/', $version, $match ) ) {
			return $match[1];
		}
		return $version;
	}
}
