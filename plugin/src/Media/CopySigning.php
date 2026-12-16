<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\RetryWindow;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\LabelError;
use Hypertyr\Wizard\AttachmentLock;

// Serializes the signing of one image's download copies, because their uploads run outside the 60 second write lease.
final class CopySigning {

	private const LOCK  = 'copy_signing';
	private const LEASE = 900;

	private ?string $reason  = null;
	private int $retry_after = 0;
	/** @var array<string, ?string>|null */
	private ?array $published = null;

	private function __construct( public readonly int $id, private readonly string $token, private readonly int $deadline ) {}

	/**
	 * @param array<string, ?string> $names
	 * @param callable(self): void   $sign
	 */
	public static function run( int $id, array $names, callable $sign, bool $staging = false ): void {
		if ( ! AttachmentLock::claim( $id, self::LOCK, self::LEASE ) ) {
			if ( $staging ) {
				throw AttachmentWrite::busy();
			}
			$busy = new self( $id, '', 0 );
			$busy->defer( AttachmentWrite::busy()->getMessage(), 0 );
			Jobs::settle_copy_signing( $names, $busy );
			return;
		}
		$token = AttachmentLock::token( $id, self::LOCK );
		try {
			self::attempt( $id, $token, $names, $sign, $staging );
		} finally {
			AttachmentLock::release( $id, self::LOCK, $token );
		}
	}

	/** @param array<string, ?string> $names */
	private static function attempt( int $id, string $token, array $names, callable $sign, bool $staging ): void {
		AttachmentState::forget_cached_meta( $id );
		$window = new RetryWindow( Jobs::RETRY_WATERMARK, $id, $names[ DownloadRendition::FILE ] ?? '' );
		$run    = new self( $id, $token, $staging ? $window->deadline() : ( $window->open_attempt() ?? 0 ) );
		if ( $staging ) {
			$sign( $run );
			if ( null !== $run->reason() ) {
				$window->open_attempt();
			}
		} else {
			$run->guarded( $sign );
		}
		$published = $run->published ?? $names;
		$window->follow( $published[ DownloadRendition::FILE ] ?? '' );
		Jobs::settle_copy_signing( $published, $run );
	}

	/** @param array<string, ?string> $names */
	public function after_publication( array $names, DownloadSigner $signer ): void {
		$this->published = $names;
		$this->guarded( static fn () => $signer->sign_sizes() );
	}

	public function reason(): ?string {
		return $this->reason;
	}

	public function retry_after(): int {
		return $this->retry_after;
	}

	public function defer( string $reason, int $retry_after ): void {
		if ( '' !== $reason || null === $this->reason ) {
			$this->reason = $reason;
		}
		$this->retry_after = max( $this->retry_after, $retry_after );
	}

	// Because D20 allows no transfer after the one-hour window, a closed window defers without a reason of its own.
	public function may_transfer(): bool {
		$this->assert_owned();
		if ( time() < $this->deadline ) {
			return true;
		}
		$this->defer( '', 0 );
		return false;
	}

	public function assert_owned(): void {
		if ( ! AttachmentLock::owns( $this->id, self::LOCK, $this->token, self::LEASE ) ) {
			throw AttachmentWrite::busy();
		}
	}

	// Because a reply belongs to the bytes that were sent, a copy changed since then waits for the next run.
	public function assert_unchanged( string $path, string $hash ): void {
		$this->assert_owned();
		if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $hash ) {
			throw AttachmentWrite::busy();
		}
	}

	private function guarded( callable $sign ): void {
		try {
			$sign( $this );
		} catch ( LabelError $error ) {
			if ( AttachmentWrite::BUSY !== $error->reason ) {
				throw $error;
			}
			$this->defer( $error->getMessage(), 0 );
		} catch ( ApiError $error ) {
			if ( ! $error->is_transient() ) {
				throw $error;
			}
			$this->defer( $error->user_message(), $error->retry_after );
		}
	}
}
