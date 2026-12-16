<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingOperationStore {

	public const MAX_COMPARE_BATCHES    = 20;
	public const MAX_ACTIVE_COMPARE_OPS = 64;

	public static function fingerprint_operation_id( int $attachment_id, string $site_id, string $file_hash ): string {
		$pending = self::read_pending( $attachment_id );
		$current = $pending['fingerprint'] ?? null;
		$op_id   = is_array( $current ) ? ( $current['operation_id'] ?? null ) : null;
		if (
			is_array( $current )
			&& ( $current['site_id'] ?? '' ) === $site_id
			&& is_string( $current['file_hash'] ?? null )
			&& hash_equals( $current['file_hash'], $file_hash )
			&& is_string( $op_id )
			&& MatchingStore::is_valid_uuid_v4( $op_id )
			&& is_int( $current['created_at'] ?? null )
			&& ( $current['created_at'] + MatchingStore::OPT_IN_TTL ) > time()
		) {
			return $op_id;
		}
		$operation_id           = MatchingStore::generate_uuid_v4();
		$pending['fingerprint'] = array(
			'site_id'      => $site_id,
			'file_hash'    => $file_hash,
			'operation_id' => $operation_id,
			'created_at'   => time(),
		);
		self::write_pending( $attachment_id, $pending );
		$saved = self::read_pending( $attachment_id )['fingerprint'] ?? null;
		if ( ! is_array( $saved ) || ( $saved['operation_id'] ?? '' ) !== $operation_id ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		return $operation_id;
	}

	public static function clear_fingerprint_operation( int $attachment_id, string $operation_id ): void {
		$pending = self::read_pending( $attachment_id );
		$current = $pending['fingerprint'] ?? null;
		if ( ! is_array( $current ) || ( $current['operation_id'] ?? '' ) !== $operation_id ) {
			return;
		}
		unset( $pending['fingerprint'] );
		self::write_pending( $attachment_id, $pending );
	}

	public static function compare_operation_id( int $attachment_id, string $site_id, string $request_hash ): string {
		$pending = self::read_pending( $attachment_id );
		$compare = self::prune_expired_compare( is_array( $pending['compare'] ?? null ) ? $pending['compare'] : array() );
		$current = $compare[ $request_hash ] ?? null;
		$op_id   = is_array( $current ) ? ( $current['operation_id'] ?? null ) : null;
		if ( is_array( $current ) && is_string( $op_id ) && self::is_live_compare_op( $current, $site_id ) ) {
			return $op_id;
		}
		// Because evicting a live batch ID causes retries to double-charge quota, fail closed at the retention cap.
		if ( count( $compare ) >= self::MAX_ACTIVE_COMPARE_OPS ) {
			throw new MatchingError( esc_html( MatchingError::OPERATION_CONFLICT ), '', 409 );
		}
		$operation_id             = MatchingStore::generate_uuid_v4();
		$compare[ $request_hash ] = array(
			'site_id'      => $site_id,
			'operation_id' => $operation_id,
			'created_at'   => time(),
			'completed'    => false,
			'matches'      => array(),
		);
		$pending['compare']       = $compare;
		self::write_pending( $attachment_id, $pending );
		self::assert_compare_saved(
			$attachment_id,
			$request_hash,
			array(
				'operation_id'      => $operation_id,
				'require_completed' => false,
			)
		);
		return $operation_id;
	}

	/** @return array<int, array<string, mixed>>|null */
	public static function read_completed_compare( int $attachment_id, string $site_id, string $request_hash ): ?array {
		$pending = self::read_pending( $attachment_id );
		$compare = is_array( $pending['compare'] ?? null ) ? $pending['compare'] : array();
		$current = $compare[ $request_hash ] ?? null;
		if ( ! is_array( $current ) || ! self::is_live_compare_op( $current, $site_id ) || empty( $current['completed'] ) ) {
			return null;
		}
		return self::normalize_matches( $current['matches'] ?? array() );
	}

	/** @param array<string, mixed> $record */
	public static function complete_compare_operation( int $attachment_id, string $request_hash, array $record ): void {
		$pending      = self::read_pending( $attachment_id );
		$compare      = self::prune_expired_compare( is_array( $pending['compare'] ?? null ) ? $pending['compare'] : array() );
		$current      = $compare[ $request_hash ] ?? null;
		$op_id        = is_array( $current ) ? ( $current['operation_id'] ?? null ) : null;
		$record_op_id = is_string( $record['operation_id'] ?? null ) ? $record['operation_id'] : '';
		if ( ! is_array( $current ) || ! is_string( $op_id ) || $record_op_id !== $op_id ) {
			return;
		}
		$current['completed']     = true;
		$current['matches']       = is_array( $record['matches'] ?? null ) ? $record['matches'] : array();
		$compare[ $request_hash ] = $current;
		$pending['compare']       = $compare;
		self::write_pending( $attachment_id, $pending );
		self::assert_compare_saved(
			$attachment_id,
			$request_hash,
			array(
				'operation_id'      => $op_id,
				'require_completed' => true,
			)
		);
	}

	public static function clear_compare_operation( int $attachment_id, string $request_hash, string $operation_id ): void {
		$pending = self::read_pending( $attachment_id );
		$compare = is_array( $pending['compare'] ?? null ) ? $pending['compare'] : array();
		$current = $compare[ $request_hash ] ?? null;
		if ( ! is_array( $current ) || ( $current['operation_id'] ?? '' ) !== $operation_id ) {
			return;
		}
		unset( $compare[ $request_hash ] );
		$pending['compare'] = $compare;
		if ( array() === $compare ) {
			unset( $pending['compare'] );
		}
		self::write_pending( $attachment_id, $pending );
	}

	/** @param list<array{hash:string,operation_id:string}> $operations */
	public static function clear_compare_operations( int $attachment_id, array $operations ): void {
		foreach ( $operations as $operation ) {
			self::clear_compare_operation( $attachment_id, $operation['hash'], $operation['operation_id'] );
		}
	}

	public static function count_live_compare_ops( int $attachment_id ): int {
		$pending = self::read_pending( $attachment_id );
		$compare = is_array( $pending['compare'] ?? null ) ? $pending['compare'] : array();
		return count( self::prune_expired_compare( $compare ) );
	}

	/** @param array{fingerprint:?string,batches:list<list<array<string,mixed>>>} $context */
	public static function count_uncompleted_batches( int $attachment_id, string $site_id, array $context ): int {
		$batches = $context['batches'];
		$fp      = $context['fingerprint'];
		if ( null === $fp ) {
			return count( $batches );
		}
		$pending = 0;
		foreach ( $batches as $batch ) {
			$req_hash = MatchingCandidates::request_hash( $fp, $batch );
			if ( null === self::read_completed_compare( $attachment_id, $site_id, $req_hash ) ) {
				++$pending;
			}
		}
		return $pending;
	}

	/** @param array{operation_id:string,require_completed:bool} $expected */
	private static function assert_compare_saved( int $attachment_id, string $request_hash, array $expected ): void {
		$saved_compare     = self::read_pending( $attachment_id )['compare'] ?? null;
		$saved_entry       = is_array( $saved_compare ) ? ( $saved_compare[ $request_hash ] ?? null ) : null;
		$require_completed = $expected['require_completed'];
		$matches           = is_array( $saved_entry )
			&& ( $saved_entry['operation_id'] ?? '' ) === $expected['operation_id']
			&& ( ! $require_completed || ! empty( $saved_entry['completed'] ) );
		if ( ! $matches ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
	}

	/**
	 * @param array<mixed> $compare
	 * @return array<string, array<string, mixed>>
	 */
	private static function prune_expired_compare( array $compare ): array {
		$live = array();
		foreach ( $compare as $key => $entry ) {
			if ( is_string( $key ) && is_array( $entry ) && self::is_live_compare_record( $entry ) ) {
				$live[ $key ] = self::string_keyed_map( $entry );
			}
		}
		return $live;
	}

	/** @return array<int, array<string, mixed>> */
	private static function normalize_matches( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$matches = array();
		foreach ( $raw as $mid => $entry ) {
			if ( is_int( $mid ) && is_array( $entry ) ) {
				$matches[ $mid ] = self::string_keyed_map( $entry );
			}
		}
		return $matches;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function string_keyed_map( array $raw ): array {
		$map = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				$map[ $key ] = $value;
			}
		}
		return $map;
	}

	/** @param array<mixed> $current */
	private static function is_live_compare_op( array $current, string $site_id ): bool {
		return ( $current['site_id'] ?? '' ) === $site_id && self::is_live_compare_record( $current );
	}

	/** @param array<mixed> $current */
	private static function is_live_compare_record( array $current ): bool {
		$created_at = $current['created_at'] ?? null;
		return is_string( $current['site_id'] ?? null )
			&& '' !== $current['site_id']
			&& MatchingStore::is_valid_uuid_v4( $current['operation_id'] ?? null )
			&& is_int( $created_at )
			&& ( $created_at + MatchingStore::OPT_IN_TTL ) > time();
	}

	/** @return array<string, mixed> */
	private static function read_pending( int $attachment_id ): array {
		$raw = get_post_meta( $attachment_id, MatchingStore::PENDING_OP_META, true );
		return is_array( $raw ) ? self::string_keyed_map( $raw ) : array();
	}

	/** @param array<string, mixed> $pending */
	private static function write_pending( int $attachment_id, array $pending ): void {
		if ( array() === $pending ) {
			delete_post_meta( $attachment_id, MatchingStore::PENDING_OP_META );
			return;
		}
		update_post_meta( $attachment_id, MatchingStore::PENDING_OP_META, $pending );
	}
}
