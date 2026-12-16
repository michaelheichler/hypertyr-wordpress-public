<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Api\Multipart;
use Hypertyr\Connection\Connection;
use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Wizard\WizardChecks;

/**
 * @phpstan-import-type Binding from FileBinding
 * @phpstan-type Receipt array{token: ?string, operation_id: string, binding: Binding, started_at: float|int, site_id: string, id?: string, retry_at?: int}
 * @phpstan-type AcceptedReceipt array{id: string, token: ?string, operation_id: string, binding: Binding, started_at: float|int, site_id: string, retry_at?: int}
 */
final class CheckSubmission {

	private const META                        = '_hypertyr_check_submission';
	private const RESERVATION_TIMEOUT_SECONDS = 120;
	public const INSTALL                      = 'hypertyr_install_check';

	/**
	 * @param Binding $binding
	 * @return array<int|string, mixed>
	 */
	public static function start( int $id, array $binding, Client $client ): array {
		$token   = wp_generate_uuid4();
		$receipt = AttachmentWrite::locked( $id, static fn (): array => self::reserve( $id, $token, $binding ) );
		if ( is_array( $receipt ) && is_array( $receipt['installed'] ?? null ) ) {
			return $receipt['installed'];
		}
		$validated = self::as_receipt( $receipt );
		if ( null === $validated ) {
			throw AttachmentWrite::busy();
		}
		return $validated['token'] === $token ? self::submit( $id, $validated, $client ) : self::finish( $id, $validated );
	}

	/**
	 * @param Receipt $receipt
	 * @return array<int|string, mixed>
	 */
	private static function submit( int $id, array $receipt, Client $client ): array {
		try {
			$backend_id = self::upload( $receipt, $client );
		} catch ( ApiError $error ) {
			self::release_submission( $id, $receipt, $error );
			throw $error;
		}
		$accepted = array( 'id' => $backend_id ) + $receipt;
		if ( ! self::replace_receipt( $id, $receipt, $accepted ) ) {
			self::schedule( $id, $accepted );
		}
		return self::finish( $id, $accepted );
	}

	/** @param Receipt $receipt */
	private static function upload( array $receipt, Client $client ): string {
		$binding = $receipt['binding'];
		$path    = $binding['path'];
		$bytes   = is_readable( $path ) ? LocalFiles::read( $path ) : false;
		$form    = new Multipart();
		if ( false !== $bytes && hash_equals( $binding['file_hash'], hash( 'sha256', $bytes ) ) ) {
			$form->file( basename( $path ), $bytes, (string) wp_get_image_mime( $path ) );
		}
		unset( $bytes );
		$headers  = array( 'X-Hypertyr-Operation-Id' => $receipt['operation_id'] );
		$response = $client->decode( $client->post_multipart( '/api/verifications', $form, $headers ) );
		$raw_id   = $response['id'] ?? null;
		$id       = is_string( $raw_id ) ? sanitize_text_field( $raw_id ) : '';
		if ( '' === $id ) {
			throw new ApiError( esc_html( ApiError::SERVER ), esc_html__( 'The hypertyr service did not confirm the Check.', 'hypertyr' ) );
		}
		return $id;
	}

	/** @param Receipt $receipt */
	private static function release_submission( int $id, array $receipt, ApiError $error ): void {
		if ( $error->status >= 400 && $error->status < 500 && ! $error->is_transient() ) {
			delete_post_meta( $id, self::META, $receipt );
			return;
		}
		$released = array( 'token' => null ) + $receipt;
		unset( $released['retry_at'] );
		if ( $error->is_held_operation() ) {
			$released['retry_at'] = time() + min( 300, max( 1, 0 !== $error->retry_after ? $error->retry_after : 10 ) );
		}
		if ( self::replace_receipt( $id, $receipt, $released ) && isset( $released['retry_at'] ) ) {
			self::schedule( $id, array( 'operation_id' => $receipt['operation_id'] ), $released['retry_at'] );
		}
	}

