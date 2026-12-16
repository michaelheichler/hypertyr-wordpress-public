<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Events\EventQueue;
use Hypertyr\Inspection\Inspection;
use Hypertyr\Inspection\InspectionService;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Jobs\CreditRenderJobs;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RenderJob;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\DownloadPlan;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Media\IssuedCredentials;
use Hypertyr\Media\OriginalBackup;
use Hypertyr\Media\PaidDownloads;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Wizard\WizardChecks;

/**
 * @phpstan-import-type Snapshot from AttachmentWrite
 * @phpstan-import-type RenderContext from RenderJob
 */
final class LabelService {

	/** @param RenderContext|null $render */
	public function __construct(
		private readonly Compositor $compositor,
		private readonly InspectionService $inspection,
		private readonly ?array $render = null
	) {}

	/** @param RenderContext|null $render */
	public static function create( ?RenderArtwork $artwork = null, ?string $locale = null, ?array $render = null ): self {
		return new self( Compositor::create( $artwork, $locale ), InspectionService::create(), $render );
	}

	public function refresh_downloads( int $id ): void {
		$publication = CreditRenderJobs::publication_key( $id );
		try {
			DownloadRendition::refresh( $id, $this->compositor );
		} catch ( ApiError $error ) {
			if ( ! $error->is_transient() || ! CreditRenderJobs::retry_publication( $id, $publication, $this->render, $error ) ) {
				throw $error;
			}
		}
	}

	public function require_artwork( int $id, Placement $placement ): void {
		$resolved = $this->compositor->resolve( ImageFiles::attached( $id ), $placement );
		if ( $resolved->is_checked() && DownloadRendition::allowed() ) {
			$this->compositor->preflight( $resolved, true );
		}
	}

	/**
	 * @param array<int|string, mixed>|null $check
	 */
	public function apply( int $attachment_id, LabelRequest $request, ?array $check = null, ?string $expected_version = null ): LabelState {
		$started = microtime( true );
		$this->guard( $attachment_id );
		$snapshot  = AttachmentWrite::snapshot( $attachment_id, $expected_version );
		$checked   = $request->is_verified_pill() || $request->placement->detect;
		$check   ??= $checked ? $snapshot['check'] : null;
		$placement = $this->compositor->resolve( $snapshot['binding']['served_path'], $request->placement );
		$plan      = self::stays_withdrawn( $request, $snapshot['check'], null )
			? DownloadPlan::withheld()
			: DownloadRendition::for_placement( $placement, null === $check ? null : $snapshot['certificate'] );
		if ( null !== $plan->qr ) {
			$this->compositor->preflight( $placement, true );
		}
		$inspect  = ! $checked && ! $request->refresh;
		$result   = $this->inspect_source( $attachment_id, $snapshot['binding']['path'], $request->placement->kind, $inspect );
		$prepared = AttachmentWrite::locked(
			$attachment_id,
			function ( callable $assert_owned ) use ( $attachment_id, $request, $snapshot, $check, $inspect, $result ): OriginalBackup {
				AttachmentWrite::validate( $attachment_id, $snapshot, $check );
				$assert_owned();
				return $this->prepare( $attachment_id, $request, $snapshot['label'], $result, $inspect );
			}
		);
		$state    = $this->compose( $attachment_id, $request, $prepared, $snapshot, $check, $started, $placement, $plan, $result );
		if ( ! $state instanceof LabelState ) {
			throw new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
		}
		return $state;
	}

	private function inspect_source( int $id, string $path, LabelKind $kind, bool $inspect ): Inspection {
		if ( $inspect ) {
			return $this->inspection->inspect( $path, $kind );
		}
		if ( ! AttachmentState::provenance( $id )->is_known() ) {
			( new UploadInspection( $this->inspection ) )->run( $id );
		}
		return Inspection::allowed();
	}

	private function prepare( int $id, LabelRequest $request, ?LabelState $label, Inspection $inspection, bool $inspected ): OriginalBackup {
		if ( $inspected ) {
			$this->remember_inspection( $id, $request, $inspection );
		}
		if ( Inspection::BLOCK === $inspection->decision ) {
			$this->flag_mislabel( $id, $request, $inspection );
		}
		return null !== $label ? $label->backup : ImageFiles::snapshot_original( $id );
	}

