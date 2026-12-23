<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Api\Multipart;
use Hypertyr\Connection\Connection;
use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Wizard\WizardChecks;

/**
 * @phpstan-import-type Binding from FileBinding
 * @phpstan-type Receipt array{token: ?string, operation_id: string, binding: Binding, started_at: float|int, site_id: string, id?: string, retry_at?: int, requested_at?: int, probe?: bool, publish_certificate?: bool}
 * @phpstan-type AcceptedReceipt Receipt&array{id: string}
 */
final class CheckSubmission {

	public const META                         = '_hypertyr_check_submission';
	private const RESERVATION_TIMEOUT_SECONDS = 120;
	public const LONGEST_WAIT                 = 5 * MINUTE_IN_SECONDS;
	public const INSTALL                      = 'hypertyr_install_check';

	/**
	 * @param Binding $binding
	 * @return array<int|string, mixed>
	 */
	public static function start( int $id, array $binding, Client $client, ?bool $publish = null, ?string $expected = null ): array {
		$token   = wp_generate_uuid4();
		$receipt = AttachmentWrite::locked( $id, static fn (): array => self::reserve( $id, $token, $binding, $publish, $expected ) );
		if ( is_array( $receipt ) && is_array( $receipt['installed'] ?? null ) ) {
			return $receipt['installed'];
		}
		$validated = self::as_receipt( $receipt );
		if ( null === $validated ) {
			throw AttachmentWrite::busy();
		}
		if ( isset( $validated['id'] ) ) {
			return self::finish( $id, $validated );
		}
		if ( $validated['token'] !== $token ) {
			return self::waiting_view( $validated );
		}
		return self::submit( $id, $validated, $client );
	}

	/**
	 * @param Receipt $receipt
	 * @return array<int|string, mixed>
	 */
	private static function submit( int $id, array $receipt, Client $client ): array {
		$watch = array(
			'operation_id' => $receipt['operation_id'],
			'token'        => $receipt['token'],
		);
		self::schedule( $id, $watch, time() + self::RESERVATION_TIMEOUT_SECONDS + 1 );
		try {
			$test = self::attempt( $id, $receipt, $client );
		} catch ( ApiError $error ) {
			as_unschedule_all_actions( self::INSTALL, array( $id, $watch ), Jobs::GROUP );
			throw $error;
		}
		as_unschedule_all_actions( self::INSTALL, array( $id, $watch ), Jobs::GROUP );
		return $test;
	}

	/**
	 * @param Receipt $receipt
	 * @return array<int|string, mixed>
	 */
	private static function attempt( int $id, array $receipt, Client $client ): array {
		try {
			$backend_id = self::upload( $id, $receipt, $client );
		} catch ( ApiError $error ) {
			$blocked_probe = ApiError::BLOCKED === $error->detail && ! empty( $receipt['probe'] );
			if ( ! $blocked_probe && ! $error->asks_to_wait() ) {
				WizardChecks::refused( $id, $error );
				delete_post_meta( $id, self::META, $receipt );
				throw $error;
			}
			self::release_submission( $id, $receipt, $error );
			return self::waiting_view( $receipt );
		}
		$accepted = array( 'id' => $backend_id ) + $receipt;
		if ( ! self::replace_receipt( $id, $receipt, $accepted ) ) {
			self::schedule( $id, $accepted );
		}
		return self::finish( $id, $accepted );
	}

	/** @param Receipt $receipt */
	private static function upload( int $id, array $receipt, Client $client ): string {
		$headers = array( 'X-Hypertyr-Operation-Id' => $receipt['operation_id'] );
		if ( ! empty( $receipt['probe'] ) ) {
			try {
				return self::send( $client, new Multipart(), $headers );
			} catch ( ApiError $error ) {
				if ( ! self::missing_file( $error ) ) {
					throw $error;
				}
			}
		}
		$binding = $receipt['binding'];
		$path    = $binding['path'];
		$bytes   = is_readable( $path ) ? LocalFiles::read( $path ) : false;
		$form    = new Multipart();
		$intact  = false !== $bytes && hash_equals( $binding['file_hash'], hash( 'sha256', $bytes ) )
			&& FileBinding::unchanged_and_labelled( $id, $binding );
		if ( $intact ) {
			$form->file( basename( $path ), $bytes, (string) wp_get_image_mime( $path ) );
		} elseif ( ! empty( $receipt['probe'] ) ) {
			throw self::image_changed();
		}
		unset( $bytes );
		try {
			return self::send( $client, $form, $headers );
		} catch ( ApiError $error ) {
			// Because accepted operations replay first, a lost file ends here.
			if ( ! $intact && ( ApiError::INTAKE_WAIT === $error->detail || self::missing_file( $error ) ) ) {
				throw self::image_changed();
			}
			throw $error;
		}
	}

