<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Analytics\Analytics;
use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\ResultLabels;
use Hypertyr\Label\VerifiedPills;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\Settings;

final class CheckService {

	public const CERTIFIED        = 'hypertyr_verdict_certified';
	public const CERTIFY_ATTEMPTS = 5;
	public const POLL_GIVE_UP     = 3600;
	private const POLL_THROTTLE   = 5;

	public function __construct( private readonly Client $client ) {}

	public static function create(): self {
		return new self( Connection::client() );
	}

	public static function capability(): string {
		return (string) apply_filters( 'hypertyr_test_capability', Settings::test_capability() );
	}

	/** @return array<string, string|int|float|bool|null> */
	public function quota(): array {
		// Throttle requests only because a separate account refresh can change the balance.
		if ( false !== get_transient( 'hypertyr_quota' ) && Connection::is_usable() ) {
			return Connection::account()->quota->to_array();
		}
		$quota = Connection::refresh()->quota->to_array();
		set_transient( 'hypertyr_quota', 1, MINUTE_IN_SECONDS );
		return $quota;
	}

	/** @return array<int|string, mixed> */
	public function refresh_if_due( int $attachment_id ): array {
		$test = AttachmentState::test( $attachment_id );
		$key  = 'hypertyr_polled_' . $attachment_id;
		if ( get_transient( $key ) ) {
			return $test;
		}
		set_transient( $key, 1, self::POLL_THROTTLE );
		try {
			return CheckStatus::of( $test )?->is_pending() ? $this->poll( $attachment_id ) : $this->certify_finished( $attachment_id, $test );
		} catch ( LabelError $error ) {
			return self::defer_busy_read( $attachment_id, $error );
		}
	}

	/** @return array<int|string, mixed> */
	private static function defer_busy_read( int $id, LabelError $error ): array {
		if ( \Hypertyr\Label\AttachmentWrite::BUSY !== $error->reason ) {
			throw $error;
		}
		AttachmentState::forget_cached_meta( $id );
		return self::pending_after_poll( $id );
	}

	/** @return array<int|string, mixed> */
	public function start( int $attachment_id ): array {
		self::guard( $attachment_id );
		if ( null === AttachmentState::label_state( $attachment_id ) ) {
			throw new ApiError( esc_html( ApiError::LABEL_REQUIRED ), esc_html__( 'Label the image before running a check.', 'hypertyr' ) );
		}
		return $this->submit( $attachment_id );
	}

	/** @return array<int|string, mixed> */
	public function start_for_hypertyr_label( int $attachment_id ): array {
		self::guard( $attachment_id );
		return $this->submit( $attachment_id );
	}

