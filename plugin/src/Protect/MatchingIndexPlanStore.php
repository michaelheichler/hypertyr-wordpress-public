<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingIndexPlanStore {

	private const KEY_PREFIX = 'hypertyr_fp_plan_';

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function record( string $site_id, array $context ): array {
		$cost                               = is_int( $context['cost'] ?? null ) ? $context['cost'] : 0;
		$mode                               = is_string( $context['mode'] ?? null ) ? $context['mode'] : 'async';
		$preview_id                         = MatchingStore::generate_uuid_v4();
		[ $eligible_ids, $eligible_hashes ] = self::extract_eligible_hashes( $context['screened'] ?? array() );
		sort( $eligible_ids );
		$selected_ids = is_array( $context['selected_ids'] ?? null )
			? MatchingCandidates::unique_positive_ids( $context['selected_ids'] )
			: $eligible_ids;
		sort( $selected_ids );
		$now = time();
		$ttl = min( MatchingPlanStore::PLAN_TTL, MatchingStore::OPT_IN_TTL );
		set_transient(
			self::key( $site_id, get_current_user_id() ),
			array(
				'version'         => MatchingStore::SCHEMA_VERSION,
				'preview_id'      => $preview_id,
				'site_id'         => $site_id,
				'user_id'         => get_current_user_id(),
				'mode'            => $mode,
				'force_refresh'   => ! empty( $context['force_refresh'] ),
				'selected_ids'    => $selected_ids,
				'eligible_ids'    => $eligible_ids,
				'eligible_hashes' => $eligible_hashes,
				'estimated_cost'  => $cost,
				'created_at'      => $now,
				'expires_at'      => $now + $ttl,
			),
			$ttl
		);
		$context['eligible_ids'] = $eligible_ids;
		return MatchingResponses::index_plan( $preview_id, $context );
	}

	/**
	 * @param array<string, mixed> $expected
	 * @return array{version:int,preview_id:string,site_id:string,user_id:int,mode:string,force_refresh:bool,selected_ids:list<int>,eligible_ids:list<int>,eligible_hashes:array<int,string>,estimated_cost:int,created_at:int,expires_at:int}
	 */
	public static function require_valid( string $site_id, array $expected ): array {
		$preview_id = $expected['preview_id'] ?? null;
		if ( ! is_string( $preview_id ) || ! MatchingStore::is_valid_uuid_v4( $preview_id ) ) {
			throw new MatchingError( esc_html( MatchingError::PREVIEW_REQUIRED ), '', 400 );
		}
		$user_id  = get_current_user_id();
		$snapshot = self::read( $site_id, $user_id );
		if ( null === $snapshot || $snapshot['preview_id'] !== $preview_id ) {
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		$expected_mode    = is_string( $expected['mode'] ?? null ) ? $expected['mode'] : '';
		$expected_refresh = ! empty( $expected['force_refresh'] );
		$expected_ids     = is_array( $expected['attachment_ids'] ?? null ) ? $expected['attachment_ids'] : array();
		$matches          = $expected_mode === $snapshot['mode']
			&& $expected_refresh === $snapshot['force_refresh']
			&& self::selection_matches( $expected_ids, $snapshot );
		if ( ! $matches ) {
			self::clear_if_matches( $site_id, $user_id, array( 'preview_id' => $preview_id ) );
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		return $snapshot;
	}

	/**
	 * @param array<string, mixed> $screened
	 * @param array<string, mixed> $bounds
	 */
	public static function assert_within_scope( string $site_id, array $screened, array $bounds ): void {
		$snapshot = is_array( $bounds['snapshot'] ?? null ) ? $bounds['snapshot'] : null;
		if ( null === $snapshot ) {
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		$preview_id      = is_string( $snapshot['preview_id'] ?? null ) ? $snapshot['preview_id'] : '';
		$user_id         = get_current_user_id();
		$expected_hashes = self::normalize_hash_map( $snapshot['eligible_hashes'] ?? array() );
		[ , $by_id ]     = self::extract_eligible_hashes( $screened );
		if ( count( $by_id ) !== count( $expected_hashes ) ) {
			self::clear_if_matches( $site_id, $user_id, array( 'preview_id' => $preview_id ) );
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
		foreach ( $expected_hashes as $cid => $expected_hash ) {
			$actual = $by_id[ $cid ] ?? null;
			if ( ! is_string( $actual ) || ! hash_equals( $expected_hash, $actual ) ) {
				self::clear_if_matches( $site_id, $user_id, array( 'preview_id' => $preview_id ) );
				throw new MatchingError( esc_html( MatchingError::FILE_CHANGED ), '', 409 );
			}
		}
		$max_cost      = is_int( $bounds['max_cost'] ?? null ) ? $bounds['max_cost'] : null;
		$snapshot_cost = is_int( $snapshot['estimated_cost'] ?? null ) ? $snapshot['estimated_cost'] : 0;
		$current_cost  = is_int( $bounds['cost'] ?? null ) ? $bounds['cost'] : 0;
		$effective_cap = null !== $max_cost ? min( $snapshot_cost, $max_cost ) : $snapshot_cost;
		if ( $current_cost > $effective_cap ) {
			self::clear_if_matches( $site_id, $user_id, array( 'preview_id' => $preview_id ) );
			throw new MatchingError( esc_html( MatchingError::PLAN_CHANGED ), '', 409 );
		}
	}

	/** @param array<string, mixed> $criteria */
	public static function clear_if_matches( string $site_id, int $user_id, array $criteria ): bool {
		if ( '' === $site_id || $user_id <= 0 ) {
			return false;
		}
		$raw = get_transient( self::key( $site_id, $user_id ) );
		if ( ! is_array( $raw ) ) {
			return false;
		}
		$preview_id = is_string( $criteria['preview_id'] ?? null ) ? $criteria['preview_id'] : '';
		$ids        = is_array( $criteria['attachment_ids'] ?? null ) ? MatchingCandidates::unique_positive_ids( $criteria['attachment_ids'] ) : array();
		$tracked    = MatchingCandidates::unique_positive_ids(
			array_merge(
				is_array( $raw['eligible_ids'] ?? null ) ? $raw['eligible_ids'] : array(),
				is_array( $raw['selected_ids'] ?? null ) ? $raw['selected_ids'] : array()
			)
		);
		$hit        = ( '' !== $preview_id && ( $raw['preview_id'] ?? '' ) === $preview_id )
			|| ( array() !== $ids && array() !== array_intersect( $ids, $tracked ) );
		if ( ! $hit ) {
			return false;
		}
		delete_transient( self::key( $site_id, $user_id ) );
		return true;
	}

	/** @return array{version:int,preview_id:string,site_id:string,user_id:int,mode:string,force_refresh:bool,selected_ids:list<int>,eligible_ids:list<int>,eligible_hashes:array<int,string>,estimated_cost:int,created_at:int,expires_at:int}|null */
	public static function read( string $site_id, int $user_id ): ?array {
		$raw = get_transient( self::key( $site_id, $user_id ) );
		if ( ! is_array( $raw ) || MatchingStore::SCHEMA_VERSION !== ( $raw['version'] ?? 0 ) ) {
			return null;
		}
		$preview_id = $raw['preview_id'] ?? null;
		$created_at = $raw['created_at'] ?? null;
		$expires_at = $raw['expires_at'] ?? null;
		if ( ! is_string( $preview_id ) || ! MatchingStore::is_valid_uuid_v4( $preview_id ) ) {
			return null;
		}
		if ( ( $raw['site_id'] ?? '' ) !== $site_id || ( $raw['user_id'] ?? 0 ) !== $user_id ) {
			return null;
		}
		if ( ! is_int( $created_at ) || $created_at <= 0 || ! is_int( $expires_at ) ) {
			return null;
		}
		$effective_expiry = min( $expires_at, $created_at + MatchingStore::OPT_IN_TTL );
		if ( $effective_expiry <= time() ) {
			delete_transient( self::key( $site_id, $user_id ) );
			return null;
		}
		if ( ! is_array( $raw['eligible_ids'] ?? null ) || ! is_array( $raw['eligible_hashes'] ?? null ) ) {
			return null;
		}
		$eligible_ids = MatchingCandidates::unique_positive_ids( $raw['eligible_ids'] );
		$selected_ids = is_array( $raw['selected_ids'] ?? null )
			? MatchingCandidates::unique_positive_ids( $raw['selected_ids'] )
			: $eligible_ids;
		return array(
			'version'         => MatchingStore::SCHEMA_VERSION,
			'preview_id'      => $preview_id,
			'site_id'         => $site_id,
			'user_id'         => $user_id,
			'mode'            => is_string( $raw['mode'] ?? null ) ? $raw['mode'] : 'async',
			'force_refresh'   => ! empty( $raw['force_refresh'] ),
			'selected_ids'    => $selected_ids,
			'eligible_ids'    => $eligible_ids,
			'eligible_hashes' => self::normalize_hash_map( $raw['eligible_hashes'] ),
			'estimated_cost'  => max( 0, is_int( $raw['estimated_cost'] ?? null ) ? $raw['estimated_cost'] : 0 ),
			'created_at'      => $created_at,
			'expires_at'      => $effective_expiry,
		);
	}

	/** @return array{0:list<int>,1:array<int,string>} */
	private static function extract_eligible_hashes( mixed $screened ): array {
		$eligible = is_array( $screened ) && is_array( $screened['eligible'] ?? null ) ? $screened['eligible'] : array();
		$ids      = array();
		$hashes   = array();
		foreach ( $eligible as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$cid     = is_int( $item['attachment_id'] ?? null ) ? $item['attachment_id'] : 0;
			$binding = is_array( $item['binding'] ?? null ) ? $item['binding'] : array();
			$hash    = is_string( $binding['hash'] ?? null ) ? $binding['hash'] : '';
			if ( $cid > 0 ) {
				$ids[]          = $cid;
				$hashes[ $cid ] = $hash;
			}
		}
		return array( $ids, $hashes );
	}

	/** @return array<int, string> */
	private static function normalize_hash_map( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$hashes = array();
		foreach ( $raw as $cid => $hash ) {
			if ( is_int( $cid ) && $cid > 0 && is_string( $hash ) ) {
				$hashes[ $cid ] = $hash;
			}
		}
		return $hashes;
	}

	/**
	 * @param array<mixed>         $requested
	 * @param array<string, mixed> $snapshot
	 */
	private static function selection_matches( array $requested, array $snapshot ): bool {
		$actual   = MatchingCandidates::unique_positive_ids( $requested );
		$eligible = MatchingCandidates::unique_positive_ids( is_array( $snapshot['eligible_ids'] ?? null ) ? $snapshot['eligible_ids'] : array() );
		sort( $actual );
		sort( $eligible );
		if ( $actual === $eligible ) {
			return true;
		}
		if ( ! is_array( $snapshot['selected_ids'] ?? null ) ) {
			return false;
		}
		$selected = MatchingCandidates::unique_positive_ids( $snapshot['selected_ids'] );
		sort( $selected );
		return $actual === $selected;
	}

	/** @return list<array{attachment_id:int,binding:array<string,string>}> */
	public static function normalize_eligible( mixed $raw ): array {
		$items = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( ! is_array( $item ) || ! is_int( $item['attachment_id'] ?? null ) || ! is_array( $item['binding'] ?? null ) ) {
				continue;
			}
			$items[] = array(
				'attachment_id' => $item['attachment_id'],
				'binding'       => self::string_map( $item['binding'] ),
			);
		}
		return $items;
	}

	/**
	 * @param array<mixed> $raw
	 * @return array<string, string>
	 */
	private static function string_map( array $raw ): array {
		$map = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$map[ $key ] = $value;
			}
		}
		return $map;
	}

	private static function key( string $site_id, int $user_id ): string {
		return self::KEY_PREFIX . substr( hash( 'sha256', $site_id . '|' . $user_id ), 0, 16 );
	}
}
