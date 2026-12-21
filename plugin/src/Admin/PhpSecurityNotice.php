<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Support\PluginInfo;

final class PhpSecurityNotice {

	public const RECOMMENDED_BRANCHES = array( '8.4', '8.5' );
	public const DISMISS_META         = 'hypertyr_php_notice_dismissed_at';
	public const DISMISS_TTL          = 30 * 86400;
	public const AJAX_ACTION          = 'hypertyr_dismiss_php_notice';

	private const SUPPORTED_FROM   = '8.3.0';
	private const VULNERABLE_BELOW = '8.2.0';

	// Source https://www.php.net/ChangeLog-8.php, because the releases of 2026-12-17 fix 15 CVEs.
	private const BUNDLED_FLOORS = array(
		'8.2' => '8.2.37',
		'8.3' => '8.3.38',
		'8.4' => '8.4.29',
		'8.5' => '8.5.14',
		'8.6' => '8.6.1',
	);

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'network_admin_notices', array( self::class, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'dismiss' ) );
	}

	/**
	 * Store the floors from the error report answer of hypertyr. A remote floor only raises a bundled floor.
	 *
	 * @param array<mixed> $floors Branch such as "8.4" mapped to the lowest patched release such as "8.4.29".
	 */
	public static function accept_remote_floors( array $floors ): void {
		PhpFloorStore::save( $floors );
	}

	/**
	 * @return array<string, string>
	 */
	public static function floors(): array {
		$floors = self::BUNDLED_FLOORS;
		$next   = self::next_branch();
		foreach ( PhpFloorStore::load() as $branch => $remote ) {
			if ( isset( $floors[ $branch ] ) ? version_compare( $remote, $floors[ $branch ], '>' ) : $branch === $next ) {
				$floors[ $branch ] = $remote;
			}
		}
		uksort( $floors, static fn ( string $left, string $right ): int => version_compare( $left, $right ) );
		return $floors;
	}

	private static function next_branch(): string {
		$parts = array_map( 'intval', explode( '.', (string) array_key_last( self::BUNDLED_FLOORS ) ) );
		return $parts[0] . '.' . ( $parts[1] + 1 );
	}

	public static function recommended(): string {
		$floors  = self::floors();
		$targets = array();
		foreach ( self::RECOMMENDED_BRANCHES as $branch ) {
			$targets[] = $floors[ $branch ] . '+';
		}
		return implode( ' / ', $targets );
	}

	public static function is_vulnerable( string $version = PHP_VERSION ): bool {
		$clean = self::normalize( $version );
		if ( version_compare( $clean, self::VULNERABLE_BELOW, '<' ) ) {
			return true;
		}
		if ( ! preg_match( '/^(\d+\.\d+)\./', $clean, $match ) ) {
			return false;
		}
		$floors = self::floors();
		$branch = $match[1];
		if ( isset( $floors[ $branch ] ) ) {
			return version_compare( $clean, $floors[ $branch ], '<' );
		}
		$newest = (string) array_key_last( $floors );
		return version_compare( $branch, $newest, '<' );
	}

	public static function is_eol( string $version = PHP_VERSION ): bool {
		$clean = self::normalize( $version );
		return version_compare( $clean, self::SUPPORTED_FROM, '<' );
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
				self::recommended()
			);
		}
		return sprintf(
			/* translators: locales reorder %1$s PHP and %2$s target because grammar differs */
			__( 'This site runs PHP %1$s, which is reaching end of life. Updating to PHP %2$s is recommended.', 'hypertyr' ),
			$clean,
			self::recommended()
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

	private static function visible(): bool {
		return current_user_can( 'manage_options' ) && ! self::is_dismissed( get_current_user_id() ) && self::should_warn();
	}

	public static function enqueue(): void {
		if ( ! is_user_admin() && self::visible() ) {
			wp_enqueue_script( 'hypertyr-php-security-notice', PluginInfo::url() . 'assets/admin/php-security-notice.js', array(), PluginInfo::VERSION, true );
		}
	}

	public static function render(): void {
		$text = self::visible() ? self::message( PHP_VERSION ) : null;
		if ( null === $text ) {
			return;
		}
		$level = self::is_vulnerable( PHP_VERSION ) ? 'notice-error' : 'notice-warning';
		$nonce = wp_create_nonce( self::AJAX_ACTION );
		echo '<div class="notice ' . esc_attr( $level ) . ' is-dismissible hypertyr-php-notice" data-hypertyr-php-action="' . esc_attr( self::AJAX_ACTION ) . '" data-hypertyr-php-nonce="' . esc_attr( $nonce ) . '"><p><strong>hypertyr:</strong> ' . esc_html( $text ) . '</p></div>';
	}

	private static function normalize( string $version ): string {
		if ( preg_match( '/^(\d+\.\d+\.\d+)/', $version, $match ) ) {
			return $match[1];
		}
		return $version;
	}
}
