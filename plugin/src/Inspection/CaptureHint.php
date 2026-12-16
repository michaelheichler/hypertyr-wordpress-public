<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\LabelKind;
use Hypertyr\Media\AttachmentState;

final class CaptureHint {

	public const META = '_hypertyr_capture';

	private function __construct( private readonly CaptureMetadata $metadata ) {}

	public static function register(): void {
		add_action( 'add_attachment', array( self::class, 'remember' ) );
	}

	// Because a Label rewrites the served file, the hint comes from the upload.
	public static function remember( int $attachment_id ): void {
		if ( AttachmentState::is_supported_image( $attachment_id ) ) {
			self::read( $attachment_id );
		}
	}

	// Because AI provenance outranks what a camera or editor wrote.
	public static function for_image( int $attachment_id, Provenance $provenance ): ?self {
		if ( $provenance->has_ai_signal() || ! AttachmentState::is_supported_image( $attachment_id ) ) {
			return null;
		}
		$stored = get_post_meta( $attachment_id, self::META, true );
		$hint   = new self( is_array( $stored ) ? CaptureMetadata::from_array( $stored ) : self::read( $attachment_id ) );
		return null === $hint->kind() ? null : $hint;
	}

	public static function suggested( int $attachment_id, Provenance $provenance ): ?LabelKind {
		return $provenance->suggested_kind() ?? self::for_image( $attachment_id, $provenance )?->kind();
	}

	public function kind(): ?LabelKind {
		return '' !== $this->metadata->editor || '' !== $this->metadata->camera ? LabelKind::HumanGenerated : null;
	}

	/**
	 * @return array{type: 'editor'|'camera', text: string}
	 */
	public function to_view(): array {
		$editor = '' !== $this->metadata->editor;
		return array(
			'type' => $editor ? 'editor' : 'camera',
			'text' => $editor ? $this->metadata->editor : $this->metadata->camera,
		);
	}

	private static function read( int $attachment_id ): CaptureMetadata {
		$metadata = CaptureMetadata::read_file( self::source( $attachment_id ) );
		update_post_meta( $attachment_id, self::META, $metadata->to_array() );
		return $metadata;
	}

	private static function source( int $attachment_id ): string {
		foreach ( array( wp_get_original_image_path( $attachment_id ), get_attached_file( $attachment_id, true ) ) as $path ) {
			if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}
}