	/**
	 * @param array<int|string, mixed>|null $check
	 * @param array<string, mixed>          $changes
	 */
	public function drop_checked_pill( int $attachment_id, ?array $check = null, array $changes = array(), ?string $expected_version = null, ?callable $report_listener_failure = null ): bool {
		$this->guard( $attachment_id );
		$started = microtime( true );
		try {
			$snapshot = AttachmentWrite::snapshot( $attachment_id, $expected_version );
			$current  = $snapshot['label'];
			$check  ??= $snapshot['check'];
			if ( null !== ( $current?->placement['verified_pill'] ?? null ) || ! empty( $current?->placement['detect'] ) ) {
				$request     = LabelRequest::of( $current->kind, $current->placement );
				$placement   = $this->compositor->resolve( $snapshot['binding']['served_path'], $request->placement );
				$plan        = self::stays_withdrawn( $request, $snapshot['check'], $changes ) ? DownloadPlan::withheld() : DownloadPlan::offered();
				$publication = $this->compose( $attachment_id, $request, $current->backup, $snapshot, $check, $started, $placement, $plan, check_changes: $changes );
			} else {
				AttachmentWrite::locked(
					$attachment_id,
					static function ( callable $assert_owned ) use ( $attachment_id, $snapshot, $check, $changes ): void {
						AttachmentWrite::validate( $attachment_id, $snapshot, $check );
						$assert_owned();
						DownloadRendition::remove_while_locked( $attachment_id );
						if ( array() !== $changes ) {
							AttachmentWrite::store_check( $attachment_id, array_merge( $check, $changes ) );
						}
					}
				);
			}
		} catch ( CopyChanged ) {
			return false;
		}
		if ( isset( $publication ) && $publication instanceof WithdrawalPublication ) {
			$publication->report_listener_failure( $report_listener_failure );
		}
		return true;
	}

	public function apply_if_needed( int $id, LabelKind $kind, ?string $version = null, bool $owner_relabel = false ): ?LabelState {
		$snapshot = AttachmentWrite::snapshot( $id, $version );
		if ( $snapshot['label']?->kind === $kind ) {
			if ( $owner_relabel ) {
				if ( isset( $snapshot['check']['withdrawal'] ) ) {
					$this->require_artwork( $id, Placement::from_array( $snapshot['label']->placement ) );
				}
				AttachmentWrite::locked(
					$id,
					static function ( callable $assert_owned ) use ( $id, $snapshot ): void {
						AttachmentWrite::validate( $id, $snapshot );
						$assert_owned();
						WizardChecks::owner_changed_label( $id );
					}
				);
				if ( isset( $snapshot['check']['withdrawal'] ) ) {
					$this->refresh_downloads( $id );
				}
			}
			return null;
		}
		$request = LabelRequest::of( $kind );
		return $this->apply( $id, $owner_relabel ? $request->as_owner_relabel() : $request, expected_version: $snapshot['version'] );
	}

	// Because a resize is no new Label, it keeps owner_override.
	public function resize( int $id, int $size ): LabelState {
		$state = AttachmentState::label_state( $id );
		if ( null === $state ) {
			throw new LabelError( 'unlabelled', esc_html__( 'The image carries no Label, so its Label size cannot change.', 'hypertyr' ) );
		}
		$placement   = Placement::from_array( array_merge( $state->placement, array( 'size' => $size ) ) );
		$mislabelled = null !== AttachmentState::mislabel( $id );
		$request     = ( new LabelRequest( $placement, $mislabelled ) )->as_refresh();
		return $this->apply( $id, $request, expected_version: RenderVersion::get( $id ) );
	}

	public function remove( int $id, ?string $expected_version = null ): void {
		$version = AttachmentWrite::locked(
			$id,
			function ( callable $assert_owned ) use ( $id, $expected_version ): ?string {
				AttachmentWrite::validate_version( $id, $expected_version );
				return $this->clear_label( $id, $assert_owned );
			}
		);
		if ( null !== $version ) {
			RenderVersion::invalidate_pages( $id, $version );
		}
	}

