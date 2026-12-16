<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

use Hypertyr\Authorship\Authorship;
use Hypertyr\Inspection\CaptureHint;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckService;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Check\CheckVerdict;

/**
 * @phpstan-type WizardImageView array{id: int, title: string, thumb: string, labelable: bool, inspection: string, preselected: ?string, signal: ?string, hint: array<string, mixed>|null, source: ?string, source_kind: ?string, mislabels_by_kind: array<string, list<array{code: string, message: string}>>, attempt: array<int|string, mixed>|null, choices: list<string>, needs_choice: bool, outcome: ?string, label: ?string, verified_pill: mixed, detect: bool, wording: string, publish_certificate: bool, test: ?string, check_id: mixed, check: ?string, checkable: bool, result: array{tier: string, verdict: ?string, certainty: ?string, cause: mixed}|null, certificate: ?string, certificate_pending: bool, error: array<int|string, mixed>|null, authorship: array<string, mixed>}
 */
final class WizardImage {

	public const OUTCOME_META          = '_hypertyr_wizard_outcome';
	public const FAILURES_META         = '_hypertyr_wizard_inspect_failures';
	public const LOCK                  = 'wizard_inspecting';
	private const LOCK_SECONDS         = 300;
	public const LABELLED              = 'labelled';
	public const UNLABELLED            = 'unlabelled';
	public const UNSUPPORTED           = 'unsupported';
	private const MAX_INSPECT_FAILURES = 2;

	/**
	 * @return WizardImageView
	 */
	public static function view( int $attachment_id ): array {
		$labelable  = AttachmentState::is_supported_image( $attachment_id );
		$record     = self::record( $attachment_id );
		$outcome    = $labelable ? $record['outcome'] : self::UNSUPPORTED;
		$provenance = AttachmentState::provenance( $attachment_id );
		$attempt    = AttachmentState::attempt( $attachment_id );
		$test       = CheckService::give_up_if_overdue( $attachment_id );
		$thumb      = wp_get_attachment_image_src( $attachment_id, 'medium', true );
		$check      = WizardChecks::state( $attachment_id );
		$choices    = self::choices( $outcome, $check, $test );
		return array(
			'id'                  => $attachment_id,
			'title'               => get_the_title( $attachment_id ),
			'thumb'               => is_array( $thumb ) ? (string) $thumb[0] : '',
			'labelable'           => $labelable,
			'inspection'          => self::inspection( $attachment_id, $outcome ),
			'preselected'         => self::preselected( CaptureHint::suggested( $attachment_id, $provenance ), $choices ),
			'signal'              => $provenance->suggested_kind()?->value,
			'hint'                => CaptureHint::for_image( $attachment_id, $provenance )?->to_view(),
			'source'              => $provenance->source(),
			'source_kind'         => $provenance->source_kind(),
			'mislabels_by_kind'   => $provenance->mislabels(),
			'attempt'             => $attempt ? array_intersect_key( $attempt, array_flip( array( 'status', 'kind', 'reasons' ) ) ) : null,
			'choices'             => $choices,
			'needs_choice'        => array() !== $choices,
			'outcome'             => $outcome,
			'label'               => AttachmentState::applied_kind( $attachment_id ),
			'verified_pill'       => AttachmentState::label_state( $attachment_id )?->placement['verified_pill'] ?? null,
			'detect'              => ! empty( AttachmentState::label_state( $attachment_id )?->placement['detect'] ),
			'wording'             => Placement::wording_of( AttachmentState::label_state( $attachment_id )->placement ?? array() ),
			'publish_certificate' => ( empty( $test ) && ! metadata_exists( 'post', $attachment_id, Certificates::PUBLICATION_META ) )
				|| Certificates::wants_publication( $attachment_id ),
			'test'                => is_string( $test['status'] ?? null ) ? $test['status'] : null,
			'check_id'            => $test['id'] ?? null,
			'check'               => $check,
			'checkable'           => null === $outcome && WizardChecks::can_queue( $attachment_id ),
			'result'              => WizardChecks::RESULT === $check ? self::result( $test ) : null,
			'certificate'         => self::public_certificate( $attachment_id, $test ),
			'certificate_pending' => ! empty( $test[ ChosenLabels::WAITING_KEY ] ),
			'error'               => $record['error'],
			'authorship'          => Authorship::editor_view( $attachment_id ),
		);
	}

