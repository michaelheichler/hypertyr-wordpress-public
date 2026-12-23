<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Check\CheckStatus;
use Hypertyr\Check\CheckSubmission;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Connection;
use Hypertyr\Inspection\UploadInspection;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\CopyChanged;
use Hypertyr\Label\LabelError;
use Hypertyr\Label\LabelKind;
use Hypertyr\Label\LabelRequest;
use Hypertyr\Label\VerifiedPills;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\Settings;
use Hypertyr\Check\ResultTier;
use Hypertyr\Check\CheckService;

/**
 * @phpstan-import-type WizardImageView from WizardImage
 * @phpstan-type WizardCounts array{images: int, labelled: int, tested: int, unlabelled: int, unsupported: int, open: int, inspecting: int, checking: int, checks: int, shortfall: int}
 */
final class WizardService {

	private const INSPECT_PER_READ = 2;

	public function __construct( private readonly CheckOffer $checks ) {}

	public static function for_current_user(): self {
		return new self( new CheckOffer( Connection::effective_account(), current_user_can( CheckService::capability() ), (bool) Settings::get( 'auto_test' ) ) );
	}

	// Because a new batch opens empty, $only names the images this wizard shows.
	/**
	 * @param list<int>|null $only
	 * @return array{session: array{id: string, step: string, images: list<WizardImageView>, counts: WizardCounts}|null, checks: array{offered: bool, reason: ?string, service: string, remaining: int|float|null, preset: bool}, prize_draw: array{active: bool, terms_url: string}}
	 */
	public function read( ?WizardSession $session, ?array $only = null ): array {
		if ( null !== $session ) {
			$this->inspect_some( $session );
			WizardChecks::advance( $session->image_ids() );
		}
		return array(
			'session'    => null === $session ? null : self::session_view( $session, $only ),
			'checks'     => $this->checks->view( $session ),
			'prize_draw' => self::prize_draw(),
		);
	}

	/** @return array<string, mixed> */
	public function check_preview( int $id ): array {
		if ( ! AttachmentState::is_supported_image( $id ) ) {
			throw new ApiError( 'unsupported_format', esc_html__( 'Checks support JPEG, PNG and WebP images.', 'hypertyr' ) );
		}
		if ( CheckStatus::of( CheckSubmission::for_display( $id ) )?->is_pending() || Jobs::test_pending( $id ) ) {
			throw AttachmentWrite::busy();
		}
		$image = array(
			'outcome'      => null,
			'needs_choice' => true,
			'checkable'    => true,
			'check'        => null,
			'result'       => null,
			'choices'      => array(),
			'error'        => null,
			'inspection'   => 'done',
		) + WizardImage::view( $id );
		return array(
			'session'    => array(
				'id'     => 'attachment-' . $id,
				'step'   => 'decide',
				'images' => array( $image ),
				'counts' => self::counts( array( $image ) ),
			),
			'checks'     => $this->checks->view( WizardSession::current( get_current_user_id() ), preview: true ),
			'prize_draw' => self::prize_draw(),
		);
	}

	public function start( int $user_id, bool $replace ): WizardSession {
		$current = WizardSession::current( $user_id );
		if ( null === $current || $replace || self::is_settled( $current ) ) {
			return WizardSession::start( $user_id );
		}
		return $current;
	}

