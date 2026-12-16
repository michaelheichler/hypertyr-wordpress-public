<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Brand\PaidArtwork;

final class DisplayImage {

	private const ACTION = 'hypertyr_display_image';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
	}

	public static function url( string $id ): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION );
		return add_query_arg( '_wpnonce', wp_create_nonce( self::ACTION ), $url ) . '&asset=' . $id;
	}

	public static function preview( string $id ): ?string {
		return PaidArtwork::bundled_image( $id ) ? DisplayArtwork::for_current_site()->bytes( $id ) : null;
	}

	public static function serve(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'upload_files' ) && ! current_user_can( 'manage_options' ) ) {
			status_header( 403 );
			exit;
		}
		$id    = isset( $_GET['asset'] ) && is_string( $_GET['asset'] ) ? sanitize_text_field( wp_unslash( $_GET['asset'] ) ) : '';
		$bytes = self::preview( $id );
		if ( null === $bytes ) {
			status_header( 404 );
			exit;
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Type: ' . ( DisplayArtwork::SAMPLE === $id ? 'image/jpeg' : 'image/svg+xml' ) );
		header( 'Content-Length: ' . strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Because HTML escaping corrupts the verified image bytes.
		exit;
	}
}