	private static function image_changed(): ApiError {
		return new ApiError( 'image_changed', esc_html__( 'The image changed before the Check could start.', 'hypertyr' ), 422 );
	}

	private static function missing_file( ApiError $error ): bool {
		return in_array( $error->status, array( 400, 422 ), true )
			&& in_array( $error->detail, array( 'http_422', 'missing_file', 'file_required' ), true );
	}

	/** @param array<string, string> $headers */
	private static function send( Client $client, Multipart $form, array $headers ): string {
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
		$released = array(
			'token'    => null,
			'probe'    => match ( $error->detail ) {
				ApiError::INTAKE_WAIT, ApiError::RATE_LIMITED => ! empty( $receipt['probe'] ),
				default => true,
			},
			'retry_at' => self::next_attempt( $receipt, $error ),
		) + $receipt;
		if ( self::replace_receipt( $id, $receipt, $released ) ) {
			self::schedule( $id, array( 'operation_id' => $receipt['operation_id'] ), $released['retry_at'] );
		}
	}

	/** @param Receipt $receipt */
	private static function next_attempt( array $receipt, ApiError $error ): int {
		$age  = time() - self::requested_at( $receipt );
		$wait = max( 1, 0 !== $error->retry_after ? $error->retry_after : 10, $age );
		return time() + min( self::LONGEST_WAIT, $wait );
	}

	/** @param Receipt $receipt */
	private static function requested_at( array $receipt ): int {
		return $receipt['requested_at'] ?? (int) $receipt['started_at'];
	}

	public static function is_waiting( int $id ): bool {
		AttachmentState::forget_cached_meta( $id );
		$receipt = self::as_receipt( get_post_meta( $id, self::META, true ) );
		return null !== $receipt;
	}

	/** @return array<int|string, mixed> */
	public static function for_display( int $id ): array {
		$receipt = self::as_receipt( get_post_meta( $id, self::META, true ) );
		if ( null !== $receipt ) {
			return self::waiting_view( $receipt );
		}
		$test = AttachmentState::test( $id );
		if ( array() === $test && WizardChecks::is_requested( $id ) ) {
			return array( 'status' => CheckStatus::Queued->value );
		}
		return $test;
	}

	/**
	 * @param Receipt $receipt
	 * @return array{status: string, started_at: int}
	 */
	private static function waiting_view( array $receipt ): array {
		return array(
			'status'     => CheckStatus::Queued->value,
			'started_at' => self::requested_at( $receipt ),
		);
	}

