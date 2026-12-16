<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Api\ApiError;
use Hypertyr\Connection\Connection;
use Hypertyr\Label\WatermarkResult;
use Hypertyr\Label\AttachmentWrite;

final class IssuedCredentials {

	public const KIND_DECLARATION = 'declaration';
	public const KIND_CERT        = 'cert';
	public const KIND_MARK        = 'mark';

	public const STATUS_ACTIVE             = 'active';
	public const STATUS_WITHDRAWN          = 'withdrawn';
	public const STATUS_PENDING_WITHDRAWAL = 'pending_withdrawal';

	/**
	 * Compute a deterministic fingerprint for a copy's signing inputs so identical
	 * refreshes never mint duplicate backend declarations (F6).
	 */
	public static function fingerprint(
		string $kind,
		string $file_role,
		string $label_kind,
		string $declarant_role,
		bool $training_optout,
		string $source_hash,
		string $asset_sha256
	): string {
		$canonical = implode(
			'|',
			array(
				$kind,
				$file_role,
				$label_kind,
				$declarant_role,
				$training_optout ? '1' : '0',
				strtolower( $source_hash ),
				strtolower( $asset_sha256 ),
			)
		);
		return hash( 'sha256', $canonical );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( int $attachment_id ): array {
		return AttachmentState::credentials( $attachment_id );
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function active( int $attachment_id, ?string $kind = null ): array {
		return array_values(
			array_filter(
				self::all( $attachment_id ),
				static fn ( array $entry ): bool => self::STATUS_ACTIVE === ( $entry['status'] ?? '' )
					&& ( null === $kind || ( $entry['kind'] ?? '' ) === $kind )
			)
		);
	}

	/**
	 * @return array{0: bool, 1: WatermarkResult}
	 */
	public static function download_layers( int $attachment_id ): array {
		$names  = self::download_names( $attachment_id );
		$marks  = array();
		$signed = array();
		foreach ( self::active( $attachment_id ) as $entry ) {
			$name = self::string_field( $entry, 'download_name' );
			if ( '' === $name || ! in_array( $name, $names, true ) || empty( $entry['id'] ) ) {
				continue;
			}
			$kind = self::string_field( $entry, 'kind' );
			if ( self::KIND_MARK === $kind ) {
				$marks[ $name ] = $entry;
			}
			if ( empty( $entry['manifest_replaced'] ) && in_array( $kind, array( self::KIND_MARK, self::KIND_DECLARATION, self::KIND_CERT ), true ) ) {
				$signed[ $name ] = true;
			}
		}
		$mark = WatermarkResult::off();
		if ( $marks && count( $marks ) === count( $names ) ) {
			$first = reset( $marks );
			if ( is_array( $first ) ) {
				$mark_id = self::string_field( $first, 'id' );
				if ( '' !== $mark_id ) {
					$mark = WatermarkResult::applied( $mark_id, self::string_field( $first, 'scheme' ) );
				}
			}
		}
		return array( $signed && count( $signed ) === count( $names ), $mark );
	}

	/**
	 * @return array<string, string>
	 */
	private static function download_names( int $id ): array {
		if ( isset( AttachmentState::test( $id )['withdrawal'] ) ) {
			return array();
		}
		return array_map( 'basename', array_filter( DownloadRendition::paths( $id ) ) );
	}

	/**
	 * @return array<string, string>
	 */
	public static function signed_download( int $id, string $path ): array {
		$name    = basename( $path );
		$records = array_filter( self::active( $id ), static fn ( array $entry ): bool => ( $entry['download_name'] ?? '' ) === $name );
		if ( ! $records ) {
			return array();
		}
		$hash = hash_file( 'sha256', $path );
		if ( false === $hash ) {
			return array();
		}
		$out = array();
		foreach ( $records as $entry ) {
			if ( ( $entry['signed_file_hash'] ?? '' ) !== $hash ) {
				continue;
			}
			$kind = self::string_field( $entry, 'kind' );
			$cid  = self::string_field( $entry, 'id' );
			if ( '' !== $kind && '' !== $cid ) {
				$out[ $kind ] = $cid;
			}
		}
		return $out;
	}

	/**
	 * Record a newly issued credential and mark any prior active credentials for the
	 * same (kind, file_role) as pending_withdrawal, returning superseded declaration IDs.
	 *
	 * @param array<string, mixed> $entry
	 * @return array<int, string> Superseded declaration IDs to withdraw on the backend.
	 */
	public static function record( int $attachment_id, array $entry ): array {
		$result = AttachmentWrite::locked(
			$attachment_id,
			static function ( callable $assert_owned ) use ( $attachment_id, $entry ): array {
				if ( isset( $entry['download_name'] ) && ( ! is_string( $entry['download_name'] ) || ! in_array( $entry['download_name'], self::download_names( $attachment_id ), true ) ) ) {
					return array();
				}
				$assert_owned();
				return self::record_current( $attachment_id, $entry );
			}
		);
		return is_array( $result ) ? array_values( array_filter( $result, 'is_string' ) ) : array();
	}

	/**
	 * @param array<string, mixed> $entry
	 * @return list<string>
	 */
	private static function record_current( int $attachment_id, array $entry ): array {
		$records = self::all( $attachment_id );
		$ids     = self::merge_entry( $records, $entry );
		AttachmentState::save_credentials( $attachment_id, $records );
		return $ids;
	}

	/**
	 * @param array<int, array<string, mixed>> $existing
	 * @param array<string, mixed> $entry
	 * @return list<string>
	 */
	public static function merge_entry( array &$existing, array $entry ): array {
		$kind       = self::string_field( $entry, 'kind', self::KIND_DECLARATION );
		$file_role  = self::string_field( $entry, 'file_role', 'big' );
		$new_id     = self::string_field( $entry, 'id' );
		$superseded = array();
		$updated    = array();

		foreach ( $existing as $item ) {
			$item      = self::with_certificate_manifest( $item, $entry );
			$item_kind = self::string_field( $item, 'kind' );
			$same_slot = $item_kind === $kind && self::string_field( $item, 'file_role' ) === $file_role;
			$item_id   = self::string_field( $item, 'id' );
			if ( self::STATUS_ACTIVE === ( $item['status'] ?? '' ) && ( ( $same_slot && $item_id !== $new_id ) || self::replaces_download( $item, $entry ) ) ) {
				$item['status'] = self::KIND_DECLARATION === $item_kind && '' !== $item_id
					? self::STATUS_PENDING_WITHDRAWAL
					: self::STATUS_WITHDRAWN;
				if ( self::KIND_DECLARATION === $item_kind && '' !== $item_id ) {
					$superseded[] = $item_id;
				}
			}
			if ( '' !== $new_id && $item_id === $new_id && $same_slot ) {
				continue;
			}
			$updated[] = $item;
		}

		$updated[] = array_merge(
			array(
				'kind'             => $kind,
				'id'               => $new_id,
				'file_role'        => $file_role,
				'signed_file_hash' => '',
				'fingerprint'      => '',
				'status'           => self::STATUS_ACTIVE,
				'signed_at'        => gmdate( 'c' ),
			),
			$entry
		);

		$existing = $updated;
		return array_values( array_unique( $superseded ) );
	}

	/**
	 * @param array<string, mixed> $old
	 * @param array<string, mixed> $incoming
	 * @return array<string, mixed>
	 */
	private static function with_certificate_manifest( array $old, array $incoming ): array {
		if ( self::KIND_CERT === ( $incoming['kind'] ?? '' ) && self::KIND_MARK === ( $old['kind'] ?? '' ) && isset( $incoming['download_name'] ) && ( $old['download_name'] ?? '' ) === $incoming['download_name'] ) {
			$old['manifest_replaced'] = true;
			$old['signed_file_hash']  = self::string_field( $incoming, 'signed_file_hash' );
		}
		return $old;
	}

	/**
	 * @param array<string, mixed> $old
	 * @param array<string, mixed> $incoming
	 */
	private static function replaces_download( array $old, array $incoming ): bool {
		if ( ! isset( $incoming['download_name'] ) || ( $old['file_role'] ?? null ) !== ( $incoming['file_role'] ?? null ) ) {
			return false;
		}
		if ( ( $old['download_name'] ?? '' ) !== $incoming['download_name'] ) {
			return true;
		}
		return self::KIND_MARK === ( $incoming['kind'] ?? '' ) && self::KIND_MARK !== ( $old['kind'] ?? '' );
	}

	/**
	 * Withdraw active or pending declarations on the backend safely (D119).
	 * Mark failed IDs as pending_withdrawal and suppress transient network errors.
	 *
	 * @param array<int, string>|null $only_ids
	 * @param callable|null           $withdraw
	 * @return array<int, string>
	 */
	public static function withdraw_declarations( int $attachment_id, ?array $only_ids = null, ?callable $withdraw = null ): array {
		$targets = array();
		foreach ( self::all( $attachment_id ) as $entry ) {
			$id = self::string_field( $entry, 'id' );
			if ( self::should_withdraw( $entry, $id, $only_ids ) ) {
				$targets[ $id ] = array( 'status' => self::STATUS_PENDING_WITHDRAWAL );
			}
		}
		if ( ! $targets ) {
			return array();
		}
		$withdraw ??= array( Connection::client(), 'withdraw_declaration' );
		foreach ( array_keys( $targets ) as $id ) {
			$targets[ $id ] = self::withdraw_status( $withdraw, (string) $id );
		}
		if ( null === $only_ids ) {
			self::save_withdrawals( $attachment_id, $targets );
		} else {
			AttachmentWrite::locked(
				$attachment_id,
				static function ( callable $assert_owned ) use ( $attachment_id, $targets ): void {
					$assert_owned();
					self::save_withdrawals( $attachment_id, $targets );
				}
			);
		}
		$withdrawn = array_filter( $targets, static fn ( array $result ): bool => self::STATUS_WITHDRAWN === $result['status'] );
		return array_map( 'strval', array_keys( $withdrawn ) );
	}

	/** @return array{status: string, withdrawn_at?: string} */
	private static function withdraw_status( callable $withdraw, string $id ): array {
		$pending = array( 'status' => self::STATUS_PENDING_WITHDRAWAL );
		try {
			$reply = $withdraw( $id );
		} catch ( ApiError $error ) {
			return 404 === $error->status && ! str_starts_with( $id, 'decl-free-' ) ? array( 'status' => self::STATUS_WITHDRAWN ) : $pending;
		} catch ( \Throwable ) {
			return $pending;
		}
		if ( ! is_array( $reply ) || ( $reply['declaration_id'] ?? null ) !== $id || self::STATUS_WITHDRAWN !== ( $reply['status'] ?? null ) ) {
			return $pending;
		}
		$time = $reply['withdrawn_at'] ?? null;
		if ( ! is_string( $time ) || ! self::valid_withdrawal_time( $time ) ) {
			return $pending;
		}
		return array(
			'status'       => self::STATUS_WITHDRAWN,
			'withdrawn_at' => $time,
		);
	}

	private static function valid_withdrawal_time( string $time ): bool {
		$format = '/\A(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|\+00:00)\z/';
		return 1 === preg_match( $format, $time, $date ) && checkdate( (int) $date[2], (int) $date[3], (int) $date[1] );
	}

	/**
	 * @param array<int|string, array{status: string, withdrawn_at?: string}> $targets
	 */
	private static function save_withdrawals( int $attachment_id, array $targets ): void {
		$records = self::all( $attachment_id );
		$changed = false;
		foreach ( $records as &$item ) {
			$id     = self::string_field( $item, 'id' );
			$result = $targets[ $id ] ?? null;
			if ( null === $result || ! self::should_withdraw( $item, $id, null ) || ( $item['status'] ?? '' ) === $result['status'] ) {
				continue;
			}
			$item['status'] = $result['status'];
			if ( isset( $result['withdrawn_at'] ) ) {
				$item['withdrawn_at'] ??= $result['withdrawn_at'];
			}
			$changed = true;
		}
		unset( $item );
		if ( $changed ) {
			AttachmentState::save_credentials( $attachment_id, $records );
		}
	}

	/**
	 * Visitor-safe summary for PublicFacts (Concept 3 of AD5).
	 *
	 * @return array<int, array{kind: string, id: string, file_role: string, status: string, signed_at: ?string}>
	 */
	public static function public_summary( int $attachment_id ): array {
		$summary = array();
		$names   = self::download_names( $attachment_id );
		foreach ( self::active( $attachment_id ) as $entry ) {
			$id = self::string_field( $entry, 'id' );
			if ( '' === $id || ( isset( $entry['download_name'] ) && ! in_array( $entry['download_name'], $names, true ) ) ) {
				continue;
			}
			$summary[] = array(
				'kind'      => self::string_field( $entry, 'kind', self::KIND_DECLARATION ),
				'id'        => $id,
				'file_role' => self::string_field( $entry, 'file_role', 'big' ),
				'status'    => self::STATUS_ACTIVE,
				'signed_at' => isset( $entry['signed_at'] ) && is_string( $entry['signed_at'] ) ? $entry['signed_at'] : null,
			);
		}
		return $summary;
	}

	/**
	 * @param array<string, mixed>    $item
	 * @param array<int, string>|null $only_ids
	 */
	private static function should_withdraw( array $item, string $id, ?array $only_ids ): bool {
		if ( '' === $id || self::KIND_DECLARATION !== ( $item['kind'] ?? '' ) ) {
			return false;
		}
		$status = self::string_field( $item, 'status' );
		if ( ! in_array( $status, array( self::STATUS_ACTIVE, self::STATUS_PENDING_WITHDRAWAL ), true ) ) {
			return false;
		}
		return null === $only_ids || in_array( $id, $only_ids, true );
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	private static function string_field( array $entry, string $key, string $fallback = '' ): string {
		$value = $entry[ $key ] ?? null;
		return is_string( $value ) ? $value : $fallback;
	}
}
