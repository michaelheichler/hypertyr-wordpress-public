<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Rights;
use Hypertyr\Check\Certificates;
use Hypertyr\Connection\Connection;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\ImageFiles;
use Hypertyr\Media\IssuedCredentials;
use Hypertyr\Support\LocalFiles;
use Hypertyr\Support\Settings;

/**
 * @phpstan-type RunConfig array{attachment_id: int, state: LabelState, use_cert: bool, certificate_id: ?string, training_optout: bool, original: string, source_hash: string, role: string, cred_kind: string}
 * @phpstan-type SignedMeta array{cred_id: string, signed_file_hash: string, signed_at: string, fingerprint: string}
 * @phpstan-type SwapSpec array{stage: string, recovery: string, before_hash: string, signed_hash: string, target_mode: ?int}
 * @phpstan-type CommitSpec array{recovery: string, file_role: string, before_hash: string, signed: SignedMeta, target_mode: ?int}
 */
final class SizeSigner {

	public const MIN_LONG_EDGE = 300;

	public static function register(): void {
		add_filter( 'wp_generate_attachment_metadata', array( self::class, 'on_generate_metadata' ), 20, 2 );
	}

	/**
	 * @param array<string, mixed> $metadata
	 * @return array<string, mixed>
	 */
	public static function on_generate_metadata( array $metadata, int $attachment_id ): array {
		if ( ImageFiles::is_regenerating( $attachment_id ) || ! AttachmentState::is_supported_image( $attachment_id ) ) {
			return $metadata;
		}
		$state = AttachmentState::label_state( $attachment_id );
		if ( null === $state ) {
			return $metadata;
		}
		$certificate_id = Placement::from_array( $state->placement )->is_checked()
			? ( Certificates::active_id( $attachment_id ) ?? Certificates::linked_id( $attachment_id ) )
			: null;
		self::sign_generated_sizes( $attachment_id, $state, $certificate_id, $metadata );
		return $metadata;
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 * @return array<string, string>
	 */
	public static function eligible_files( int $attachment_id, ?array $metadata = null ): array {
		$attached = (string) get_attached_file( $attachment_id, true );
		if ( '' === $attached || ! is_file( $attached ) ) {
			return array();
		}
		$unscaled = ImageFiles::unscaled_original( $attachment_id );
		$meta     = $metadata ?? (array) wp_get_attachment_metadata( $attachment_id, true );
		$dir      = dirname( $attached );
		$files    = array();
		if ( ! C2paStore::same_file( $attached, $unscaled ) ) {
			$edge = max( self::int_val( $meta['width'] ?? 0 ), self::int_val( $meta['height'] ?? 0 ) );
			if ( 0 === $edge || $edge >= self::MIN_LONG_EDGE ) {
				$files['size:scaled'] = $attached;
			}
		}
		$sizes = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array();
		foreach ( $sizes as $size_name => $info ) {
			if ( ! is_array( $info ) || ! is_string( $info['file'] ?? null ) || '' === $info['file'] ) {
				continue;
			}
			if ( max( self::int_val( $info['width'] ?? 0 ), self::int_val( $info['height'] ?? 0 ) ) < self::MIN_LONG_EDGE ) {
				continue;
			}
			$candidate = $dir . '/' . basename( $info['file'] );
			if ( ! C2paStore::same_file( $candidate, $unscaled ) && is_file( $candidate ) ) {
				$files[ 'size:' . sanitize_key( (string) $size_name ) ] = $candidate;
			}
		}
		return $files;
	}

	/**
	 * @param array<string, mixed>|null $metadata
	 */
	public static function sign_generated_sizes( int $attachment_id, LabelState $state, ?string $certificate_id = null, ?array $metadata = null ): int {
		$use_cert = null !== $certificate_id && '' !== trim( $certificate_id );
		if ( $use_cert ? ! Connection::is_usable() : ! C2paEmbedder::declarations_enabled() ) {
			return 0;
		}
		if ( ! $use_cert && Placement::from_array( array( 'kind' => $state->kind->value ) + $state->placement )->is_checked() ) {
			return 0;
		}
		$files  = self::eligible_files( $attachment_id, $metadata );
		$config = array() !== $files ? self::build_config( $attachment_id, $state, $certificate_id ) : null;
		if ( null === $config ) {
			return 0;
		}
		$signed_n = 0;
		foreach ( $files as $file_role => $target ) {
			if ( C2paStore::same_file( $target, $config['original'] ) || ! is_file( $target ) ) {
				continue;
			}
			$lock = C2paStore::with_lock( 'size-sign', $target, static fn (): bool => self::sign_single_target( $config, $file_role, $target ) );
			if ( true === $lock['value'] ) {
				++$signed_n;
			}
		}
		return $signed_n;
	}

	/**
	 * @return RunConfig|null
	 */
	private static function build_config( int $attachment_id, LabelState $state, ?string $certificate_id ): ?array {
		$original = ImageFiles::unscaled_original( $attachment_id );
		if ( '' !== $original && is_file( $original ) ) {
			$orig_check = C2paStore::inspect_original( $original );
			if ( in_array( $orig_check['status'], array( C2paContainer::STATUS_OVERSIZED, C2paContainer::STATUS_MALFORMED ), true ) ) {
				return null;
			}
		}
		$rights   = Rights::ensure( $attachment_id );
		$raw_role = Settings::get( 'declarant_role' );
		$role     = is_string( $raw_role ) && in_array( $raw_role, Settings::DECLARANT_ROLES, true ) ? $raw_role : Settings::DECLARANT_CREATOR;
		$use_cert = null !== $certificate_id && '' !== trim( $certificate_id );
		return array(
			'attachment_id'   => $attachment_id,
			'state'           => $state,
			'use_cert'        => $use_cert,
			'certificate_id'  => $use_cert ? $certificate_id : null,
			'training_optout' => (bool) $rights['ai_training_optout'],
			'original'        => $original,
			'source_hash'     => '' !== $original && is_file( $original ) ? (string) hash_file( 'sha256', $original ) : '',
			'role'            => $role,
			'cred_kind'       => $use_cert ? IssuedCredentials::KIND_CERT : IssuedCredentials::KIND_DECLARATION,
		);
	}

	/**
	 * @param RunConfig $config
	 */
	private static function sign_single_target( array $config, string $file_role, string $target ): bool {
		$raw = is_file( $target ) && is_readable( $target ) ? LocalFiles::read( $target ) : false;
		if ( ! is_string( $raw ) || strlen( $raw ) < 12 ) {
			return false;
		}
		$before_hash = hash( 'sha256', $raw );
		$info        = C2paContainer::inspect_bytes( $raw );
		if ( ! self::can_replace_target( $config, $file_role, array( $raw, $before_hash, $info ) ) ) {
			return false;
		}
		$perms       = fileperms( $target );
		$target_mode = false !== $perms ? ( $perms & 0777 ) : null;
		$recovery    = C2paStore::prepare_recovery_copy( $target, $raw );
		if ( null === $recovery ) {
			return false;
		}
		return self::run_with_recovery( $config, $target, array( $raw, $file_role, $info['status'], $before_hash, $recovery, $target_mode ) );
	}

	/**
	 * @param RunConfig                                                           $config
	 * @param array{0: string, 1: string, 2: string, 3: string, 4: string, 5: ?int} $context
	 */
	private static function run_with_recovery( array $config, string $target, array $context ): bool {
		[ $raw, $file_role, $status, $before_hash, $recovery, $target_mode ] = $context;
		$stage           = C2paStore::temp_path_for( $target );
		$retain_recovery = false;
		try {
			$signed = self::stage_and_sign( $config, $stage, array( $raw, $file_role, $status ) );
			if ( null === $signed ) {
				return false;
			}
			$swap_spec       = self::swap_spec( $stage, $recovery, array( $before_hash, $signed['signed_file_hash'], $target_mode ) );
			$swap            = self::swap_target( $config, $target, $swap_spec );
			$retain_recovery = $swap['retain_recovery'];
			if ( ! $swap['ok'] ) {
				return false;
			}
			$commit_spec     = self::commit_spec( $recovery, $signed, array( $file_role, $before_hash, $target_mode ) );
			$commit          = self::commit_credential( $config, $target, $commit_spec );
			$retain_recovery = $commit['retain_recovery'];
			return $commit['ok'];
		} finally {
			C2paStore::delete_temp( $stage );
			$retain_recovery ? null : C2paStore::delete_temp( $recovery );
		}
	}

	/**
	 * @param array{0: string, 1: string, 2: ?int} $meta
	 * @return SwapSpec
	 */
	private static function swap_spec( string $stage, string $recovery, array $meta ): array {
		return array(
			'stage'       => $stage,
			'recovery'    => $recovery,
			'before_hash' => $meta[0],
			'signed_hash' => $meta[1],
			'target_mode' => $meta[2],
		);
	}

	/**
	 * @param SignedMeta                           $signed
	 * @param array{0: string, 1: string, 2: ?int} $meta
	 * @return CommitSpec
	 */
	private static function commit_spec( string $recovery, array $signed, array $meta ): array {
		return array(
			'recovery'    => $recovery,
			'file_role'   => $meta[0],
			'before_hash' => $meta[1],
			'signed'      => $signed,
			'target_mode' => $meta[2],
		);
	}

	/**
	 * @param RunConfig                                                                                                                  $config
	 * @param array{0: string, 1: string, 2: array{status: string, mime: ?string, raw_store: string, c2pa_ranges: list<array{0: int, 1: int}>}} $state
	 */
	private static function can_replace_target( array $config, string $file_role, array $state ): bool {
		[ $raw, $before_hash, $info ] = $state;
		if ( in_array( $info['status'], array( C2paContainer::STATUS_OVERSIZED, C2paContainer::STATUS_MALFORMED ), true ) ) {
			return false;
		}
		if ( C2paContainer::STATUS_VALID === $info['status'] && ! self::is_known_hypertyr_target( $config['attachment_id'], $file_role, array( $before_hash, $info['raw_store'] ) ) ) {
			return false;
		}
		return ! self::already_signed_on_disk( $config, $file_role, array( $raw, $before_hash, $info['mime'] ) );
	}

	/**
	 * @param RunConfig                              $config
	 * @param array{0: string, 1: string, 2: string} $meta
	 * @return SignedMeta|null
	 */
	private static function stage_and_sign( array $config, string $stage, array $meta ): ?array {
		[ $raw, $file_role, $status ] = $meta;
		if ( ! C2paStore::write_verified_temp( $stage, $raw ) ) {
			return null;
		}
		if ( C2paContainer::STATUS_VALID === $status && ! C2paEmbedder::strip_existing_c2pa( $stage ) ) {
			return null;
		}
		$prepared = C2paEmbedder::prepare( $stage );
		if ( null === $prepared ) {
			return null;
		}
		$fingerprint = self::fingerprint_for( $config, $file_role, $prepared['asset_sha256'] );
		$result      = $config['use_cert']
			? C2paEmbedder::sign_and_embed_certificate( $config['attachment_id'], (string) $config['certificate_id'], $stage, $config['training_optout'] )
			: C2paEmbedder::sign_and_embed( $config['attachment_id'], $stage, $config['state']->kind, $config['training_optout'] );
		if ( ! is_array( $result ) ) {
			return null;
		}
		$cred_id     = is_string( $result['certificate_id'] ?? null ) ? $result['certificate_id'] : ( is_string( $result['declaration_id'] ?? null ) ? $result['declaration_id'] : '' );
		$signed_hash = is_string( $result['signed_file_hash'] ?? null ) ? $result['signed_file_hash'] : '';
		if ( '' === $cred_id || 64 !== strlen( $signed_hash ) || ! is_file( $stage ) || hash_file( 'sha256', $stage ) !== $signed_hash ) {
			return null;
		}
		return array(
			'cred_id'          => $cred_id,
			'signed_file_hash' => $signed_hash,
			'signed_at'        => is_string( $result['signed_at'] ?? null ) && '' !== $result['signed_at'] ? $result['signed_at'] : gmdate( 'c' ),
			'fingerprint'      => $fingerprint,
		);
	}

	/**
	 * @param RunConfig $config
	 * @param SwapSpec  $swap
	 * @return array{ok: bool, retain_recovery: bool}
	 */
	private static function swap_target( array $config, string $target, array $swap ): array {
		$lock = C2paStore::with_lock(
			'embed-swap',
			$target,
			static fn (): array => self::swap_if_unchanged( $config, $target, $swap )
		);
		if ( ! $lock['acquired'] || ! is_array( $lock['value'] ) ) {
			return self::outcome( false, false );
		}
		return $lock['value'];
	}

	/**
	 * @param RunConfig $config
	 * @param SwapSpec  $swap
	 * @return array{ok: bool, retain_recovery: bool}
	 */
	private static function swap_if_unchanged( array $config, string $target, array $swap ): array {
		if ( ! is_file( $target ) || hash_file( 'sha256', $target ) !== $swap['before_hash'] ) {
			return self::outcome( false, false );
		}
		if ( '' !== $config['source_hash'] && ( ! is_file( $config['original'] ) || hash_file( 'sha256', $config['original'] ) !== $config['source_hash'] ) ) {
			return self::outcome( false, false );
		}
		$replaced = LocalFiles::replace( $swap['stage'], $target );
		clearstatcache( true, $target );
		$after = is_file( $target ) ? hash_file( 'sha256', $target ) : false;
		if ( $replaced && $after === $swap['signed_hash'] ) {
			return self::outcome( true, false );
		}
		if ( $after === $swap['before_hash'] ) {
			return self::outcome( false, false );
		}
		$restored = C2paStore::restore_from_recovery(
			$swap['recovery'],
			$target,
			array(
				'before_hash' => $swap['before_hash'],
				'target_mode' => $swap['target_mode'],
			)
		);
		return self::outcome( false, ! $restored );
	}

	/**
	 * @param RunConfig  $config
	 * @param CommitSpec $commit
	 * @return array{ok: bool, retain_recovery: bool}
	 */
	private static function commit_credential( array $config, string $target, array $commit ): array {
		try {
			$superseded = self::record_credential( $config, $commit );
			AttachmentState::forget_cached_meta( $config['attachment_id'] );
			if ( ! self::credential_persisted( $config, $commit['file_role'], $commit['signed'] ) ) {
				return self::fail_with_rollback( $target, $commit );
			}
		} catch ( \Throwable ) {
			return self::fail_with_rollback( $target, $commit );
		}
		self::withdraw_superseded( $config['attachment_id'], $superseded );
		return self::outcome( true, false );
	}

	/**
	 * @param RunConfig  $config
	 * @param CommitSpec $commit
	 * @return array<int, string>
	 */
	private static function record_credential( array $config, array $commit ): array {
		$signed = $commit['signed'];
		return IssuedCredentials::record(
			$config['attachment_id'],
			array(
				'kind'             => $config['cred_kind'],
				'id'               => $signed['cred_id'],
				'file_role'        => $commit['file_role'],
				'signed_file_hash' => $signed['signed_file_hash'],
				'fingerprint'      => $signed['fingerprint'],
				'status'           => IssuedCredentials::STATUS_ACTIVE,
				'signed_at'        => $signed['signed_at'],
			)
		);
	}

	/**
	 * @param CommitSpec $commit
	 * @return array{ok: bool, retain_recovery: bool}
	 */
	private static function fail_with_rollback( string $target, array $commit ): array {
		return self::outcome( false, ! self::rollback_target( $target, $commit ) );
	}

	/**
	 * @param array<int, string> $superseded
	 */
	private static function withdraw_superseded( int $attachment_id, array $superseded ): void {
		if ( array() === $superseded ) {
			return;
		}
		try {
			IssuedCredentials::withdraw_declarations( $attachment_id, $superseded );
		} catch ( LabelError ) {
			return;
		}
	}

	/**
	 * @param RunConfig  $config
	 * @param SignedMeta $signed
	 */
	private static function credential_persisted( array $config, string $file_role, array $signed ): bool {
		foreach ( IssuedCredentials::active( $config['attachment_id'], $config['cred_kind'] ) as $entry ) {
			if (
				( $entry['id'] ?? '' ) === $signed['cred_id']
				&& ( $entry['file_role'] ?? '' ) === $file_role
				&& ( $entry['signed_file_hash'] ?? '' ) === $signed['signed_file_hash']
				&& ( $entry['fingerprint'] ?? '' ) === $signed['fingerprint']
			) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param CommitSpec $commit
	 */
	private static function rollback_target( string $target, array $commit ): bool {
		if ( ! is_file( $commit['recovery'] ) ) {
			return false;
		}
		$lock = C2paStore::with_lock(
			'embed-swap',
			$target,
			static fn (): bool => self::restore_backup_locked( $target, $commit )
		);
		return $lock['acquired'] && true === $lock['value'];
	}

	/**
	 * @param CommitSpec $commit
	 */
	private static function restore_backup_locked( string $target, array $commit ): bool {
		$before_hash = $commit['before_hash'];
		clearstatcache( true, $target );
		$current = is_file( $target ) ? hash_file( 'sha256', $target ) : false;
		if ( $current === $before_hash ) {
			return true;
		}
		if ( false !== $current && $current !== $commit['signed']['signed_file_hash'] ) {
			return true;
		}
		return C2paStore::restore_from_recovery(
			$commit['recovery'],
			$target,
			array(
				'before_hash' => $before_hash,
				'target_mode' => $commit['target_mode'],
			)
		);
	}

	/**
	 * @param array{0: string, 1: string} $target_state
	 */
	private static function is_known_hypertyr_target( int $attachment_id, string $file_role, array $target_state ): bool {
		[ $disk_hash, $raw_store ] = $target_state;
		if ( 64 !== strlen( $disk_hash ) ) {
			return false;
		}
		$kinds = array( IssuedCredentials::KIND_DECLARATION, IssuedCredentials::KIND_CERT );
		foreach ( IssuedCredentials::all( $attachment_id ) as $entry ) {
			$id = is_string( $entry['id'] ?? null ) ? $entry['id'] : '';
			if (
				'' !== $id
				&& in_array( $entry['kind'] ?? '', $kinds, true )
				&& ( $entry['file_role'] ?? '' ) === $file_role
				&& ( $entry['signed_file_hash'] ?? '' ) === $disk_hash
			) {
				return C2paStore::is_hypertyr_store( $raw_store );
			}
		}
		return false;
	}

	/**
	 * @param RunConfig                               $config
	 * @param array{0: string, 1: string, 2: ?string} $disk
	 */
	private static function already_signed_on_disk( array $config, string $file_role, array $disk ): bool {
		[ $raw, $disk_hash, $mime ] = $disk;
		foreach ( IssuedCredentials::active( $config['attachment_id'], $config['cred_kind'] ) as $entry ) {
			if ( ( $entry['file_role'] ?? '' ) !== $file_role || ( $entry['signed_file_hash'] ?? '' ) !== $disk_hash ) {
				continue;
			}
			$stored_fp = is_string( $entry['fingerprint'] ?? null ) ? $entry['fingerprint'] : '';
			if ( '' === $stored_fp ) {
				return true;
			}
			$stripped = null !== $mime ? C2paContainer::strip_bytes( $raw, $mime ) : null;
			if ( null !== $stripped && self::fingerprint_for( $config, $file_role, C2paContainer::asset_hash_of( $stripped, $mime ) ) === $stored_fp ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param RunConfig $config
	 */
	private static function fingerprint_for( array $config, string $file_role, string $asset_sha256 ): string {
		return IssuedCredentials::fingerprint(
			$config['cred_kind'],
			$file_role,
			$config['use_cert'] ? (string) $config['certificate_id'] : $config['state']->kind->value,
			$config['role'],
			$config['training_optout'],
			$config['source_hash'],
			$asset_sha256
		);
	}

	/**
	 * @return array{ok: bool, retain_recovery: bool}
	 */
	private static function outcome( bool $ok, bool $retain_recovery ): array {
		return array(
			'ok'              => $ok,
			'retain_recovery' => $retain_recovery,
		);
	}

	private static function int_val( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