	/**
	 * @param Binding $binding
	 * @return Receipt|array{installed: array<int|string, mixed>}
	 */
	private static function reserve( int $id, string $token, array $binding, ?bool $publish, ?string $expected ): array {
		if ( null !== $expected ) {
			CheckIdentity::displayed( $id, $expected );
		}
		$receipt = self::as_receipt( get_post_meta( $id, self::META, true ) );
		if ( null !== $receipt ) {
			if ( Connection::account()->site_id !== $receipt['site_id'] ) {
				throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
			}
			if ( isset( $receipt['id'] ) || ( $receipt['retry_at'] ?? 0 ) > time() || ( null !== $receipt['token'] && $receipt['started_at'] + self::RESERVATION_TIMEOUT_SECONDS > microtime( true ) ) ) {
				return $receipt;
			}
			$next = array(
				'token'        => $token,
				'started_at'   => microtime( true ),
				'requested_at' => self::requested_at( $receipt ),
				'probe'        => null !== $receipt['token'] || ( $receipt['probe'] ?? ! isset( $receipt['retry_at'] ) ),
			) + $receipt;
			if ( ! self::replace_receipt( $id, $receipt, $next ) ) {
				throw AttachmentWrite::busy();
			}
			return $next;
		}
		$current = AttachmentState::test( $id );
		if ( empty( $current['stale'] ) && CheckStatus::of( $current )?->is_pending() && ( empty( $current['file_hash'] ) || $current['file_hash'] === $binding['file_hash'] ) ) {
			return array( 'installed' => $current );
		}
		if ( null !== $expected && Jobs::test_pending( $id ) ) {
			throw AttachmentWrite::busy();
		}
		if ( array() === $current && WizardChecks::is_requested( $id ) ) {
			if ( null !== $expected ) {
				throw AttachmentWrite::busy();
			}
			$publish = Certificates::wants_publication( $id );
		}
		$receipt = array(
			'token'               => $token,
			'operation_id'        => wp_generate_uuid4(),
			'binding'             => $binding,
			'started_at'          => microtime( true ),
			'requested_at'        => time(),
			'site_id'             => Connection::account()->site_id,
			'publish_certificate' => $publish ?? Certificates::for_new_check( $id ),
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

	/** @param array{operation_id: string, token?: ?string}|AcceptedReceipt $operation */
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
		if ( null === $receipt || $receipt['operation_id'] !== $operation_id || ( isset( $operation['token'] ) && $operation['token'] !== $receipt['token'] ) ) {
			return;
		}
		if ( isset( $receipt['id'] ) ) {
			self::finish( $id, $receipt );
			return;
		}
		$step = array( 'test' => array( 'publish_certificate' => $receipt['publish_certificate'] ?? Certificates::wants_publication( $id ) ) );
		if ( ! $account->can( 'tests' ) || 'free' === $account->tier || $account->site_id !== $receipt['site_id'] ) {
			$error = new ApiError( esc_html( ApiError::SUBSCRIPTION ) );
			WizardChecks::refused( $id, $error );
			StepFailures::record_job( $id, $step, $error->user_message() );
			delete_post_meta( $id, self::META, $receipt );
			return;
		}
		$due = null === $receipt['token'] ? ( $receipt['retry_at'] ?? 0 ) : (int) ceil( $receipt['started_at'] ) + self::RESERVATION_TIMEOUT_SECONDS;
		if ( $due > time() ) {
			self::schedule( $id, array( 'operation_id' => $operation_id ), $due );
			return;
		}
		$next = array(
			'token'        => wp_generate_uuid4(),
			'started_at'   => microtime( true ),
			'requested_at' => self::requested_at( $receipt ),
			'probe'        => null !== $receipt['token'] || ( $receipt['probe'] ?? ! isset( $receipt['retry_at'] ) ),
		) + $receipt;
		if ( ! self::replace_receipt( $id, $receipt, $next ) ) {
			return;
		}
		try {
			$test = self::submit( $id, $next, Connection::client() );
			if ( isset( $test['id'] ) ) {
				CheckService::sync_quota();
			}
		} catch ( ApiError $error ) {
			StepFailures::record_job( $id, $step, $error->user_message() );
			throw $error;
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
		if ( ! is_array( $receipt ) || ( $receipt['token'] ?? null ) !== $accepted['token'] || ( $receipt['operation_id'] ?? null ) !== $accepted['operation_id'] ) {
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
			if ( isset( $accepted['publish_certificate'] ) ) {
				Certificates::remember_choice( $id, $accepted['publish_certificate'] );
			}
			Jobs::cancel_certify_retry( $id );
			delete_post_meta( $id, WizardChecks::OWNER_OVERRIDE_META );
			EventQueue::record( 'test_started', (string) AttachmentState::applied_kind( $id ), $current['file_hash'] );
		}
		Jobs::schedule_poll( $id, 10 );
		if ( 'test' === ( StepFailures::stored( $id )['kind'] ?? '' ) ) {
			StepFailures::clear( $id );
		}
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
			|| ! is_string( $raw['operation_id'] ?? null ) || '' === $raw['operation_id']
			|| ( array_key_exists( 'publish_certificate', $raw ) && ! is_bool( $raw['publish_certificate'] ) )
			|| ( array_key_exists( 'probe', $raw ) && ! is_bool( $raw['probe'] ) )
			|| ! ( is_float( $raw['started_at'] ?? null ) || is_int( $raw['started_at'] ?? null ) )
			|| ! is_string( $raw['site_id'] ?? null )
			|| ! self::is_binding( $raw['binding'] ?? null )
		) {
			return null;
		}
		if ( array_key_exists( 'id', $raw ) && ! is_string( $raw['id'] ) ) {
			return null;
		}
		foreach ( array( 'retry_at', 'requested_at' ) as $time ) {
			if ( array_key_exists( $time, $raw ) && ! is_int( $raw[ $time ] ) ) {
				return null;
			}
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
