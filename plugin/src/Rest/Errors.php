<?php

declare(strict_types=1);

namespace Hypertyr\Rest;

use Hypertyr\Api\ApiError;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;

final class Errors {

	public static function respond( callable $action ): \WP_REST_Response|\WP_Error {
		try {
			return rest_ensure_response( $action() );
		} catch ( CopyChanged ) {
			return new \WP_Error( 'hypertyr_label_changed', __( 'This image changed before the Label could be applied.', 'hypertyr' ), array( 'status' => 422 ) );
		} catch ( LabelError $error ) {
			return new \WP_Error(
				'hypertyr_' . $error->reason,
				$error->getMessage(),
				array(
					'status'  => match ( $error->reason ) {
						AttachmentWrite::BUSY => 423,
						'conflict', 'mislabel', 'declared' => 409,
						default => 422,
					},
					'details' => $error->context,
				)
			);
		} catch ( ApiError $error ) {
			return new \WP_Error(
				'hypertyr_' . $error->detail,
				$error->user_message(),
				array(
					'status'      => self::status_for( $error ),
					'retry_after' => $error->retry_after,
				)
			);
		}
	}

	private static function status_for( ApiError $error ): int {
		return match ( true ) {
			ApiError::RATE_LIMITED === $error->detail => 429,
			ApiError::QUOTA === $error->detail => 402,
			ApiError::LABEL_REQUIRED === $error->detail, ApiError::CERT_CONFLICT === $error->detail => 409,
			$error->is_transient() => 503,
			$error->is_auth_failure(), ApiError::NOT_CONNECTED === $error->detail => 409,
			ApiError::MISSING_SCOPE === $error->detail, ApiError::PLAN_REQUIRED === $error->detail => 403,
			default => 422,
		};
	}
}
