<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Connection\Connection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Label\ImageIo;
use Hypertyr\Support\Crypto;

final class SiteHealth {

	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'debug_info' ) );
		add_filter( 'site_status_tests', array( self::class, 'status_tests' ) );
	}

	/**
	 * @param array<string, mixed> $info
	 * @return array<string, mixed>
	 */
	public static function debug_info( array $info ): array {
		$php_warn = PhpSecurityNotice::should_warn( PHP_VERSION );
		$sodium   = self::sodium_backend();
		$engine   = self::image_engine();
		$caches   = self::detect_caches();
		$pending  = Jobs::pending_total();
		$failures = count( StepFailures::recent( 50 ) );

		$info['hypertyr'] = array(
			'label'       => 'hypertyr',
			'description' => __( 'Diagnostic status for the hypertyr plugin. No keys, credentials, or personal data are included.', 'hypertyr' ),
			'fields'      => array(
				'plugin_version' => array(
					'label' => __( 'Plugin version', 'hypertyr' ),
					'value' => defined( 'HYPERTYR_VERSION' ) ? HYPERTYR_VERSION : 'unknown',
				),
				'php_runtime'    => array(
					'label' => __( 'PHP runtime', 'hypertyr' ),
					'value' => $php_warn
						/* translators: %s places PHP version because locales reorder suffix */
						? sprintf( __( '%s (update recommended)', 'hypertyr' ), PHP_VERSION )
						: PHP_VERSION,
				),
				'sodium'         => array(
					'label' => __( 'Cryptography backend', 'hypertyr' ),
					'value' => $sodium,
				),
				'image_engine'   => array(
					'label' => __( 'Image engine', 'hypertyr' ),
					'value' => $engine,
				),
				'connection'     => array(
					'label' => __( 'Connection state', 'hypertyr' ),
					'value' => Connection::state()->value,
				),
				'page_caches'    => array(
					'label' => __( 'Detected caching plugins', 'hypertyr' ),
					'value' => $caches ? implode( ', ', $caches ) : __( 'None detected', 'hypertyr' ),
				),
				'pending_jobs'   => array(
					'label' => __( 'Pending background jobs', 'hypertyr' ),
					'value' => (string) $pending,
				),
				'step_failures'  => array(
					'label' => __( 'Recent background failures', 'hypertyr' ),
					'value' => (string) $failures,
				),
			),
		);
		return $info;
	}

	/**
	 * @param array<string, array<string, mixed>> $tests
	 * @return array<string, array<string, mixed>>
	 */
	public static function status_tests( array $tests ): array {
		$tests['direct']['hypertyr_environment'] = array(
			'label' => __( 'hypertyr image & cryptography environment', 'hypertyr' ),
			'test'  => array( self::class, 'run_environment_test' ),
		);
		return $tests;
	}

	/**
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public static function run_environment_test(): array {
		$issues   = array();
		$sodium   = self::sodium_backend();
		$engine   = self::image_engine();
		$failures = count( StepFailures::recent( 50 ) );

		if ( 'unavailable' === $sodium ) {
			$issues[] = __( 'Neither the PHP sodium extension nor the WordPress sodium compatibility library is available.', 'hypertyr' );
		}
		if ( 'unavailable' === $engine ) {
			$issues[] = __( 'Neither Imagick nor GD is available for image processing.', 'hypertyr' );
		}
		if ( $failures > 0 ) {
			$issues[] = sprintf(
				/* translators: %d counts failed steps because plural forms vary */
				_n(
					'%d background image step failed and awaits review on the hypertyr Overview page.',
					'%d background image steps failed and await review on the hypertyr Overview page.',
					$failures,
					'hypertyr'
				),
				$failures
			);
		}

		if ( array() === $issues ) {
			return array(
				'label'       => __( 'hypertyr environment is ready', 'hypertyr' ),
				'status'      => 'good',
				'badge'       => array(
					'label' => 'hypertyr',
					'color' => 'green',
				),
				'description' => '<p>' . esc_html__( 'Image processing, cryptography, and background processing are available.', 'hypertyr' ) . '</p>',
				'actions'     => '',
				'test'        => 'hypertyr_environment',
			);
		}

		$list = '<ul>' . implode( '', array_map( static fn ( string $item ): string => '<li>' . esc_html( $item ) . '</li>', $issues ) ) . '</ul>';
		return array(
			'label'       => __( 'hypertyr detected environment items to review', 'hypertyr' ),
			'status'      => 'recommended',
			'badge'       => array(
				'label' => 'hypertyr',
				'color' => 'orange',
			),
			'description' => $list,
			'actions'     => '<p><a href="' . esc_url( SettingsPage::url() ) . '">' . esc_html__( 'Open hypertyr Overview', 'hypertyr' ) . '</a></p>',
			'test'        => 'hypertyr_environment',
		);
	}

	public static function sodium_backend(): string {
		if ( extension_loaded( 'sodium' ) && function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
			return 'ext-sodium';
		}
		if ( Crypto::ensure_sodium() ) {
			return 'sodium_compat';
		}
		return 'unavailable';
	}

	public static function image_engine(): string {
		if ( ImageIo::imagick_available() ) {
			return 'Imagick';
		}
		if ( extension_loaded( 'gd' ) && function_exists( 'imagecreatefromstring' ) ) {
			return 'GD';
		}
		return 'unavailable';
	}

	/**
	 * Detect active WordPress page-cache or image-optimizer plugins without leaking paths.
	 *
	 * @return array<int, string>
	 */
	public static function detect_caches(): array {
		$found = array();
		if ( defined( 'WP_ROCKET_VERSION' ) || function_exists( 'rocket_clean_post' ) ) {
			$found[] = 'WP Rocket';
		}
		if ( defined( 'LSCWP_V' ) ) {
			$found[] = 'LiteSpeed Cache';
		}
		if ( defined( 'W3TC' ) || function_exists( 'w3tc_flush_post' ) ) {
			$found[] = 'W3 Total Cache';
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			$found[] = 'WP Super Cache';
		}
		if ( defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ) {
			$found[] = 'Autoptimize';
		}
		return $found;
	}
}
