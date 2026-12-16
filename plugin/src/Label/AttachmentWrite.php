<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Check\Certificates;
use Hypertyr\Check\FileBinding;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Wizard\AttachmentLock;

/**
 * @phpstan-import-type Binding from FileBinding
 * @phpstan-type Snapshot array{label: ?LabelState, check: array<int|string, mixed>, certificate: ?string, version: string, binding: Binding}
 * @phpstan-type LeaseValues array{0: string, 1: string, 2: string, 3: int}
 */
final class AttachmentWrite {

	public const BUSY             = 'label_busy';
	private const LOCK            = 'label_write';
	private const LEASE_SECONDS   = 60;
	private const FILE_LOCK_SLOTS = 256;

	/**
	 * @var array<string, int>
	 */
	private static array $file_locks = array();

	private static function lock_path( int $id ): string {
		$site = substr( hash( 'sha256', ABSPATH . '|' . (string) get_current_blog_id() ), 0, 12 );
		return trailingslashit( get_temp_dir() ) . 'hypertyr-write-' . $site . '-' . ( $id % self::FILE_LOCK_SLOTS ) . '.lock';
	}

	/**
	 * @template T
	 * @param callable(): T $read
	 * @return T
	 */
	public static function read( int $id, callable $read ): mixed {
		$file = self::open_lock( self::lock_path( $id ), false );
		try {
			AttachmentState::forget_cached_meta( $id );
			return $read();
		} finally {
			$file->flock( LOCK_UN );
		}
	}

	/**
	 * @template T
	 * @param callable(callable(): void): T $write
	 * @return T
	 */
	// Because the database lease can expire before the file lock is released.
	public static function locked( int $id, callable $write ): mixed {
		$path = self::lock_path( $id );
		if ( isset( self::$file_locks[ $path ] ) ) {
			throw self::busy();
		}
		$file                      = self::open_lock( $path, true );
		self::$file_locks[ $path ] = $id;
		try {
			return self::under_lease( $id, $write );
		} finally {
			unset( self::$file_locks[ $path ] );
			$file->flock( LOCK_UN );
		}
	}

	private static function open_lock( string $path, bool $exclusive ): \SplFileObject {
		try {
			$file = new \SplFileObject( $path, 'c' );
		} catch ( \RuntimeException ) {
			throw self::busy();
		}
		if ( ! $file->flock( $exclusive ? ( LOCK_EX | LOCK_NB ) : ( LOCK_SH | LOCK_NB ) ) ) {
			throw self::busy();
		}
		return $file;
	}

	/**
	 * @template T
	 * @param callable(callable(): void): T $write
	 * @return T
	 */
	private static function under_lease( int $id, callable $write ): mixed {
		if ( ! AttachmentLock::claim( $id, self::LOCK, self::LEASE_SECONDS ) ) {
			throw self::busy();
		}
		$token        = AttachmentLock::token( $id, self::LOCK );
		$assert_owned = static function () use ( $id, $token ): void {
			if ( ! AttachmentLock::owns( $id, self::LOCK, $token, self::LEASE_SECONDS ) ) {
				throw self::busy();
			}
		};
		try {
			AttachmentState::forget_cached_meta( $id );
			return $write( $assert_owned );
		} finally {
			AttachmentLock::release( $id, self::LOCK, $token );
		}
	}

	private static function assert_owned( int $id ): void {
		if ( ( self::$file_locks[ self::lock_path( $id ) ] ?? null ) !== $id || ! AttachmentLock::owns( $id, self::LOCK, AttachmentLock::token( $id, self::LOCK ), self::LEASE_SECONDS ) ) {
			throw self::busy();
		}
	}

	/**
	 * @return LeaseValues
	 */
	public static function lease_values( int $id ): array {
		global $wpdb;
		self::assert_owned( $id );
		$token = AttachmentLock::token( $id, self::LOCK );
		return array( $wpdb->options, AttachmentLock::name( $id, self::LOCK ), $token, (int) $token + self::LEASE_SECONDS );
	}

	/**
	 * @param array<int|string, mixed> $check
	 */
	public static function store_check( int $id, array $check ): void {
		LabelPublication::save( $id, array( AttachmentState::TEST_META => $check ), static fn () => self::assert_owned( $id ) );
	}

	/**
	 * @param array<int|string, mixed>      $meta
	 * @param array<int|string, mixed>|null $check
	 */
	public static function install_render( int $id, array $meta, ?array $check ): void {
		self::assert_owned( $id );
		AttachmentState::forget_cached_meta( $id );
		if ( null !== $check && AttachmentState::test( $id ) !== $check ) {
			throw new CopyChanged();
		}
		update_post_meta( $id, '_wp_attachment_metadata', $meta );
	}

	public static function leased_elsewhere( int $id ): bool {
		return AttachmentLock::held_elsewhere( $id, self::LOCK, self::LEASE_SECONDS );
	}

	/**
	 * @return Snapshot
	 */
	public static function snapshot( int $id, ?string $expected_version = null ): array {
		return self::locked(
			$id,
			static function () use ( $id, $expected_version ): array {
				self::validate_version( $id, $expected_version );
				return array(
					'label'       => AttachmentState::label_state( $id ),
					'check'       => AttachmentState::test( $id ),
					'certificate' => Certificates::active_id( $id ),
					'version'     => RenderVersion::get( $id ),
					'binding'     => FileBinding::capture( $id ),
				);
			}
		);
	}

	public static function validate_version( int $id, ?string $expected_version ): void {
		if ( null !== $expected_version && RenderVersion::get( $id ) !== $expected_version ) {
			throw new CopyChanged();
		}
	}

	public static function busy(): LabelError {
		return new LabelError( self::BUSY, esc_html__( 'Another operation is updating this image. The change can be retried when it finishes.', 'hypertyr' ) );
	}

	/**
	 * @param Snapshot                      $snapshot
	 * @param array<int|string, mixed>|null $check
	 */
	public static function validate( int $id, array $snapshot, ?array $check = null ): void {
		AttachmentState::forget_cached_meta( $id );
		self::validate_version( $id, $snapshot['version'] );
		$current = AttachmentState::label_state( $id );
		if ( $current?->to_array() !== $snapshot['label']?->to_array() ) {
			throw new CopyChanged();
		}
		if ( ! FileBinding::unchanged( $id, $snapshot['binding'] ) ) {
			throw new LabelError( 'file_changed', esc_html__( 'The image changed. Label it again before checking it.', 'hypertyr' ) );
		}
		if ( null !== $check && AttachmentState::test( $id ) !== $check ) {
			throw new CopyChanged();
		}
	}
}
