<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\LabelKind;
use Hypertyr\Media\AttachmentState;

// Run without login checks because local provenance inspection needs no API.
final class UploadInspection {

	public function __construct( private readonly InspectionService $inspection ) {}

	public static function create(): self {
		return new self( InspectionService::create() );
	}

	public static function wants( int $attachment_id ): bool {
		return AttachmentState::is_supported_image( $attachment_id )
			&& ! AttachmentState::provenance( $attachment_id )->is_known();
	}

	public function run( int $attachment_id ): bool {
		$path = self::source_path( $attachment_id );
		if ( '' === $path ) {
			return false;
		}
		$result = $this->inspection->inspect( $path, LabelKind::HumanGenerated );
		AttachmentState::save_provenance(
			$attachment_id,
			AttachmentState::provenance( $attachment_id )->with_inspection( LabelKind::HumanGenerated, $result, time() )
		);
		return true;
	}

	private static function source_path( int $attachment_id ): string {
		foreach ( array( wp_get_original_image_path( $attachment_id ), get_attached_file( $attachment_id, true ) ) as $path ) {
			if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
				return $path;
			}
		}
		return '';
	}
}
