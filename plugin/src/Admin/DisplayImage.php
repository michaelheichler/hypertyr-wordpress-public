<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Brand\PaidArtwork;
use Hypertyr\Check\Certificates;
use Hypertyr\Label\ImageIo;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\Placement;
use Hypertyr\Label\RasterArtwork;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\PluginInfo;

final class DisplayImage {

	private const ACTION       = 'hypertyr_display_image';
	public const CHIP_HEIGHT   = 24;
	private const BADGE_HEIGHT = 2 * self::CHIP_HEIGHT;

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
	}

	public static function url( string $id ): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION );
		return add_query_arg( '_wpnonce', wp_create_nonce( self::ACTION ), $url ) . '&asset=' . $id;
	}

	/**
	 * Give the URL of the small certification badge for this attachment.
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
		if ( ! AttachmentState::is_labellable( $attachment_id ) ) {
			return null;
		}
		$placement = self::list_placement( $attachment_id );
		if ( null === $placement || null === Certificates::badge_tier( $attachment_id, $placement ) ) {
			return null;
		}
		return 'labels/svg/' . $placement->artwork_slug( get_locale() ) . '.svg';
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
		$type = $attachment_id > 0 ? 'image/png' : ( DisplayArtwork::SAMPLE === $id ? 'image/jpeg' : 'image/svg+xml' );
		self::send_headers( $type, strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Because HTML escaping corrupts the verified image bytes.
		exit;
	}

	private static function send_headers( string $type, int $length ): void {
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . $length );
	}

	private static function checked_bytes( int $attachment_id, string $id ): ?string {
		if ( ! current_user_can( 'edit_post', $attachment_id ) || self::checked_asset( $attachment_id ) !== $id ) {
			return null;
		}
		$source = self::badge_source( $id );
		if ( null === $source ) {
			return null;
		}
		// Re-encode just the small badge. The verified original stays on the server.
		if ( ! function_exists( 'imagecreatefrompng' ) ) {
			try {
				$badge = new \Imagick();
				if ( ImageIo::is_png_blob( $source ) ) {
					$badge->readImageBlob( $source );
				} else {
					$badge->readImage( $source );
				}
				if ( ! $badge->thumbnailImage( 0, self::BADGE_HEIGHT ) || self::BADGE_HEIGHT !== $badge->getImageHeight() || ! $badge->stripImage() ) {
					return null;
				}
				$png = $badge->getImageBlob();
				return ImageIo::is_png_blob( $png ) ? $png : null;
			} catch ( \ImagickException ) {
				return null;
			}
		}
		$badge = ImageIo::read_png( $source );
		if ( false === $badge ) {
			return null;
		}
		$width = max( 1, (int) round( imagesx( $badge ) * self::BADGE_HEIGHT / imagesy( $badge ) ) );
		$small = imagecreatetruecolor( $width, self::BADGE_HEIGHT );
		if ( false === $small ) {
			return null;
		}
		imagealphablending( $small, false );
		imagesavealpha( $small, true );
		imagecopyresampled( $small, $badge, 0, 0, 0, 0, $width, self::BADGE_HEIGHT, imagesx( $badge ), imagesy( $badge ) );
		ob_start();
		try {
			$png = imagepng( $small ) ? ob_get_contents() : false;
		} finally {
			ob_end_clean();
		}
		return is_string( $png ) && ImageIo::is_png_blob( $png ) ? $png : null;
	}

	public static function can_preview( int $attachment_id, string $id ): bool {
		return current_user_can( 'edit_post', $attachment_id ) && null !== self::badge_source( $id );
	}

	private static function badge_source( string $id ): ?string {
		if ( ! function_exists( 'imagecreatefrompng' ) && ! ImageIo::imagick_available() ) {
			return null;
		}
		try {
			$artwork = new RasterArtwork( dirname( PluginInfo::file() ) . '/assets/labels/raster', new ImageIo() );
			return $artwork->path( basename( $id, '.svg' ), self::BADGE_HEIGHT );
		} catch ( LabelError ) {
			return null;
		}
	}

	private static function nonce_action( int $attachment_id, string $id ): string {
		return 0 === $attachment_id ? self::ACTION : self::ACTION . '|' . $attachment_id . '|' . $id;
	}

	private static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Because the nonce action contains both values.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}
}
