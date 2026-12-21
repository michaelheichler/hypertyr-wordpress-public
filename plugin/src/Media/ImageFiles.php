<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\Multipart;
use Hypertyr\Label\LabelError;
use Hypertyr\Support\ImageWorkspace;
use Hypertyr\Support\LocalFiles;

final class ImageFiles {

	private const EDIT_BACKUP_META = '_wp_attachment_backup_sizes';
	private const MAX_UPLOAD_BYTES = 50 * MB_IN_BYTES;
	private const MEMORY_COPIES    = 4;

	private static ?int $regenerating = null;

	public static function attached( int $attachment_id ): string {
		$file = (string) get_attached_file( $attachment_id, true );
		if ( '' === $file || ! is_file( $file ) ) {
			throw new LabelError( 'missing_file', esc_html__( 'The image file is missing on the server.', 'hypertyr' ) );
		}
		return $file;
	}

	public static function unscaled_original( int $attachment_id ): string {
		$attached = self::attached( $attachment_id );
		if ( get_post_meta( $attachment_id, self::EDIT_BACKUP_META, true ) ) {
			return $attached;
		}
		$unscaled = function_exists( 'wp_get_original_image_path' )
			? wp_get_original_image_path( $attachment_id, true )
			: false;
		if (
			is_string( $unscaled )
			&& '' !== $unscaled
			&& $unscaled !== $attached
			&& is_file( $unscaled )
			&& is_readable( $unscaled )
			&& in_array( wp_get_image_mime( $unscaled ), AttachmentState::MIMES, true )
		) {
			return $unscaled;
		}
		return $attached;
	}

	// Because re-encoding removes the traces a Check and an Inspection read.
	public static function prefer_upload( int $attachment_id, string $upload, string $fallback ): string {
		$usable = is_file( $upload )
			&& filesize( $upload ) <= self::upload_limit()
			&& in_array( wp_get_image_mime( $upload ), AttachmentState::MIMES, true )
			&& ! get_post_meta( $attachment_id, self::EDIT_BACKUP_META, true );
		return $usable ? $upload : $fallback;
	}

	// Because the form holds copies in memory and a fatal cannot be caught.
	private static function upload_limit(): int {
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $memory > 0 ? (int) min( self::MAX_UPLOAD_BYTES, ( $memory - memory_get_usage( true ) ) / self::MEMORY_COPIES ) : self::MAX_UPLOAD_BYTES;
	}

	public static function form( string $path ): Multipart {
		$contents = LocalFiles::read( $path );
		if ( false === $contents ) {
			throw new LabelError( 'unreadable', esc_html__( 'The image file could not be read.', 'hypertyr' ) );
		}
		return ( new Multipart() )->file( basename( $path ), $contents, (string) wp_get_image_mime( $path ) );
	}

	public static function snapshot_original( int $attachment_id ): OriginalBackup {
		$file     = self::attached( $attachment_id );
		$hash     = (string) hash_file( 'sha256', $file );
		$unscaled = wp_get_original_image_path( $attachment_id, true );
		$source   = is_string( $unscaled ) && $unscaled !== $file && is_file( $unscaled ) ? basename( $unscaled ) : '';
		return new OriginalBackup( basename( $file ), $hash, $source );
	}

	public static function temp_for( string $file ): string {
		return ImageWorkspace::path( $file ) ?? throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
	}

	public static function swap( string $temp, string $file ): void {
		if ( ! LocalFiles::replace( $temp, $file ) ) {
			throw new LabelError( 'write_failed', esc_html__( 'The image file could not be replaced. Nothing changed.', 'hypertyr' ) );
		}
	}

	public static function is_regenerating( int $attachment_id ): bool {
		return $attachment_id === self::$regenerating;
	}

	/**
	 * @return array{0: \WP_Image_Editor, 1: bool}
	 */
	public static function oriented_editor( string $source ): array {
		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			throw new LabelError( 'unreadable', esc_html__( 'WordPress cannot read this image.', 'hypertyr' ) );
		}
		$rotated = $editor->maybe_exif_rotate();
		if ( is_wp_error( $rotated ) ) {
			throw new LabelError( 'unreadable', esc_html__( 'WordPress cannot read this image.', 'hypertyr' ) );
		}
		return array( $editor, $rotated );
	}

	/**
	 * @return array{path: string, file: string, width: int, height: int, mime-type: string, filesize: int}
	 */
	public static function save_editor( \WP_Image_Editor $editor, string $path ): array {
		$saved = $editor->save( $path );
		if ( is_wp_error( $saved ) ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
			throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
		}
		return $saved;
	}

	/**
	 * @param array<string, ?string>                   $downloads
	 * @param callable(array<int|string, mixed>): mixed $publish
	 */
	public static function commit_metadata( int $id, array $downloads, callable $publish ): string {
		$prior_regenerating = self::$regenerating;
		self::$regenerating = $id;
		try {
			$previous = array_filter( DownloadRendition::paths( $id ) );
			$version  = wp_generate_uuid4();
			$raw_meta = wp_get_attachment_metadata( $id, true );
			$meta     = is_array( $raw_meta ) ? $raw_meta : array();
			$override = $publish( array_merge( $meta, $downloads, array( RenderVersion::VERSION => $version ) ) );
			if ( is_string( $override ) ) {
				return $override;
			}
			self::retire_downloads( $id, $previous );
			return $version;
		} finally {
			self::$regenerating = $prior_regenerating;
		}
	}

	/**
	 * @param array<string, string> $previous
	 */
	private static function retire_downloads( int $id, array $previous ): void {
		AttachmentState::forget_cached_meta( $id );
		$current = array_filter( DownloadRendition::paths( $id ) );
		foreach ( array_diff( $previous, $current ) as $stale ) {
			if ( is_file( $stale ) ) {
				wp_delete_file( $stale );
			}
		}
		if ( array() === $current ) {
			DownloadRendition::delete_copies( $id );
		}
	}
}
