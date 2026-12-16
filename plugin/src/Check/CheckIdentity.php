<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;

final class CheckIdentity {

	/**
	 * @return array<int|string, mixed>
	 */
	public static function displayed( int $id, string $expected ): array {
		AttachmentState::forget_cached_meta( $id );
		$check = AttachmentState::test( $id );
		if ( ( $check['id'] ?? '' ) !== $expected ) {
			throw self::replaced();
		}
		return $check;
	}

	public static function replaced(): LabelError {
		return new LabelError( 'result_replaced', __( 'A newer Check replaced this Result.', 'hypertyr' ) );
	}
}
