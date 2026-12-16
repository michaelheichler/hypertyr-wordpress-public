<?php

declare(strict_types=1);

namespace Hypertyr;

use Hypertyr\Connection\Connection;

final class Privacy {

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'suggest_policy_text' ) );
	}

	public static function suggest_policy_text(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'hypertyr', 'hypertyr' ), wp_kses_post( wpautop( self::notice() ) ) );
		}
	}

	public static function notice(): string {
		$account = Connection::effective_account();
		return implode(
			"\n\n",
			array_filter(
				array(
					__( 'WordPress stores manual image labels locally without a hypertyr account.', 'hypertyr' ),
					__( 'When an administrator connects a site, hypertyr receives its name, address, language, software versions and account information.', 'hypertyr' ),
					$account->can( 'tests' ) ? __( 'DETECT receives selected images, filenames and file types for analysis. Images can include location and camera data. WordPress and hypertyr store the Results.', 'hypertyr' ) : null,
					$account->can( 'download_protection' ) ? __( 'For download or training protection, WordPress sends the site ID, settings and coded image references to hypertyr. Each download with a source sends the size, credit status and a one-time request code. WordPress serves the file locally. These requests omit image files and visitor details.', 'hypertyr' ) : null,
					$account->can( 'protect' ) ? __( 'For advanced matching, hypertyr receives selected images and returns encrypted fingerprints. WordPress stores the fingerprints and sends them to hypertyr for comparison.', 'hypertyr' ) : null,
					$account->can( 'protect' ) ? __( 'If the administrator enables automatic fingerprinting, WordPress sends eligible new image uploads to hypertyr without another prompt. This setting does not scan existing images.', 'hypertyr' ) : null,
					__( 'Free hUp signing sends the site address, file hashes and declaration data to hypertyr. The site confirms each request over HTTPS. Withdrawal sends the declaration ID and site confirmation.', 'hypertyr' ),
					__( 'Signing for a connected site can send filenames and available provenance data. A signature does not prove that a claim is true.', 'hypertyr' ),
					$account->allows( 'watermark' ) ? __( 'MARK receives labeled download copies and rights information. The service records the site, mark identifier, hashes, date and origin details.', 'hypertyr' ) : null,
					__( 'Automatic services can transfer data without a new prompt. Usage statistics require separate permission. Review the site settings and the privacy policy at https://app.hypertyr.de/datenschutz.', 'hypertyr' ),
				)
			)
		);
	}
}
