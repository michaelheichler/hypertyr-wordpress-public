<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ImageFiles;

/**
 * @phpstan-type Binding array{path: string, served_path: string, file_hash: string, unlabelled_hash: string, served_hash: string}
 */
final class FileBinding {

	public const UNLABELLED_HASH = 'unlabelled_hash';

	public static function register(): void {
		add_filter( 'update_attached_file', array( self::class, 'on_file_replaced' ), 10, 2 );
		add_filter( 'wp_update_attachment_metadata', array( self::class, 'on_metadata_updated' ), 10, 2 );
	}

	public static function source( int $attachment_id ): string {
		[ $upload, $fallback ] = self::source_candidates( $attachment_id );
		return ImageFiles::prefer_upload( $attachment_id, $upload, $fallback );
	}

	// Native WordPress originals stay untouched on disk, so Check always reads the native file.
	/** @return array{0: string, 1: string} */
	private static function source_candidates( int $attachment_id ): array {
		return array( (string) wp_get_original_image_path( $attachment_id, true ), ImageFiles::attached( $attachment_id ) );
	}

	public static function hash( string $path ): string {
		return (string) hash_file( 'sha256', $path );
	}

	/** @return Binding */
	public static function capture( int $attachment_id ): array {
		$served      = ImageFiles::attached( $attachment_id );
		$served_hash = self::hash( $served );
		$path        = self::source( $attachment_id );
		return array(
			'path'                => $path,
			'served_path'         => $served,
			'file_hash'           => self::hash( $path ),
			self::UNLABELLED_HASH => self::unlabelled_hash( $attachment_id, $served ),
			'served_hash'         => $served_hash,
		);
	}

	/** @param Binding $binding */
	public static function unchanged( int $attachment_id, array $binding ): bool {
		AttachmentState::forget_cached_meta( $attachment_id );
		clearstatcache();
		try {
			return in_array( $binding['path'], self::source_candidates( $attachment_id ), true )
				&& ImageFiles::attached( $attachment_id ) === $binding['served_path']
				&& self::matches( $binding['path'], $binding['file_hash'] )
				&& self::matches( $binding['served_path'], $binding['served_hash'] );
		} catch ( LabelError ) {
			return false;
		}
	}

	/** @param Binding $binding */
	public static function unchanged_and_labelled( int $attachment_id, array $binding ): bool {
		if ( ! self::unchanged( $attachment_id, $binding ) ) {
			return false;
		}
		$label = AttachmentState::label_state( $attachment_id );
		return null === $label || hash_equals( $label->output_hash, $binding['served_hash'] );
	}

	public static function unlabelled_hash( int $attachment_id, string $served ): string {
		return AttachmentState::label_state( $attachment_id )?->backup->hash ?? self::hash( $served );
	}

	public static function on_file_replaced( string $file, int $attachment_id ): string {
		if ( ImageFiles::is_regenerating( $attachment_id ) ) {
			return $file;
		}
		self::unbind_if_changed( $attachment_id, static fn (): string => $file );
		return $file;
	}

	public static function on_metadata_updated( mixed $data, int $attachment_id ): mixed {
		if ( ! ImageFiles::is_regenerating( $attachment_id ) ) {
			self::unbind_if_changed( $attachment_id, static fn (): string => ImageFiles::attached( $attachment_id ) );
		}
		return $data;
	}

	private static function unbind_if_changed( int $attachment_id, \Closure $served_path ): void {
		$test = AttachmentState::test( $attachment_id );
		if ( empty( $test['file_hash'] ) || ! empty( $test['stale'] ) ) {
			return;
		}
		try {
			$bound = self::still_bound( $attachment_id, $test, $served_path() );
		} catch ( LabelError ) {
			$bound = false;
		}
		if ( $bound ) {
			return;
		}
		if ( ! AttachmentState::replace_test( $attachment_id, $test, array( 'stale' => true ) + $test ) ) {
			throw \Hypertyr\Label\AttachmentWrite::busy();
		}
	}

	/** @param array<int|string, mixed> $test */
	private static function still_bound( int $attachment_id, array $test, string $served ): bool {
		$file_hash = is_string( $test['file_hash'] ?? null ) ? $test['file_hash'] : '';
		if ( '' === $file_hash ) {
			return false;
		}
		$label = AttachmentState::label_state( $attachment_id );
		if ( null === $label ) {
			$unlabelled = is_string( $test[ self::UNLABELLED_HASH ] ?? null ) ? $test[ self::UNLABELLED_HASH ] : $file_hash;
			return self::matches( $served, $unlabelled );
		}
		$unscaled = (string) wp_get_original_image_path( $attachment_id, true );
		$kept     = self::matches( $unscaled, $file_hash ) || self::matches( $served, $file_hash );
		return $kept && self::matches( $served, $label->output_hash );
	}

	public static function served_is_labelled( int $attachment_id ): bool {
		$label = AttachmentState::label_state( $attachment_id );
		return null === $label || self::matches( ImageFiles::attached( $attachment_id ), $label->output_hash );
	}

	private static function matches( string $path, string $hash ): bool {
		return '' !== $path && is_file( $path ) && hash_equals( $hash, self::hash( $path ) );
	}
}
