<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingPlanStore {

	public const PLAN_META = '_hypertyr_matching_plan';
	public const PLAN_TTL  = 600;

	/** @param array<string, mixed> $snapshot */
	public static function save( int $attachment_id, array $snapshot ): void {
		$now        = time();
		$raw_id     = $snapshot['preview_id'] ?? null;
		$preview_id = is_string( $raw_id ) && MatchingStore::is_valid_uuid_v4( $raw_id )
			? $raw_id
			: MatchingStore::generate_uuid_v4();
		$requested  = is_array( $snapshot['requested_candidate_ids'] ?? null )
			? MatchingCandidates::unique_positive_ids( $snapshot['requested_candidate_ids'] )
			: null;
		update_post_meta(
			$attachment_id,
			self::PLAN_META,
			array(
				'version'                 => MatchingStore::SCHEMA_VERSION,
				'preview_id'              => $preview_id,
				'site_id'                 => is_string( $snapshot['site_id'] ?? null ) ? $snapshot['site_id'] : '',
				'user_id'                 => is_int( $snapshot['user_id'] ?? null ) ? $snapshot['user_id'] : 0,
				'attachment_id'           => $attachment_id,
				'file_hash'               => is_string( $snapshot['file_hash'] ?? null ) ? $snapshot['file_hash'] : '',
				'allow_target_upload'     => ! array_key_exists( 'allow_target_upload', $snapshot ) || ! empty( $snapshot['allow_target_upload'] ),
				'force_refresh'           => ! empty( $snapshot['force_refresh'] ),
				'explicit_selection'      => ! empty( $snapshot['explicit_selection'] ),
				'requested_candidate_ids' => $requested,
				'candidate_ids'           => is_array( $snapshot['candidate_ids'] ?? null ) ? MatchingCandidates::unique_positive_ids( $snapshot['candidate_ids'] ) : array(),
				'candidate_hashes'        => self::normalize_hash_map( $snapshot['candidate_hashes'] ?? array() ),
				'excluded'                => is_array( $snapshot['excluded'] ?? null ) ? array_values( $snapshot['excluded'] ) : array(),
				'fingerprint_needed'      => ! empty( $snapshot['fingerprint_needed'] ),
				'estimated_cost'          => max( 0, is_int( $snapshot['estimated_cost'] ?? null ) ? $snapshot['estimated_cost'] : 0 ),
				'compare_batches'         => max( 0, is_int( $snapshot['compare_batches'] ?? null ) ? $snapshot['compare_batches'] : 0 ),
				'created_at'              => $now,
				'expires_at'              => $now + min( self::PLAN_TTL, MatchingStore::OPT_IN_TTL ),
			)
		);
	}

	/** @return array{version:int,preview_id:string,site_id:string,user_id:int,attachment_id:int,file_hash:string,allow_target_upload:bool,force_refresh:bool,explicit_selection:bool,requested_candidate_ids:?list<int>,candidate_ids:list<int>,candidate_hashes:array<int,string>,excluded:list<mixed>,fingerprint_needed:bool,estimated_cost:int,compare_batches:int,created_at:int,expires_at:int}|null */
	public static function read( int $attachment_id, string $site_id, int $user_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::PLAN_META, true );
		if ( ! is_array( $raw ) || MatchingStore::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$preview_id = $raw['preview_id'] ?? null;
		$created_at = $raw['created_at'] ?? null;
		$expires_at = $raw['expires_at'] ?? null;
		$file_hash  = $raw['file_hash'] ?? null;
		if ( ! is_string( $preview_id ) || ! MatchingStore::is_valid_uuid_v4( $preview_id ) ) {
			return null;
		}
		if ( ( $raw['site_id'] ?? '' ) !== $site_id || ( $raw['user_id'] ?? 0 ) !== $user_id || ( $raw['attachment_id'] ?? $attachment_id ) !== $attachment_id ) {
			return null;
		}
		if ( ! is_int( $created_at ) || $created_at <= 0 || ! is_int( $expires_at ) ) {
			return null;
		}
		$effective_expiry = min( $expires_at, $created_at + MatchingStore::OPT_IN_TTL );
		if ( $effective_expiry <= time() ) {
			self::clear( $attachment_id );
			return null;
		}
		if ( ! is_string( $file_hash ) || '' === $file_hash || ! is_array( $raw['candidate_ids'] ?? null ) || ! is_array( $raw['candidate_hashes'] ?? null ) ) {
			return null;
		}
		return array(
			'version'                 => MatchingStore::SCHEMA_VERSION,
			'preview_id'              => $preview_id,
			'site_id'                 => $site_id,
			'user_id'                 => $user_id,
			'attachment_id'           => $attachment_id,
			'file_hash'               => $file_hash,
			'allow_target_upload'     => ! array_key_exists( 'allow_target_upload', $raw ) || ! empty( $raw['allow_target_upload'] ),
			'force_refresh'           => ! empty( $raw['force_refresh'] ),
			'explicit_selection'      => ! empty( $raw['explicit_selection'] ),
			'requested_candidate_ids' => is_array( $raw['requested_candidate_ids'] ?? null ) ? MatchingCandidates::unique_positive_ids( $raw['requested_candidate_ids'] ) : null,
			'candidate_ids'           => MatchingCandidates::unique_positive_ids( $raw['candidate_ids'] ),
			'candidate_hashes'        => self::normalize_hash_map( $raw['candidate_hashes'] ),
			'excluded'                => is_array( $raw['excluded'] ?? null ) ? array_values( $raw['excluded'] ) : array(),
			'fingerprint_needed'      => ! empty( $raw['fingerprint_needed'] ),
			'estimated_cost'          => max( 0, is_int( $raw['estimated_cost'] ?? null ) ? $raw['estimated_cost'] : 0 ),
			'compare_batches'         => max( 0, is_int( $raw['compare_batches'] ?? null ) ? $raw['compare_batches'] : 0 ),
			'created_at'              => $created_at,
			'expires_at'              => $effective_expiry,
		);
	}

	public static function clear( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::PLAN_META );
	}

	public static function clear_if_matches( int $attachment_id, string $preview_id ): void {
		$raw = get_post_meta( $attachment_id, self::PLAN_META, true );
		if ( is_array( $raw ) && ( $raw['preview_id'] ?? '' ) === $preview_id ) {
			self::clear( $attachment_id );
		}
	}

	/**
	 * @param array<string, mixed> $expected
	 * @return array{version:int,preview_id:string,site_id:string,user_id:int,attachment_id:int,file_hash:string,allow_target_upload:bool,force_refresh:bool,explicit_selection:bool,requested_candidate_ids:?list<int>,candidate_ids:list<int>,candidate_hashes:array<int,string>,excluded:list<mixed>,fingerprint_needed:bool,estimated_cost:int,compare_batches:int,created_at:int,expires_at:int}
	 */
	public static function require_valid( int $attachment_id, string $site_id, array $expected ): array {
		$preview_id = $expected['preview_id'] ?? null;
		if ( ! is_string( $preview_id ) || ! MatchingStore::is_valid_uuid_v4( $preview_id ) ) {
			throw new MatchingError( esc_html( MatchingError::PREVIEW_REQUIRED ), '', 400 );
		}
		$snapshot = self::read( $attachment_id, $site_id, get_current_user_id() );
		if ( null === $snapshot || $snapshot['preview_id'] !== $preview_id ) {
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		$expected_hash = is_string( $expected['file_hash'] ?? null ) ? $expected['file_hash'] : '';
		if ( ! hash_equals( $snapshot['file_hash'], $expected_hash ) ) {
			self::clear_if_matches( $attachment_id, $preview_id );
			throw new MatchingError( esc_html( MatchingError::FILE_CHANGED ), '', 409 );
		}
		$expected_upload  = ! empty( $expected['allow_target_upload'] );
		$expected_refresh = ! empty( $expected['force_refresh'] );
		$options_match    = $expected_upload === $snapshot['allow_target_upload']
			&& $expected_refresh === $snapshot['force_refresh'];
		$selected         = is_array( $expected['selected'] ?? null ) ? $expected['selected'] : null;
		if ( ! $options_match || ! self::selection_matches( $selected, $snapshot ) ) {
			self::clear_if_matches( $attachment_id, $preview_id );
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		return $snapshot;
	}

	/**
	 * @param array<string, mixed> $plan
	 * @param array<string, mixed> $bounds
	 */
	public static function assert_within_scope( int $attachment_id, array $plan, array $bounds ): void {
		$snapshot = is_array( $bounds['snapshot'] ?? null ) ? $bounds['snapshot'] : null;
		if ( null === $snapshot ) {
			self::fail_plan_changed( $attachment_id, $plan, '' );
		}
		$preview_id       = is_string( $snapshot['preview_id'] ?? null ) ? $snapshot['preview_id'] : '';
		$max_cost         = is_int( $bounds['max_cost'] ?? null ) ? $bounds['max_cost'] : null;
		$snapshot_cost    = is_int( $snapshot['estimated_cost'] ?? null ) ? $snapshot['estimated_cost'] : 0;
		$snapshot_batches = is_int( $snapshot['compare_batches'] ?? null ) ? $snapshot['compare_batches'] : 0;
		$plan_cost        = is_int( $plan['estimated_cost'] ?? null ) ? $plan['estimated_cost'] : 0;
		$plan_batches     = is_array( $plan['batches'] ?? null ) ? $plan['batches'] : array();
		$plan_candidates  = self::normalize_candidates( $plan['valid_candidates'] ?? array() );
		$effective_cap    = null !== $max_cost ? min( $snapshot_cost, $max_cost ) : $snapshot_cost;
		$cost_grew        = $plan_cost > $effective_cap;
		$batches_grew     = count( $plan_batches ) > $snapshot_batches;
		$upload_grew      = ! empty( $plan['fingerprint_needed'] ) && empty( $snapshot['fingerprint_needed'] );
		$hashes_ok        = self::candidate_hashes_match( $plan_candidates, is_array( $snapshot['candidate_hashes'] ?? null ) ? $snapshot['candidate_hashes'] : array() );
		if ( $cost_grew || $batches_grew || $upload_grew || ! $hashes_ok ) {
			self::fail_plan_changed( $attachment_id, $plan, $preview_id );
		}
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function record_plan( int $attachment_id, string $site_id, array $context ): array {
		$plan                              = is_array( $context['plan'] ?? null ) ? $context['plan'] : array();
		$preview_id                        = MatchingStore::generate_uuid_v4();
		[ $candidate_ids, $candidate_map ] = self::candidate_digests( self::normalize_candidates( $plan['valid_candidates'] ?? array() ) );
		$binding                           = is_array( $plan['binding'] ?? null ) ? $plan['binding'] : array();
		$batches                           = is_array( $plan['batches'] ?? null ) ? $plan['batches'] : array();
		self::save(
			$attachment_id,
			array(
				'preview_id'              => $preview_id,
				'site_id'                 => $site_id,
				'user_id'                 => get_current_user_id(),
				'file_hash'               => is_string( $binding['hash'] ?? null ) ? $binding['hash'] : '',
				'allow_target_upload'     => ! array_key_exists( 'allow_target_upload', $context ) || ! empty( $context['allow_target_upload'] ),
				'force_refresh'           => ! empty( $plan['force_refresh'] ),
				'explicit_selection'      => ! empty( $context['explicit'] ),
				'requested_candidate_ids' => is_array( $context['requested_candidate_ids'] ?? null ) ? $context['requested_candidate_ids'] : null,
				'candidate_ids'           => $candidate_ids,
				'candidate_hashes'        => $candidate_map,
				'excluded'                => is_array( $plan['excluded'] ?? null ) ? array_values( $plan['excluded'] ) : array(),
				'fingerprint_needed'      => ! empty( $plan['fingerprint_needed'] ),
				'estimated_cost'          => is_int( $plan['estimated_cost'] ?? null ) ? $plan['estimated_cost'] : 0,
				'compare_batches'         => count( $batches ),
			)
		);
		return MatchingResponses::duplicate_plan(
			$attachment_id,
			$preview_id,
			array(
				'plan'          => $plan,
				'quota'         => $context['quota'] ?? null,
				'candidate_ids' => $candidate_ids,
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $candidates
	 * @return array{0:list<int>,1:array<int,string>}
	 */
	private static function candidate_digests( array $candidates ): array {
		$ids    = array();
		$hashes = array();
		foreach ( $candidates as $item ) {
			$cid = is_int( $item['attachment_id'] ?? null ) ? $item['attachment_id'] : 0;
			if ( $cid > 0 ) {
				$ids[]          = $cid;
				$hashes[ $cid ] = is_string( $item['file_hash'] ?? null ) ? $item['file_hash'] : '';
			}
		}
		return array( $ids, $hashes );
	}

	/**
	 * @param array<mixed>|null    $requested
	 * @param array<string, mixed> $snapshot
	 */
	private static function selection_matches( ?array $requested, array $snapshot ): bool {
		if ( null === $requested ) {
			return true;
		}
		$actual   = MatchingCandidates::unique_positive_ids( $requested );
		$expected = MatchingCandidates::unique_positive_ids( is_array( $snapshot['candidate_ids'] ?? null ) ? $snapshot['candidate_ids'] : array() );
		sort( $actual );
		sort( $expected );
		if ( $actual === $expected ) {
			return true;
		}
		if ( ! is_array( $snapshot['requested_candidate_ids'] ?? null ) ) {
			return false;
		}
		$original = MatchingCandidates::unique_positive_ids( $snapshot['requested_candidate_ids'] );
		sort( $original );
		return $actual === $original;
	}

	/**
	 * @param list<array<string, mixed>> $candidates
	 * @param array<mixed>               $expected_hashes
	 */
	private static function candidate_hashes_match( array $candidates, array $expected_hashes ): bool {
		if ( count( $candidates ) !== count( $expected_hashes ) ) {
			return false;
		}
		foreach ( $candidates as $candidate ) {
			$cid      = is_int( $candidate['attachment_id'] ?? null ) ? $candidate['attachment_id'] : 0;
			$expected = $expected_hashes[ $cid ] ?? null;
			$actual   = is_string( $candidate['file_hash'] ?? null ) ? $candidate['file_hash'] : '';
			if ( $cid <= 0 || ! is_string( $expected ) || '' === $expected || '' === $actual || ! hash_equals( $expected, $actual ) ) {
				return false;
			}
		}
		return true;
	}

	/** @return array<int, string> */
	private static function normalize_hash_map( mixed $raw ): array {
		$hashes = array();
		foreach ( is_array( $raw ) ? $raw : array() as $cid => $hash ) {
			if ( is_int( $cid ) && $cid > 0 && is_string( $hash ) ) {
				$hashes[ $cid ] = $hash;
			}
		}
		return $hashes;
	}

	/** @return list<array<string, mixed>> */
	public static function normalize_candidates( mixed $raw ): array {
		$list = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( is_array( $item ) ) {
				$list[] = array_filter( $item, static fn ( mixed $k ): bool => is_string( $k ), ARRAY_FILTER_USE_KEY );
			}
		}
		return $list;
	}

	/** @param array<string, mixed> $plan */
	private static function fail_plan_changed( int $attachment_id, array $plan, string $preview_id ): never {
		if ( '' !== $preview_id ) {
			self::clear_if_matches( $attachment_id, $preview_id );
		}
		$estimated  = is_int( $plan['estimated_cost'] ?? null ) ? $plan['estimated_cost'] : 0;
		$candidates = is_array( $plan['valid_candidates'] ?? null ) ? $plan['valid_candidates'] : array();
		$error      = new MatchingError(
			MatchingError::PLAN_CHANGED,
			'',
			409,
			0,
			array(
				'estimated_cost' => $estimated,
				'compared_count' => count( $candidates ),
			)
		);
		throw $error;
	}
}