	/**
	 * @param Binding $binding
	 * @return Receipt|array{installed: array<int|string, mixed>}
	 */
	private static function reserve( int $id, string $token, array $binding ): array {
		$receipt = self::as_receipt( get_post_meta( $id, self::META, true ) );
		if ( null !== $receipt ) {
			if ( isset( $receipt['id'] ) || ( $receipt['retry_at'] ?? 0 ) > time() || ( null !== $receipt['token'] && $receipt['started_at'] + self::RESERVATION_TIMEOUT_SECONDS > microtime( true ) ) ) {
				return $receipt;
			}
			$next = array(
				'token'      => $token,
				'started_at' => microtime( true ),
			) + $receipt;
			if ( ! self::replace_receipt( $id, $receipt, $next ) ) {
				throw AttachmentWrite::busy();
			}
			return $next;
		}
		$current = AttachmentState::test( $id );
		if ( empty( $current['stale'] ) && ( $current['file_hash'] ?? null ) === $binding['file_hash'] && CheckStatus::of( $current )?->is_pending() ) {
			return array( 'installed' => $current );
		}
		$receipt = array(
			'token'        => $token,
			'operation_id' => wp_generate_uuid4(),
			'binding'      => $binding,
			'started_at'   => microtime( true ),
			'site_id'      => Connection::account()->site_id,
		);
		if ( ! add_post_meta( $id, self::META, $receipt, true ) ) {
			throw AttachmentWrite::busy();
		}
		return $receipt;
	}

