<?php

declare(strict_types=1);

namespace Hypertyr\Api;

use Hypertyr\ErrorReports\HttpFailure;

final class ApiError extends \RuntimeException {

	public const UNREACHABLE    = 'unreachable';
	public const BLOCKED        = 'blocked_request';
	public const INTAKE_WAIT    = 'intake_unavailable';
	public const INVALID_KEY    = 'invalid_key';
	public const KEY_REVOKED    = 'key_revoked';
	public const MISSING_SCOPE  = 'missing_scope';
	public const QUOTA          = 'monthly_upload_quota_exceeded';
	public const RATE_LIMITED   = 'rate_limited';
	public const SERVER         = 'server_error';
	public const NOT_CONNECTED  = 'not_connected';
	public const LABEL_REQUIRED = 'label_required';
	public const SUBSCRIPTION   = 'subscription_inactive';
	public const CERT_CONFLICT  = 'certificate_conflict';
	public const CERT_PENDING   = 'certificate_pending';
	public const NO_TESTS       = 'no_tests';
	public const TIER           = 'tier_not_allowed';
	public const PLAN_REQUIRED  = 'plan_required';

	public function __construct(
		public readonly string $detail,
		string $message = '',
		public readonly int $status = 0,
		public readonly int $retry_after = 0
	) {
		parent::__construct( '' !== $message ? $message : $detail, $status );
	}

	public static function from_transport( \WP_Error $error ): self {
		$blocked = 'blocked_request' === HttpFailure::transport_fields( $error )['class'];
		return new self( $blocked ? self::BLOCKED : self::UNREACHABLE, $error->get_error_message() );
	}

	public function is_auth_failure(): bool {
		return in_array( $this->detail, array( self::INVALID_KEY, self::KEY_REVOKED ), true );
	}

	public function is_held_operation(): bool {
		return 409 === $this->status && 'operation_in_progress' === $this->detail;
	}

	// Reuse the operation ID because a new check could charge twice.
	public function asks_to_wait(): bool {
		return $this->is_held_operation()
			|| in_array( $this->status, array( 408, 429 ), true )
			|| $this->status >= 500
			|| ( 0 === $this->status && in_array( $this->detail, array( self::UNREACHABLE, self::SERVER ), true ) );
	}

	public function is_transient(): bool {
		if ( 409 === $this->status ) {
			return $this->is_held_operation();
		}
		return in_array( $this->detail, array( self::UNREACHABLE, self::BLOCKED, self::INTAKE_WAIT, self::RATE_LIMITED, self::SERVER ), true );
	}

	public function user_message(): string {
		return match ( $this->detail ) {
			self::INVALID_KEY, self::KEY_REVOKED => __( 'The hypertyr service no longer accepts this site key, so the site needs a new connection.', 'hypertyr' ),
			self::MISSING_SCOPE => __( 'The site key lacks the permission for this action. A new connection that grants every requested permission adds it.', 'hypertyr' ),
			self::QUOTA => __( 'The quota for this period is used up.', 'hypertyr' ),
			self::RATE_LIMITED => $this->rate_limit_message(),
			self::SUBSCRIPTION => __( 'This plan does not include image checks. You can request checks from hypertyr.', 'hypertyr' ),
			self::NOT_CONNECTED => __( 'This site is not connected to hypertyr yet.', 'hypertyr' ),
			self::CERT_PENDING => __( 'CERT by hypertyr is still issuing this Certificate, which follows on its own.', 'hypertyr' ),
			self::CERT_CONFLICT => __( 'The Certificate already names another Chosen Label and stays unchanged.', 'hypertyr' ),
			self::NO_TESTS => __( 'None of these images has a Check yet.', 'hypertyr' ),
			self::PLAN_REQUIRED => __( 'This account has no subscription or beta access. Labels work without signing in.', 'hypertyr' ),
			self::BLOCKED => __( 'WordPress blocks connections from this site to hypertyr. The HTTP settings in wp-config.php need to allow app.hypertyr.de.', 'hypertyr' ),
			self::UNREACHABLE, self::INTAKE_WAIT, self::SERVER => __( 'The hypertyr service is unreachable right now. A new attempt is possible in a moment.', 'hypertyr' ),
			default => '' !== $this->getMessage() ? $this->getMessage() : __( 'The hypertyr service rejected the request.', 'hypertyr' ),
		};
	}

	private function rate_limit_message(): string {
		$seconds = max( 1, $this->retry_after );
		return sprintf(
			/* translators:because plural forms vary, %d holds the wait in seconds */
			_n(
				'The hypertyr service asks for a pause. A new attempt is possible in %d second.',
				'The hypertyr service asks for a pause. A new attempt is possible in %d seconds.',
				$seconds,
				'hypertyr'
			),
			$seconds
		);
	}
}