	/** @param array<int, array<int|string, mixed>> $decisions */
	public function decide( WizardSession $session, array $decisions ): void {
		$left = $this->checks->left( $session );
		foreach ( $decisions as $decision ) {
			$raw_id = $decision['id'] ?? 0;
			$id     = is_int( $raw_id ) || is_numeric( $raw_id ) ? (int) $raw_id : 0;
			if ( ! $session->contains( $id ) || ! WizardImage::is_open( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$check_id = is_string( $decision['check_id'] ?? null ) ? $decision['check_id'] : null;
			if ( ! self::decision_is_current( $id, $check_id ) ) {
				continue;
			}
			self::save_authorship( $id, $decision );
			if ( empty( $decision['check'] ) ) {
				self::apply( $id, $decision, $check_id );
				continue;
			}
			$publish = $decision['publish_certificate'] ?? null;
			$left    = $this->checks->request( $id, $left, is_bool( $publish ) ? $publish : null );
		}
	}

	/** @param array<int|string, mixed> $decision */
	private static function save_authorship( int $id, array $decision ): void {
		if ( is_string( $decision['creator'] ?? null ) ) {
			Authorship::save_owner( $id, $decision['creator'] );
		}
		if ( is_array( $decision['rights'] ?? null ) ) {
			Rights::update( $id, array_intersect_key( $decision['rights'], array_flip( Rights::FLAGS ) ) );
		}
	}

	/** @param array<int|string, mixed> $decision */
	private static function apply( int $id, array $decision, ?string $check_id ): void {
		try {
			self::apply_choice( $id, $decision, $check_id );
		} catch ( CopyChanged | LabelError | ApiError $error ) {
			if ( self::check_changed( $id, $check_id ) ) {
				self::result_replaced( $id );
			} elseif ( $error instanceof CopyChanged ) {
				self::copy_changed( $id );
			} elseif ( $error instanceof LabelError ) {
				WizardImage::keep_open(
					$id,
					'mislabel' === $error->reason ? null : array(
						'code'    => $error->reason,
						'message' => $error->getMessage(),
					)
				);
			} elseif ( ApiError::CERT_CONFLICT === $error->detail && null !== AttachmentState::applied_kind( $id ) ) {
				WizardImage::settle( $id, WizardImage::LABELLED );
			} else {
				WizardImage::keep_open(
					$id,
					array(
						'code'    => $error->detail,
						'message' => $error->user_message(),
					)
				);
			}
		}
	}

	private static function decision_is_current( int $id, ?string $check_id ): bool {
		$before = AttachmentState::label_state( $id );
		if ( self::check_changed( $id, $check_id ) ) {
			self::result_replaced( $id );
			return false;
		}
		$after = AttachmentState::label_state( $id );
		if ( null === $before ? null !== $after : ! $before->is_same_copy( $after ) ) {
			self::copy_changed( $id );
			return false;
		}
		return true;
	}

	private static function copy_changed( int $id ): void {
		WizardImage::keep_open(
			$id,
			array(
				'code'    => 'copy_changed',
				'message' => __( 'The image copy changed.', 'hypertyr' ),
			)
		);
	}

	private static function check_changed( int $id, ?string $check_id ): bool {
		AttachmentState::forget_cached_meta( $id );
		return ( AttachmentState::test( $id )['id'] ?? null ) !== $check_id;
	}

	private static function result_replaced( int $id ): void {
		WizardImage::keep_open(
			$id,
			array(
				'code'    => 'result_replaced',
				'message' => __( 'A newer Check replaced this Result.', 'hypertyr' ),
			)
		);
	}

	/** @param array<int|string, mixed> $decision */
	private static function apply_choice( int $id, array $decision, ?string $check_id ): void {
		$state = WizardChecks::state( $id );
		AttachmentState::forget_cached_meta( $id );
		$check = AttachmentState::test( $id );
		if ( ( $check['id'] ?? null ) !== $check_id ) {
			self::result_replaced( $id );
			return;
		}
		$tier   = WizardChecks::RESULT === $state ? ResultTier::of( $check ) : null;
		$choice = empty( $decision['verified_pill'] ) ? ( is_string( $decision['kind'] ?? null ) ? $decision['kind'] : '' ) : ResultTier::VERIFIED_PILL;
		if ( '' === $choice ) {
			self::settle_without_label_change( $id, $check_id );
			return;
		}
		if ( ! self::offered( $tier, $choice ) ) {
			throw new LabelError( 'not_offered', esc_html__( 'This Result offers other Labels.', 'hypertyr' ) );
		}
		if ( ResultTier::VERIFIED_PILL === $choice ) {
			if ( null === $check_id || null === VerifiedPills::create()->certify_for_check( $id, $check_id ) ) {
				throw new CopyChanged();
			}
		} else {
			$request = LabelRequest::of( LabelKind::from( $choice ) )->keeping_mislabel( ! empty( $decision['keep_mislabel'] ) );
			ChosenLabels::create()->apply( $id, $request->as_owner_relabel(), $tier, $check );
		}
		self::settle_labelled( $id, $check_id );
	}

	private static function settle_without_label_change( int $id, ?string $check_id ): void {
		$outcome = null === AttachmentState::applied_kind( $id ) ? WizardImage::UNLABELLED : WizardImage::LABELLED;
		if ( self::check_changed( $id, $check_id ) ) {
			self::result_replaced( $id );
			return;
		}
		WizardImage::settle( $id, $outcome );
	}

	// Because a newer Check can replace the Result while the Label renders or the Certificate issues.
	private static function settle_labelled( int $id, ?string $check_id ): void {
		\Hypertyr\Label\AttachmentWrite::locked(
			$id,
			static function () use ( $id, $check_id ): void {
				if ( self::check_changed( $id, $check_id ) ) {
					self::result_replaced( $id );
					return;
				}
				WizardChecks::owner_changed_label( $id );
				WizardImage::settle( $id, WizardImage::LABELLED );
			}
		);
	}

	private static function offered( ?ResultTier $tier, string $choice ): bool {
		return null === $tier ? null !== LabelKind::tryFrom( $choice ) : $tier->offers( $choice );
	}

	private function inspect_some( WizardSession $session ): void {
		$waiting = array_slice( array_values( array_filter( $session->image_ids(), array( WizardImage::class, 'is_inspecting' ) ) ), 0, self::INSPECT_PER_READ );
		if ( array() === $waiting ) {
			return;
		}
		$inspection = UploadInspection::create();
		foreach ( $waiting as $id ) {
			WizardImage::inspect( $inspection, $id );
		}
	}

	// Because every wp-admin page reads it, the pin never inspects.
	/**
	 * @return array{active: bool, images: int, running: int, open: int}
	 */
	public static function pin( ?WizardSession $session ): array {
		$ids     = null === $session ? array() : $session->image_ids();
		$running = count( array_filter( $ids, array( WizardImage::class, 'is_running' ) ) );
		$open    = count( array_filter( $ids, array( WizardImage::class, 'needs_choice' ) ) );
		return array(
			'active'  => $running + $open > 0,
			'images'  => count( $ids ),
			'running' => $running,
			'open'    => $open,
		);
	}

	public static function is_settled( WizardSession $session ): bool {
		return 'done' === self::step( array_map( array( WizardImage::class, 'view' ), $session->image_ids() ) );
	}

	/**
	 * @param list<int>|null $only
	 * @return array{id: string, step: string, images: list<WizardImageView>, counts: WizardCounts}
	 */
	private static function session_view( WizardSession $session, ?array $only ): array {
		$ids    = null === $only ? $session->image_ids() : array_values( array_intersect( $session->image_ids(), $only ) );
		$images = array_map( array( WizardImage::class, 'view' ), $ids );
		return array(
			'id'     => $session->id,
			'step'   => self::step( $images ),
			'images' => $images,
			'counts' => self::counts( $images ),
		);
	}

	/** @param list<WizardImageView> $images */
	private static function step( array $images ): string {
		return match ( true ) {
			array() === $images => 'select',
			array() !== array_filter( $images, static fn ( array $image ): bool => 'pending' === $image['inspection'] ) => 'upload',
			array() !== array_filter( $images, static fn ( array $image ): bool => $image['needs_choice'] || self::is_checking( $image ) ) => 'decide',
			default => 'done',
		};
	}

	/** @param WizardImageView $image */
	private static function is_checking( array $image ): bool {
		return null === $image['outcome'] && WizardChecks::RUNNING === $image['check'];
	}

	/**
	 * @param list<WizardImageView> $images
	 * @return WizardCounts
	 */
	private static function counts( array $images ): array {
		$count = static fn ( callable $test ): int => count( array_filter( $images, $test ) );
		$is    = static fn ( string ...$outcomes ): callable => static fn ( array $image ): bool => in_array( $image['outcome'], $outcomes, true );
		$check = static fn ( string ...$states ): callable => static fn ( array $image ): bool => in_array( $image['check'], $states, true );
		return array(
			'images'      => count( $images ),
			'labelled'    => $count( $is( WizardImage::LABELLED ) ),
			'tested'      => $count( static fn ( array $image ): bool => null !== $image['test'] ),
			'unlabelled'  => $count( $is( WizardImage::UNLABELLED ) ),
			'unsupported' => $count( $is( WizardImage::UNSUPPORTED ) ),
			'open'        => $count( static fn ( array $image ): bool => $image['needs_choice'] ),
			'inspecting'  => $count( static fn ( array $image ): bool => 'pending' === $image['inspection'] ),
			'checking'    => $count( array( self::class, 'is_checking' ) ),
			'checks'      => $count( $check( WizardChecks::RUNNING, WizardChecks::RESULT, WizardChecks::FAILED ) ),
			'shortfall'   => $count( $check( WizardChecks::SHORTFALL ) ),
		);
	}

	/**
	 * @return array{active: bool, terms_url: string}
	 */
	private static function prize_draw(): array {
		$raw  = Config::get()['prize_draw'] ?? array();
		$draw = is_array( $raw ) ? $raw : array();
		return array(
			'active'    => ! empty( $draw['active'] ),
			'terms_url' => esc_url_raw( is_string( $draw['terms_url'] ?? null ) ? $draw['terms_url'] : '' ),
		);
	}
}