	private static function guard( int $attachment_id ): void {
		if ( ! Connection::is_usable() ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		if ( ! Connection::account()->can( 'tests' ) ) {
			throw new ApiError( esc_html( ApiError::SUBSCRIPTION ) );
		}
		if ( ! AttachmentState::is_supported_image( $attachment_id ) ) {
			throw new ApiError( 'unsupported_format', esc_html__( 'Checks support JPEG, PNG and WebP images.', 'hypertyr' ) );
		}
		if ( ! FileBinding::served_is_labelled( $attachment_id ) ) {
			throw new ApiError( esc_html( ApiError::LABEL_REQUIRED ), esc_html__( 'The image changed. Label it again before checking it.', 'hypertyr' ) );
		}
	}

	/** @return array<int|string, mixed> */
	private function submit( int $attachment_id ): array {
		if ( ! AttachmentState::provenance( $attachment_id )->is_known() ) {
			UploadInspection::create()->run( $attachment_id );
		}
		$binding = FileBinding::capture( $attachment_id );
		$test    = CheckSubmission::start( $attachment_id, $binding, $this->client );
		self::sync_quota();
		return $test;
	}

	/** @param array<int|string, mixed> $test */
	public static function is_overdue( array $test ): bool {
		$started_at = $test['started_at'] ?? null;
		return true === CheckStatus::of( $test )?->is_pending()
			&& is_numeric( $started_at )
			&& (int) $started_at + self::POLL_GIVE_UP <= time();
	}

	/** @return array<int|string, mixed> */
	public static function give_up_if_overdue( int $attachment_id ): array {
		$test = AttachmentState::test( $attachment_id );
		if ( self::is_overdue( $test ) ) {
			$failed = array( 'status' => CheckStatus::Failed->value ) + $test;
			try {
				return AttachmentState::replace_test( $attachment_id, $test, $failed ) ? $failed : AttachmentState::test( $attachment_id );
			} catch ( LabelError $error ) {
				return self::defer_busy_read( $attachment_id, $error );
			}
		}
		return $test;
	}

	/** @return array<int|string, mixed> */
	public function poll( int $attachment_id ): array {
		$test     = AttachmentState::test( $attachment_id );
		$check_id = self::check_id( $test );
		if ( ! CheckStatus::of( $test )?->is_pending() || null === $check_id ) {
			return $test;
		}
		try {
			$result = $this->client->get_json( '/api/results/' . rawurlencode( $check_id ) );
		} catch ( ApiError $error ) {
			return self::poll_error( $attachment_id, $test, $error );
		}
		$next = PolledResult::merge( $test, $result );
		if ( self::is_overdue( $next ) ) {
			$next['status'] = CheckStatus::Failed->value;
		}
		if ( ! AttachmentState::replace_test( $attachment_id, $test, $next ) || CheckStatus::of( $next )?->is_pending() ) {
			return self::pending_after_poll( $attachment_id );
		}
		if ( CheckStatus::Complete === CheckStatus::of( $next ) ) {
			PolledResult::record_origin( $attachment_id, $result );
			self::sync_quota();
			Analytics::record( 'check_finished', array( 'result_tier' => ( ResultTier::of( $next ) ?? ResultTier::Diffuse )->value ) );
		}
		return $this->certify_finished( $attachment_id, $next );
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<int|string, mixed>
	 */
	private static function poll_error( int $id, array $test, ApiError $error ): array {
		if ( $error->is_transient() && ! self::is_overdue( $test ) ) {
			AttachmentState::forget_cached_meta( $id );
			return self::pending_after_poll( $id );
		}
		$failed = array( 'status' => CheckStatus::Failed->value ) + $test;
		if ( ! AttachmentState::replace_test( $id, $test, $failed ) ) {
			return self::pending_after_poll( $id );
		}
		if ( ! $error->is_transient() ) {
			throw $error;
		}
		return $failed;
	}

	/** @return array<int|string, mixed> */
	private static function pending_after_poll( int $id ): array {
		$test = AttachmentState::test( $id );
		if ( CheckStatus::of( $test )?->is_pending() ) {
			$started_at = $test['started_at'] ?? null;
			$age        = time() - ( is_numeric( $started_at ) ? (int) $started_at : time() );
			Jobs::schedule_poll( $id, $age < 120 ? 15 : 60 );
		}
		return $test;
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<int|string, mixed>
	 */
	private function certify_finished( int $attachment_id, array $test, bool $retrying = false ): array {
		if ( null === CheckVerdict::of( $test ) || ! empty( $test['certify_error'] ) || ! empty( $test['stale'] ) ) {
			return $test;
		}
		if ( ! empty( $test['certificate_id'] ) && ! ResultLabels::needs_application( $attachment_id, $test ) ) {
			return $test;
		}
		if ( ! $retrying && Jobs::certify_retry_pending( $attachment_id ) ) {
			return $test;
		}
		$id = self::check_id( $test );
		if ( null === $id ) {
			return $test;
		}
		try {
			$test = $this->certify( $attachment_id, check_id: $id );
			if ( ( $test['id'] ?? null ) === $id && ResultLabels::needs_application( $attachment_id, $test ) ) {
				do_action( self::CERTIFIED, $attachment_id );
				$test = AttachmentState::test( $attachment_id );
			}
		} catch ( ApiError | LabelError $error ) {
			return CertificationFailure::record( $attachment_id, $id, $error );
		}
		return $test;
	}

	/** @param array<int|string, mixed> $test */
	public static function verified_pill_alone( int $attachment_id, array $test ): bool {
		$verdict = CheckVerdict::of( $test );
		return null !== $verdict
			&& array( ResultTier::VERIFIED_PILL ) === ResultTier::choices_for( $test )
			&& VerifiedPills::applies_unasked( $attachment_id, $verdict );
	}

	/** @return array<int|string, mixed> */
	public function retry_certify( int $attachment_id, ?string $check_id = null ): array {
		$test = AttachmentState::test( $attachment_id );
		if ( empty( $test['id'] ) || ( null !== $check_id && $check_id !== $test['id'] ) ) {
			return $test;
		}
		$raw_attempts = $test['certify_attempts'] ?? 0;
		$attempts     = is_numeric( $raw_attempts ) ? (int) $raw_attempts : 0;
		$next         = array( 'certify_attempts' => $attempts + 1 ) + $test;
		return AttachmentState::replace_test( $attachment_id, $test, $next ) ? $this->certify_finished( $attachment_id, $next, true ) : AttachmentState::test( $attachment_id );
	}

	/** @return array<int|string, mixed> */
	public function certify( int $attachment_id, ?LabelKind $chosen = null, ?string $check_id = null ): array {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( null !== $check_id && ( $test['id'] ?? null ) !== $check_id ) {
			return $test;
		}
		$raw_id = self::check_id( $test );
		if ( ! empty( $test['stale'] ) || null === CheckVerdict::of( $test ) || null === $raw_id ) {
			throw new ApiError( 'not_certifiable', esc_html__( 'Only a finished Check receives a Certificate.', 'hypertyr' ) );
		}
		$stored   = $test;
		$cert_id  = is_string( $test['certificate_id'] ?? null ) ? $test['certificate_id'] : '';
		$declares = null !== $chosen && empty( $test['chosen_label'] );
		if ( '' === $cert_id || $declares ) {
			$id          = rawurlencode( $raw_id );
			$payload     = $declares ? array( 'chosen_label' => $chosen->value ) : array();
			$certificate = $this->post_certify( $id, $payload );
			AttachmentState::forget_cached_meta( $attachment_id );
			$stored    = AttachmentState::test( $attachment_id );
			$stored_id = self::check_id( $stored );
			if ( null === $stored_id || rawurlencode( $stored_id ) !== $id ) {
				return $stored;
			}
			$raw_cert_id = $certificate['certificate_id'] ?? null;
			$cert_id     = is_string( $raw_cert_id ) ? sanitize_text_field( $raw_cert_id ) : '';
			if ( '' === $cert_id ) {
				throw new ApiError( esc_html( ApiError::SERVER ), esc_html__( 'The hypertyr service returned no Certificate number.', 'hypertyr' ) );
			}
			$test                   = $stored;
			$test['published']      = empty( $test['certificate_id'] ) ? false : ( $test['published'] ?? false );
			$test['certificate_id'] = $cert_id;
			$test['certified_at']   = time();
		}
		if ( $declares ) {
			$test['chosen_label'] = $chosen->value;
		}
		$test['certificate_url'] = Client::public_url( '/c/' . rawurlencode( $cert_id ) );
		unset( $test['certify_error'] );
		return AttachmentState::replace_test( $attachment_id, $stored, $test ) ? $test : AttachmentState::test( $attachment_id );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function post_certify( string $id, array $payload ): array {
		try {
			return $this->client->post_json( "/api/verifications/{$id}/certify", $payload );
		} catch ( ApiError $error ) {
			if ( 409 !== $error->status ) {
				throw $error;
			}
			$issuing = array() === $payload || false !== stripos( $error->detail, 'in progress' );
			throw new ApiError( esc_html( $issuing ? ApiError::CERT_PENDING : ApiError::CERT_CONFLICT ), '', 409, (int) $error->retry_after );
		}
	}

	/** @param array<int|string, int> $attachment_ids */
	public function eu_ai_act_pdf( array $attachment_ids ): string {
		$ids = array_values( array_filter( array_map( static fn ( int $id ): string => self::check_id( AttachmentState::test( $id ) ) ?? '', $attachment_ids ) ) );
		if ( ! $ids ) {
			throw new ApiError( esc_html( ApiError::NO_TESTS ) );
		}
		return $this->client->post_raw( '/api/verifications/export/eu-ai-act', array( 'verification_ids' => $ids ) )->body;
	}

	/** @param array<int|string, mixed> $test */
	private static function check_id( array $test ): ?string {
		$id = $test['id'] ?? null;
		return is_string( $id ) && '' !== $id ? $id : null;
	}

	private static function sync_quota(): void {
		delete_transient( 'hypertyr_quota' );
		try {
			Connection::refresh();
		} catch ( ApiError ) {
			return;
		}
	}
}