	private function clear_label( int $attachment_id, callable $assert_owned ): ?string {
		$assert_owned();
		$check = AttachmentState::test( $attachment_id );
		if ( ! empty( $check['chosen_label'] ) ) {
			throw new LabelError( 'declared', esc_html__( 'A creator declaration is recorded on the Certificate, so the Label can change but cannot be removed.', 'hypertyr' ) );
		}
		$state   = AttachmentState::label_state( $attachment_id );
		$version = null;
		if ( null !== $state ) {
			DownloadRendition::remove_while_locked( $attachment_id );
			$version = RenderVersion::publish( $attachment_id );
			AttachmentState::forget_label( $attachment_id );
			AttachmentState::forget_mislabel( $attachment_id );
			EventQueue::record( 'label_removed', $state->kind->value, $state->hash() );
		} else {
			IssuedCredentials::withdraw_declarations( $attachment_id );
		}
		Jobs::cancel_for_attachment( $attachment_id );
		AttachmentState::forget_attempt( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( array() !== $test ) {
			$test['owner_override'] = true;
			AttachmentWrite::store_check( $attachment_id, $test );
		}
		WizardChecks::owner_changed_label( $attachment_id );
		return $version;
	}

	/**
	 * @param array<int|string, mixed>  $check
	 * @param array<string, mixed>|null $changes
	 */
	// Because a deliberate owner relabel clears the withdrawal right after this write.
	private static function stays_withdrawn( LabelRequest $request, array $check, ?array $changes ): bool {
		return ! $request->owner_relabel && isset( array_merge( $check, $changes ?? array() )['withdrawal'] );
	}

	/**
	 * @param Snapshot                      $snapshot
	 * @param array<int|string, mixed>|null $check
	 * @param array<string, mixed>|null     $check_changes
	 */
	private function compose( int $id, LabelRequest $request, OriginalBackup $backup, array $snapshot, ?array $check, float $started, Placement $placement, DownloadPlan $plan, ?Inspection $inspection = null, ?array $check_changes = null ): LabelState|WithdrawalPublication {
		$state       = $this->build_state( $id, $placement, $backup, $snapshot['binding']['served_hash'] );
		$publication = isset( $check_changes['withdrawal'] )
			? new WithdrawalPublication( $snapshot, $state, array_merge( $check ?? array(), $check_changes, array( 'owner_override' => true ) ) )
			: null;

		$label                   = self::label_publication( $state, $snapshot['check'], $check, $check_changes );
		[ $version, $downloads ] = PaidDownloads::publish(
			$id,
			$snapshot,
			$state,
			$plan,
			$this->compositor,
			function ( callable $assert_owned, ?PaidDownloads $paid ) use ( $id, $request, $snapshot, $check, $started, $inspection, $state, $plan, $label, $publication ): array {
				AttachmentWrite::validate( $id, $snapshot, $check );
				$validate  = static fn () => AttachmentWrite::validate( $id, $snapshot, $check );
				$downloads = $paid->names ?? DownloadRendition::stage( $id, $state, $plan, $assert_owned, Authorship::burned_credit( $id ), $this->compositor );
				$guard     = static function () use ( $id, $snapshot, $assert_owned ): void {
					AttachmentWrite::validate( $id, $snapshot, $snapshot['check'] );
					$assert_owned();
				};
				$publish   = null === $publication ? $label->publisher( $id, $request, $guard, $paid?->credentials() ?? array() ) : static fn () => $publication->publish( $id, $validate, $assert_owned );
				$version   = ImageFiles::commit_metadata( $id, $downloads, $publish );
				$this->finish_publication( $id, $started, $state, $request, $inspection, $publication, null === $paid ? $assert_owned : null );
				return array( $version, null === $paid ? $downloads : DownloadRendition::NONE );
			}
		);
		if ( array() !== array_filter( $downloads ) ) {
			DownloadRendition::sign_copies( $id, $state, $downloads );
		}
		RenderVersion::invalidate_pages( $id, $version );
		return $publication ?? AttachmentState::label_state( $id ) ?? $state;
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @param array<int|string, mixed>|null $check
	 * @param array<string, mixed>|null $changes
	 */
	private static function label_publication( LabelState $state, array $test, ?array $check, ?array $changes ): LabelPublication {
		$bound = $test && ( null === $changes || ( $changes && $test === $check ) );
		return new LabelPublication( $state, $bound ? $test : null, $changes ?? array() );
	}

	private function finish_publication( int $id, float $started, LabelState $state, LabelRequest $request, ?Inspection $inspection, ?WithdrawalPublication $withdrawal, ?callable $assert_owned ): void {
		$this->finish_attempt( $id, $started );
		if ( null !== $withdrawal || ! $request->refresh ) {
			EventQueue::record( 'label_set', $state->kind->value, $state->hash() );
		}
		if ( null !== $withdrawal ) {
			return;
		}
		if ( null !== $assert_owned ) {
			$assert_owned();
		}
		if ( null !== $inspection && ! $request->refresh ) {
			$this->record_mislabel( $id, $request, $state, $inspection );
		}
		if ( $request->owner_relabel ) {
			WizardChecks::owner_changed_label( $id );
		}
	}

	private function record_mislabel( int $id, LabelRequest $request, LabelState $state, Inspection $inspection ): void {
		$reasons = $request->is_verified_pill() || $request->placement->detect
			? AttachmentState::provenance( $id )->mislabel_for( $state->kind )
			: ( Inspection::BLOCK === $inspection->decision ? $inspection->reasons : null );
		$this->settle_mislabel( $id, $reasons );
		if ( null !== $reasons && $request->keep_mislabel ) {
			EventQueue::record( 'mislabel_kept', $state->kind->value, $state->hash() );
			EventQueue::record( 'conflict_confirmed', $state->kind->value, $state->hash() );
		}
	}

	// Because the native image stays untouched, the variant resolves read-only.
	private function build_state( int $id, Placement $placement, OriginalBackup $backup, string $served_hash ): LabelState {
		Rights::ensure( $id );
		return new LabelState(
			$placement->kind,
			$placement->to_array(),
			$backup,
			WatermarkResult::off(),
			true,
			time(),
			$served_hash
		);
	}

	private function finish_attempt( int $attachment_id, float $started ): void {
		$attempt = AttachmentState::attempt( $attachment_id );
		if ( array() === $attempt ) {
			return;
		}
		$raw_at = $attempt['at'] ?? 0;
		$at     = is_int( $raw_at ) || is_float( $raw_at ) || is_numeric( $raw_at ) ? (float) $raw_at : 0.0;
		if ( $at <= $started ) {
			delete_post_meta( $attachment_id, AttachmentState::ATTEMPT_META, $attempt );
		}
	}

	private function remember_inspection( int $attachment_id, LabelRequest $request, Inspection $inspection ): void {
		$kind = $request->placement->kind;
		if ( $request->is_verified_pill() || $request->placement->detect || ! $kind->is_human() ) {
			return;
		}
		AttachmentState::save_provenance( $attachment_id, AttachmentState::provenance( $attachment_id )->with_inspection( $kind, $inspection, time() ) );
	}

	private function flag_mislabel( int $attachment_id, LabelRequest $request, Inspection $inspection ): void {
		if ( $request->keep_mislabel ) {
			return;
		}
		AttachmentState::save_attempt(
			$attachment_id,
			array(
				'status'  => LabelStatus::Mislabel->value,
				'kind'    => $request->placement->kind->value,
				'reasons' => $inspection->reasons,
				'at'      => time(),
			)
		);
		$error = new LabelError( 'mislabel', esc_html__( 'Inspection found AI provenance in this image.', 'hypertyr' ), $inspection->reasons );
		throw $error;
	}

	/**
	 * @param array<int|string, mixed>|null $reasons
	 */
	private function settle_mislabel( int $attachment_id, ?array $reasons ): void {
		if ( null === $reasons ) {
			AttachmentState::forget_mislabel( $attachment_id );
			return;
		}
		AttachmentState::save_mislabel( $attachment_id, $reasons );
	}

	private function guard( int $attachment_id ): void {
		if ( ! AttachmentState::is_supported_image( $attachment_id ) ) {
			throw new LabelError( 'unsupported_format', esc_html__( 'Labels support JPEG, PNG and WebP images.', 'hypertyr' ) );
		}
	}
}
