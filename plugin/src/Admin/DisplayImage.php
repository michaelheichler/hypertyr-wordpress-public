<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Brand\PaidArtwork;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;

final class DisplayImage {

	private const ACTION = 'hypertyr_display_image';

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
	}

	public static function url( string $id ): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION );
		return add_query_arg( '_wpnonce', wp_create_nonce( self::ACTION ), $url ) . '&asset=' . $id;
	}

	/**
	 * Give the URL of the checked pill on one image.
	 * The nonce binds the attachment and the asset, so the URL opens no other artwork.
	 */
	public static function checked_url( int $attachment_id, string $id ): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION );
		return add_query_arg(
			array(
				'_wpnonce'   => wp_create_nonce( self::nonce_action( $attachment_id, $id ) ),
				'attachment' => $attachment_id,
			),
			$url
		) . '&asset=' . $id;
	}

	public static function preview( string $id ): ?string {
		return PaidArtwork::bundled_image( $id ) ? DisplayArtwork::for_current_site()->bytes( $id ) : null;
	}

	// Because the media list shows every pill on black, the chip and the route derive one slug from it.
	public static function list_placement( int $attachment_id ): ?Placement {
		$state = AttachmentState::label_state( $attachment_id );
		return null === $state ? null : Placement::from_array(
			array_merge(
				$state->placement,
				array(
					'kind'    => $state->kind->value,
					'variant' => 'black',
				)
			)
		);
	}

	/**
	 * Give the checked pill asset that the image itself carries.
	 * The image must have a completed Check that still matches its file.
	 */
	public static function checked_asset( int $attachment_id ): ?string {
		$test = AttachmentState::test( $attachment_id );
		if ( ! AttachmentState::is_labellable( $attachment_id ) || CheckStatus::Complete !== CheckStatus::of( $test ) || ! empty( $test['stale'] ) ) {
			return null;
		}
		$placement = self::list_placement( $attachment_id );
		return null !== $placement && $placement->is_checked() ? 'labels/svg/' . $placement->artwork_slug( get_locale() ) . '.svg' : null;
	}

	public static function serve(): void {
		$attachment_id = absint( self::query( 'attachment' ) );
		$id            = self::query( 'asset' );
		check_admin_referer( self::nonce_action( $attachment_id, $id ) );
		if ( ! current_user_can( 'upload_files' ) && ! current_user_can( 'manage_options' ) ) {
			status_header( 403 );
			exit;
		}
		$bytes = 0 === $attachment_id ? self::preview( $id ) : self::checked_bytes( $attachment_id, $id );
		if ( null === $bytes ) {
			status_header( 404 );
			exit;
		}
		self::send_headers( $id, strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Because HTML escaping corrupts the verified image bytes.
		exit;
	}

	private static function send_headers( string $id, int $length ): void {
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Type: ' . ( DisplayArtwork::SAMPLE === $id ? 'image/jpeg' : 'image/svg+xml' ) );
		header( 'Content-Length: ' . $length );
	}

	private static function checked_bytes( int $attachment_id, string $id ): ?string {
		if ( ! current_user_can( 'edit_post', $attachment_id ) || self::checked_asset( $attachment_id ) !== $id ) {
			return null;
		}
		return DisplayArtwork::for_current_site()->bytes( $id );
	}

	private static function nonce_action( int $attachment_id, string $id ): string {
		return 0 === $attachment_id ? self::ACTION : self::ACTION . '|' . $attachment_id . '|' . $id;
	}

	private static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Because the nonce action contains both values.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
