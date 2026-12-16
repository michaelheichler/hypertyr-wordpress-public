<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingError extends \RuntimeException {

	public const TIER_NOT_ALLOWED        = 'tier_not_allowed';
	public const MATCHING_UNAVAILABLE    = 'matching_unavailable';
	public const MATCHING_QUOTA_EXCEEDED = 'matching_quota_exceeded';
	public const INVALID_FINGERPRINT     = 'invalid_fingerprint';
	public const OPERATION_CONFLICT      = 'operation_conflict';
	public const OPT_IN_REQUIRED         = 'opt_in_required';
	public const PREVIEW_REQUIRED        = 'preview_required';
	public const FINGERPRINT_REQUIRED    = 'fingerprint_required';
	public const PLAN_CHANGED            = 'plan_changed';
	public const BATCH_LIMIT_EXCEEDED    = 'batch_limit_exceeded';
	public const MATCHING_BUSY           = 'matching_busy';
	public const FILE_CHANGED            = 'file_changed';
	public const UNSUPPORTED_FORMAT      = 'unsupported_format';
	public const MISSING_FILE            = 'missing_file';
	public const NOT_CONNECTED           = 'not_connected';
	public const MISSING_SCOPE           = 'missing_scope';
	public const INVALID_KEY             = 'invalid_key';
	public const KEY_REVOKED             = 'key_revoked';
	public const RATE_LIMITED            = 'rate_limited';

	/**
	 * @param array<string, mixed> $details
	 */
	public function __construct(
		public readonly string $detail,
		string $message = '',
		public readonly int $status = 503,
		public readonly int $retry_after = 0,
		public readonly array $details = array()
	) {
		parent::__construct( '' !== $message ? $message : $detail, $status );
	}

	public function is_retryable(): bool {
		return in_array(
			$this->detail,
			array(
				self::MATCHING_UNAVAILABLE,
				self::MATCHING_QUOTA_EXCEEDED,
				self::RATE_LIMITED,
			),
			true
		);
	}

	public function is_auth_failure(): bool {
		return in_array( $this->detail, array( self::INVALID_KEY, self::KEY_REVOKED ), true );
	}

	public function http_status(): int {
		return match ( $this->detail ) {
			self::OPT_IN_REQUIRED, self::PREVIEW_REQUIRED, self::INVALID_FINGERPRINT => 400,
			self::TIER_NOT_ALLOWED, self::MISSING_SCOPE => 403,
			self::NOT_CONNECTED, self::INVALID_KEY, self::KEY_REVOKED, self::FINGERPRINT_REQUIRED, self::OPERATION_CONFLICT, self::PLAN_CHANGED, self::FILE_CHANGED => 409,
			self::UNSUPPORTED_FORMAT, self::MISSING_FILE, self::BATCH_LIMIT_EXCEEDED => 422,
			self::MATCHING_BUSY => 423,
			self::MATCHING_QUOTA_EXCEEDED, self::RATE_LIMITED => 429,
			self::MATCHING_UNAVAILABLE => 503,
			default => $this->status >= 400 && $this->status <= 599 ? $this->status : 503,
		};
	}

	public function user_message(): string {
		return match ( $this->detail ) {
			self::TIER_NOT_ALLOWED => __( 'Duplicate matching requires a paid hypertyr PROTECT subscription.', 'hypertyr' ),
			self::MATCHING_UNAVAILABLE => __( 'The hypertyr matching service is unavailable right now. The check can be tried again later.', 'hypertyr' ),
			self::MATCHING_QUOTA_EXCEEDED => __( 'The matching quota for the current period is used up.', 'hypertyr' ),
			self::INVALID_FINGERPRINT => __( 'A stored image fingerprint is no longer valid for this site. Selected images need a fresh fingerprint.', 'hypertyr' ),
			self::OPERATION_CONFLICT => __( 'The matching request conflicted with an earlier operation identifier. The request can be started again.', 'hypertyr' ),
			self::OPT_IN_REQUIRED => __( 'Explicit confirmation is required before uploading an image or spending matching quota.', 'hypertyr' ),
			self::PREVIEW_REQUIRED, self::PLAN_CHANGED => __( 'Please refresh the preview before sending.', 'hypertyr' ),
			self::FINGERPRINT_REQUIRED => __( 'This image has no valid local fingerprint yet and was not uploaded.', 'hypertyr' ),
			self::BATCH_LIMIT_EXCEEDED => __( 'The selected comparison exceeds the safe batch limit. Choose fewer candidates.', 'hypertyr' ),
			self::MATCHING_BUSY => __( 'Another matching operation is already running for this image. The request can be retried when it finishes.', 'hypertyr' ),
			self::FILE_CHANGED => __( 'The image file changed during matching, so the result was discarded.', 'hypertyr' ),
			self::UNSUPPORTED_FORMAT => __( 'Duplicate matching supports JPEG, PNG and WebP images.', 'hypertyr' ),
			self::MISSING_FILE => __( 'The image file is missing or unreadable on the server.', 'hypertyr' ),
			self::NOT_CONNECTED => __( 'This site is not connected to hypertyr yet.', 'hypertyr' ),
			self::MISSING_SCOPE => __( 'The site key lacks the matching permission. Reconnect this site to grant the required scope.', 'hypertyr' ),
			self::INVALID_KEY, self::KEY_REVOKED => __( 'The hypertyr service no longer accepts this site key, so the site needs a new connection.', 'hypertyr' ),
			self::RATE_LIMITED => $this->rate_limit_message(),
			default => '' !== $this->getMessage() ? $this->getMessage() : __( 'The hypertyr matching request failed.', 'hypertyr' ),
		};
	}

	public function to_wp_error(): \WP_Error {
		$data = array(
			'status'      => $this->http_status(),
			'retry_after' => max( 0, $this->retry_after ),
		);
		if ( array() !== $this->details ) {
			$data['details'] = $this->details;
		}
		return new \WP_Error( 'hypertyr_' . $this->detail, $this->user_message(), $data );
	}

	public static function quota_exceeded( MatchingQuota $quota, int $estimated_cost ): self {
		return new self(
			self::MATCHING_QUOTA_EXCEEDED,
			'',
			429,
			0,
			array(
				'quota'          => $quota->to_array(),
				'estimated_cost' => $estimated_cost,
			)
		);
	}

	private function rate_limit_message(): string {
		$seconds = max( 1, $this->retry_after );
		return sprintf(
			/* translators: because plural forms vary, %d holds the wait in seconds */
			_n(
				'The hypertyr matching service asks for a pause. A new attempt is possible in %d second.',
				'The hypertyr matching service asks for a pause. A new attempt is possible in %d seconds.',
				$seconds,
				'hypertyr'
			),
			$seconds
		);
	}
}