	// Because overlapping reads would inspect twice and count the failure twice.
	public static function inspect( UploadInspection $inspection, int $attachment_id ): void {
		if ( ! AttachmentLock::claim( $attachment_id, self::LOCK, self::LOCK_SECONDS ) ) {
			return;
		}
		try {
			if ( ! $inspection->run( $attachment_id ) ) {
				self::count_failed_inspection( $attachment_id );
			}
		} finally {
			AttachmentLock::release( $attachment_id, self::LOCK );
		}
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return list<string>
	 */
	private static function choices( ?string $outcome, ?string $check, array $test ): array {
		if ( null !== $outcome || WizardChecks::RUNNING === $check ) {
			return array();
		}
		return WizardChecks::RESULT === $check ? ResultTier::choices_for( $test ) : LabelKind::values();
	}

	/**
	 * @param list<string> $choices
	 */
	private static function preselected( ?LabelKind $suggested, array $choices ): ?string {
		$kind = $suggested?->value;
		return array() === $choices || in_array( $kind, $choices, true ) ? $kind : null;
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array{tier: string, verdict: ?string, certainty: ?string, cause: mixed}|null
	 */
	private static function result( array $test ): ?array {
		$tier = ResultTier::of( $test );
		return null === $tier ? null : array(
			'tier'      => $tier->value,
			'verdict'   => CheckVerdict::of( $test )?->value,
			'certainty' => $tier->certainty(),
			'cause'     => ResultTier::Diffuse === $tier ? ( $test['cause'] ?? null ) : null,
		);
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function public_certificate( int $attachment_id, array $test ): ?string {
		if ( ! Certificates::label_matches( $attachment_id ) ) {
			return null;
		}
		$public = Certificates::active_id( $attachment_id ) ?? Certificates::linked_id( $attachment_id );
		return null === $public ? null : ( is_string( $test['certificate_url'] ?? null ) ? $test['certificate_url'] : '' );
	}

	public static function is_inspecting( int $attachment_id ): bool {
		return 'pending' === self::inspection( $attachment_id, self::record( $attachment_id )['outcome'] );
	}

	public static function is_running( int $attachment_id ): bool {
		return self::is_inspecting( $attachment_id ) || self::is_checking( $attachment_id ) || self::awaits_check( $attachment_id );
	}

	// Because the Decide step offers no choice while a wizard Check runs.
	public static function needs_choice( int $attachment_id ): bool {
		return self::is_open( $attachment_id ) && ! self::awaits_check( $attachment_id );
	}

	private static function awaits_check( int $attachment_id ): bool {
		return self::is_open( $attachment_id ) && WizardChecks::RUNNING === WizardChecks::state( $attachment_id );
	}

	// Because a poll that stops on a hard error leaves the Check pending for good.
	private static function is_checking( int $attachment_id ): bool {
		return true === CheckStatus::of( CheckService::give_up_if_overdue( $attachment_id ) )?->is_pending();
	}

	public static function is_open( int $attachment_id ): bool {
		return AttachmentState::is_supported_image( $attachment_id ) && null === self::record( $attachment_id )['outcome'];
	}

	public static function settle( int $attachment_id, string $outcome ): void {
		self::save( $attachment_id, $outcome, null );
	}

	/**
	 * @param array{code: string, message: string}|null $error
	 */
	public static function keep_open( int $attachment_id, ?array $error ): void {
		self::save( $attachment_id, null, $error );
	}

	public static function count_failed_inspection( int $attachment_id ): void {
		update_post_meta( $attachment_id, self::FAILURES_META, self::failed_inspections( $attachment_id ) + 1 );
	}

	private static function inspection( int $attachment_id, ?string $outcome ): string {
		if ( ! AttachmentState::is_supported_image( $attachment_id ) ) {
			return 'none';
		}
		if ( AttachmentState::provenance( $attachment_id )->is_known() ) {
			return 'done';
		}
		$waiting = null === $outcome
			&& UploadInspection::wants( $attachment_id )
			&& self::failed_inspections( $attachment_id ) < self::MAX_INSPECT_FAILURES;
		return $waiting ? 'pending' : 'unavailable';
	}

	private static function failed_inspections( int $attachment_id ): int {
		$raw = get_post_meta( $attachment_id, self::FAILURES_META, true );
		return is_int( $raw ) || is_numeric( $raw ) ? (int) $raw : 0;
	}

	/**
	 * @param array{code: string, message: string}|null $error
	 */
	private static function save( int $attachment_id, ?string $outcome, ?array $error ): void {
		update_post_meta(
			$attachment_id,
			self::OUTCOME_META,
			array(
				'outcome' => $outcome,
				'error'   => $error,
			)
		);
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function has_owner_override( array $test ): bool {
		return CheckStatus::Complete === CheckStatus::of( $test ) && ! empty( $test['owner_override'] ) && ResultTier::Diffuse !== ResultTier::of( $test );
	}

	/**
	 * @return array{outcome: ?string, error: array<int|string, mixed>|null}
	 */
	private static function record( int $attachment_id ): array {
		$stored  = get_post_meta( $attachment_id, self::OUTCOME_META, true );
		$stored  = is_array( $stored ) ? $stored : array();
		$outcome = $stored['outcome'] ?? null;
		$error   = is_array( $stored['error'] ?? null ) ? $stored['error'] : null;
		if ( null !== $error && in_array( $error['code'] ?? null, array( 'result_replaced', 'copy_changed' ), true ) ) {
			return array(
				'outcome' => null,
				'error'   => $error,
			);
		}
		$test = CheckService::give_up_if_overdue( $attachment_id );
		if ( null === $outcome && self::has_owner_override( $test ) ) {
			$outcome = match ( AttachmentState::label_state( $attachment_id ) ) {
				null    => self::UNLABELLED,
				default => self::LABELLED,
			};
		}
		return array(
			'outcome' => is_string( $outcome ) ? $outcome : null,
			'error'   => $error,
		);
	}
}
