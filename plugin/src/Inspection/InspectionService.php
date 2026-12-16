<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Label\LabelKind;

// Inspect files locally because free sites must never send image bytes.
final class InspectionService {

	public static function create(): self {
		return new self();
	}

	public function inspect( string $path, LabelKind $kind ): Inspection {
		$signals = C2paReader::inspect_file( $path );
		if ( ! $kind->is_human() ) {
			return Inspection::allowed( $signals );
		}
		if ( empty( $signals['ai_detected'] ) ) {
			return Inspection::allowed( $signals );
		}
		$generator = (string) ( $signals['c2pa']['generator'] ?? '' );
		$message   = '' !== $generator
			? sprintf(
				/* translators:because generator names vary, %s holds the C2PA claim generator name */
				__( 'The image metadata from %s declares an AI source, so an AI Label is recommended.', 'hypertyr' ),
				$generator
			)
			: __( 'The image metadata declares an AI source, so an AI Label is recommended.', 'hypertyr' );

		return Inspection::blocked(
			array(
				array(
					'code'    => ! empty( $signals['c2pa']['ai_actions'] ) ? 'c2pa_ai_action' : 'iptc_ai_source_type',
					'message' => $message,
				),
			),
			$signals
		);
	}
}
