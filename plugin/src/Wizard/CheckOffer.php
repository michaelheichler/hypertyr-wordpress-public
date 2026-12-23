<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

use Hypertyr\Api\ApiError;
use Hypertyr\Connection\Account;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\Quota;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckService;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\AttachmentWrite;

// Because the client only greys out cards, the server decides who spends Quota.
final class CheckOffer {

	public const HOLD = 'hypertyr_quota_hold';

	public function __construct(
		private readonly Account $account,
		private readonly bool $user_can_test,
		private readonly bool $auto_test_setting
	) {}

	/**
	 * @return array{offered: bool, reason: ?string, service: string, remaining: int|float|null, preset: bool}
	 */
	public function view( ?WizardSession $session, bool $preview = false ): array {
		$refusal = $this->refusal();
		return array(
			'offered'   => null === $refusal,
			'reason'    => $refusal,
			'service'   => Connection::service(),
			'remaining' => null === $refusal ? $this->left( $session, ! $preview ) : 0,
			'preset'    => null === $refusal && ( $preview || ( $this->account->can( 'auto_test' ) && $this->auto_test_setting ) ),
		);
	}

	public function left( ?WizardSession $session, bool $refresh = true ): int|float|null {
		$remaining = $refresh ? $this->remaining() : $this->account->quota->remaining();
		if ( null === $remaining ) {
			return null;
		}
		return max( 0, $remaining - ( null === $session ? 0 : WizardChecks::waiting_in( $session ) ) );
	}

	// Because the stored Quota misses a refill or the monthly reset for a day.
	private function remaining(): int|float|null {
		$remaining = $this->account->quota->remaining();
		if ( null === $remaining || $remaining > 0 || null !== $this->refusal() || false !== get_transient( self::HOLD ) ) {
			return $remaining;
		}
		try {
			return Quota::from_array( CheckService::create()->quota() )->remaining();
		} catch ( ApiError ) {
			self::hold();
			return $remaining;
		}
	}

	// Because the wizard polls, one backend failure must not repeat on every poll.
	public static function hold(): void {
		set_transient( self::HOLD, 1, MINUTE_IN_SECONDS );
	}

	// Because a client may ask for more Checks than the Quota left covers.
	public function request( int $attachment_id, int|float|null $left, ?bool $publish = null ): int|float|null {
		if ( WizardChecks::is_requested( $attachment_id ) ) {
			return $left;
		}
		$refusal = $this->refusal() ?? ( null !== $left && $left < 1 ? self::used_up() : null );
		if ( null === $refusal && ! WizardChecks::can_queue( $attachment_id ) ) {
			$refusal = __( 'This image has no Check on offer.', 'hypertyr' );
		}
		if ( null !== $refusal ) {
			WizardImage::keep_open(
				$attachment_id,
				array(
					'code'    => 'check_refused',
					'message' => $refusal,
				)
			);
			return $left;
		}
		$queued = AttachmentWrite::locked(
			$attachment_id,
			static function () use ( $attachment_id, $publish ): bool {
				if ( ! WizardChecks::can_queue( $attachment_id ) || Jobs::test_pending( $attachment_id ) ) {
					return false;
				}
				Certificates::remember_choice( $attachment_id, $publish ?? Certificates::for_new_check( $attachment_id ) );
				WizardImage::keep_open( $attachment_id, null );
				WizardChecks::queue( $attachment_id );
				return true;
			}
		);
		return $queued && null !== $left ? $left - 1 : $left;
	}

	private function refusal(): ?string {
		if ( ! Connection::is_usable() ) {
			return __( 'Checks run through a hypertyr Account.', 'hypertyr' );
		}
		if ( ! $this->user_can_test ) {
			return __( 'The site settings keep Checks for other roles.', 'hypertyr' );
		}
		return $this->account->can( 'tests' ) ? null : ( new ApiError( ApiError::SUBSCRIPTION ) )->user_message();
	}

	private static function used_up(): string {
		return __( 'The Quota for this month has no Checks left.', 'hypertyr' );
	}
}
