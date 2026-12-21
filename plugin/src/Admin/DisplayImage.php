<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Brand\PaidArtwork;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Protect\PrivateCopies;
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
	 * Give the URL of a reduced, rendered image preview.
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
	 * Identify the label already rendered on this image.
	 * The image must have a completed Check that still matches its file.
	 */
	public static function checked_asset( int $attachment_id ): ?string {
		$test = AttachmentState::test( $attachment_id );
		if ( ! AttachmentState::is_labellable( $attachment_id ) || CheckStatus::Complete !== CheckStatus::of( $test ) || ! empty( $test['stale'] ) ) {
			return null;
		}
		if ( isset( $test['withdrawal'] ) || null === Certificates::active_id( $attachment_id ) || ! Certificates::label_matches( $attachment_id ) ) {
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
		self::send_headers( $attachment_id > 0 ? DisplayArtwork::SAMPLE : $id, strlen( $bytes ) );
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
		$path = self::preview_path( $attachment_id );
		if ( null === $path ) {
			return null;
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$size = $editor->get_size();
		if ( ! is_array( $size ) || empty( $size['width'] ) || empty( $size['height'] ) ) {
			return null;
		}
		if ( ( $size['width'] > 320 || $size['height'] > 240 ) && is_wp_error( $editor->resize( 320, 240 ) ) ) {
			return null;
		}
		// Encode only the flattened rendition, never an asset from the signed package.
		ob_start();
		try {
			$sent = $editor->stream( 'image/jpeg' );
			$jpeg = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		return ! is_wp_error( $sent ) && is_string( $jpeg ) && str_starts_with( $jpeg, "\xff\xd8\xff" ) ? $jpeg : null;
	}

	public static function preview_path( int $attachment_id ): ?string {
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			return null;
		}
		$paths = DownloadRendition::paths( $attachment_id );
		foreach ( array(
			DownloadRendition::SMALL => 'small',
			DownloadRendition::FILE  => 'big',
		) as $key => $size ) {
			$path = $paths[ $key ] ?? null;
			if ( null === $path || is_link( $path ) || ! is_file( $path ) || ! is_readable( $path ) ) {
				continue;
			}
			if ( PrivateCopies::private_name( basename( $path ) ) ) {
				if ( PrivateCopies::eligible( $attachment_id, $path, $size ) ) {
					return $path;
				}
				continue;
			}
			$file = get_attached_file( $attachment_id, true );
			if ( is_string( $file ) && str_starts_with( $path, dirname( $file ) . '/' . pathinfo( $file, PATHINFO_FILENAME ) . '-hypertyr-' . $size . '-' )
				&& 1 === preg_match( '/-[a-f0-9-]{36}\.(?:jpe?g|png|webp)\z/i', $path ) ) {
				return $path;
			}
		}
		return null;
	}

	private static function nonce_action( int $attachment_id, string $id ): string {
		return 0 === $attachment_id ? self::ACTION : self::ACTION . '|' . $attachment_id . '|' . $id;
	}

	private static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Because the nonce action contains both values.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