	/**
	 * @param Receipt $expected
	 * @param Receipt $next
	 */
	private static function replace_receipt( int $id, array $expected, array $next ): bool {
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s',
				$wpdb->postmeta,
				maybe_serialize( $next ),
				$id,
				self::META,
				maybe_serialize( $expected )
			)
		);
		AttachmentState::forget_cached_meta( $id );
		return 1 === $changed;
	}

	/**
	 * @param Receipt $accepted
	 * @return array<int|string, mixed>
	 */
	private static function finish( int $id, array $accepted ): array {
		if ( ! isset( $accepted['id'] ) || '' === $accepted['id'] ) {
			throw AttachmentWrite::busy();
		}
		try {
			$installed = AttachmentWrite::locked( $id, static fn (): array => self::install( $id, $accepted ) );
			return is_array( $installed ) ? $installed : AttachmentState::test( $id );
		} catch ( LabelError $error ) {
			if ( AttachmentWrite::BUSY !== $error->reason ) {
				throw $error;
			}
			self::schedule( $id, $accepted );
			return self::queued( $accepted );
		}
	}

	/** @param array{operation_id: string}|AcceptedReceipt $operation */
	private static function schedule( int $id, array $operation, ?int $at = null ): void {
		$args = array( $id, $operation );
		if ( ! Jobs::pending( self::INSTALL, $args ) && ! as_schedule_single_action( $at ?? time() + 10, self::INSTALL, $args, Jobs::GROUP ) ) {
			throw AttachmentWrite::busy();
		}
	}

	/** @param array<int|string, mixed> $operation */
	public static function retry( int $id, array $operation ): void {
		if ( isset( $operation['id'] ) ) {
			$accepted = self::as_receipt( $operation );
			if ( null !== $accepted ) {
				self::finish( $id, $accepted );
			}
			return;
		}
		$operation_id = is_string( $operation['operation_id'] ?? null ) ? $operation['operation_id'] : '';
		if ( '' === $operation_id ) {
			return;
		}
		AttachmentState::forget_cached_meta( $id );
		$receipt = self::as_receipt( get_post_meta( $id, self::META, true ) );
		$account = Connection::effective_account();
		if ( null === $receipt || ! isset( $receipt['retry_at'] ) || $receipt['operation_id'] !== $operation_id || null !== $receipt['token'] || isset( $receipt['id'] ) ) {
			return;
		}
		if ( ! $account->can( 'tests' ) || 'free' === $account->tier || $account->site_id !== $receipt['site_id'] ) {
			return;
		}
		if ( $receipt['retry_at'] > time() ) {
			self::schedule( $id, array( 'operation_id' => $operation_id ), $receipt['retry_at'] );
			return;
		}
		$next = array(
			'token'      => wp_generate_uuid4(),
			'started_at' => microtime( true ),
		) + $receipt;
		if ( ! self::replace_receipt( $id, $receipt, $next ) ) {
			return;
		}
		try {
			self::submit( $id, $next, Connection::client() );
		} catch ( ApiError $error ) {
			if ( ! $error->is_held_operation() ) {
				throw $error;
			}
		}
	}

	/**
	 * @param AcceptedReceipt $accepted
	 * @return array{id: string, status: string, started_at: float|int, file_hash: string, unlabelled_hash: string}
	 */
	private static function queued( array $accepted ): array {
		return array(
			'id'                         => $accepted['id'],
			'status'                     => CheckStatus::Queued->value,
			'started_at'                 => $accepted['started_at'],
			'file_hash'                  => $accepted['binding']['file_hash'],
			FileBinding::UNLABELLED_HASH => $accepted['binding'][ FileBinding::UNLABELLED_HASH ],
		);
	}

	/**
	 * @param AcceptedReceipt $accepted
	 * @return array<int|string, mixed>
	 */
	private static function install( int $id, array $accepted ): array {
		$receipt = get_post_meta( $id, self::META, true );
		$current = AttachmentState::test( $id );
		if ( ! is_array( $receipt ) || ( $receipt['token'] ?? null ) !== $accepted['token'] ) {
			return $current;
		}
		if ( ( $current['id'] ?? null ) !== $accepted['id'] ) {
			$current = self::queued( $accepted );
			if ( WizardChecks::is_requested( $id ) && get_post_meta( $id, WizardChecks::OWNER_OVERRIDE_META, true ) ) {
				$current['owner_override']     = true;
				$current['owner_before_start'] = true;
			}
			if ( ! FileBinding::unchanged_and_labelled( $id, $accepted['binding'] ) ) {
				$current['stale'] = true;
			}
			AttachmentWrite::store_check( $id, $current );
			AttachmentState::forget_cached_meta( $id );
			if ( AttachmentState::test( $id ) !== $current ) {
				throw AttachmentWrite::busy();
			}
			Jobs::cancel_certify_retry( $id );
			delete_post_meta( $id, WizardChecks::OWNER_OVERRIDE_META );
			EventQueue::record( 'test_started', (string) AttachmentState::applied_kind( $id ), $current['file_hash'] );
		}
		Jobs::schedule_poll( $id, 10 );
		delete_post_meta( $id, self::META, $receipt );
		return $current;
	}

	/** @return Receipt|null */
	private static function as_receipt( mixed $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		if (
			! array_key_exists( 'token', $raw ) || ( null !== $raw['token'] && ! is_string( $raw['token'] ) )
			|| ! is_string( $raw['operation_id'] ?? null )
			|| ! ( is_float( $raw['started_at'] ?? null ) || is_int( $raw['started_at'] ?? null ) )
			|| ! is_string( $raw['site_id'] ?? null )
			|| ! self::is_binding( $raw['binding'] ?? null )
		) {
			return null;
		}
		if ( array_key_exists( 'id', $raw ) && ! is_string( $raw['id'] ) ) {
			return null;
		}
		if ( array_key_exists( 'retry_at', $raw ) && ! is_int( $raw['retry_at'] ) ) {
			return null;
		}
		return $raw;
	}

	/** @phpstan-assert-if-true Binding $value */
	private static function is_binding( mixed $value ): bool {
		return is_array( $value )
			&& is_string( $value['path'] ?? null )
			&& is_string( $value['served_path'] ?? null )
			&& is_string( $value['file_hash'] ?? null )
			&& is_string( $value[ FileBinding::UNLABELLED_HASH ] ?? null )
			&& is_string( $value['served_hash'] ?? null );
	}
}
