<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

final class MatchingResponses {

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function cached_duplicates( int $attachment_id, array $context ): array {
		$cached      = is_array( $context['cached'] ?? null ) ? $context['cached'] : null;
		$site_id     = self::str( $context['site_id'] ?? '' );
		$binding     = self::binding( $context['binding'] ?? null );
		$cache_valid = self::is_cache_bound( $cached, $site_id, $binding );
		$valid_cache = $cache_valid && null !== $cached ? $cached : null;
		$matches     = null !== $valid_cache && is_array( $valid_cache['matches'] ?? null )
			? MatchingCandidates::filter_cached_matches( $valid_cache['matches'] )
			: array();
		$checked_at  = null !== $valid_cache && is_int( $valid_cache['checked_at'] ?? null ) && $valid_cache['checked_at'] > 0
			? gmdate( 'Y-m-d\TH:i:s\Z', $valid_cache['checked_at'] )
			: null;
		return array(
			'attachment_id'            => $attachment_id,
			'source'                   => 'cache',
			'cached'                   => $cache_valid,
			'stale'                    => null !== $cached && ! $cache_valid,
			'checked_at'               => $checked_at,
			'compared_count'           => null !== $valid_cache ? self::num( $valid_cache['compared_count'] ?? 0 ) : 0,
			'fingerprint_ready'        => '' !== $site_id && null !== $binding && null !== MatchingStore::bound_fingerprint( $attachment_id, $site_id, $binding['hash'] ),
			'indexed_candidates_count' => MatchingCandidates::count_ready( $attachment_id, $site_id ),
			'local_cap'                => MatchingCandidates::local_cap(),
			'available'                => (bool) ( $context['available'] ?? false ),
			'unavailable_reason'       => $context['reason'] ?? null,
			'matches'                  => $matches,
		);
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function duplicate_plan( int $attachment_id, string $preview_id, array $context ): array {
		$plan          = self::arr( $context['plan'] ?? null );
		$quota         = self::quota( $context['quota'] ?? null );
		$candidate_ids = self::arr( $context['candidate_ids'] ?? null );
		return array(
			'attachment_id'            => $attachment_id,
			'preview_id'               => $preview_id,
			'source'                   => 'plan',
			'dry_run'                  => true,
			'cached'                   => false,
			'stale'                    => false,
			'checked_at'               => null,
			'fingerprint_ready'        => null !== ( $plan['existing_fp'] ?? null ),
			'fingerprint_needed'       => (bool) ( $plan['fingerprint_needed'] ?? false ),
			'target_fingerprinted'     => false,
			'indexed_candidates_count' => self::num( $plan['indexed_candidates_count'] ?? 0 ),
			'compared_count'           => count( $candidate_ids ),
			'local_cap'                => self::num( $plan['local_cap'] ?? 0 ),
			'max_candidates_per_batch' => $quota->max_candidates,
			'candidate_ids'            => $candidate_ids,
			'compare_batches'          => count( self::arr( $plan['batches'] ?? null ) ),
			'estimated_cost'           => self::num( $plan['estimated_cost'] ?? 0 ),
			'max_cost'                 => self::num( $plan['estimated_cost'] ?? 0 ),
			'sufficient_quota'         => (bool) ( $plan['sufficient_quota'] ?? false ),
			'excluded'                 => self::arr( $plan['excluded'] ?? null ),
			'quota'                    => $quota->to_array(),
			'matches'                  => array(),
		);
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function remote_duplicates( int $attachment_id, array $context ): array {
		$plan  = self::arr( $context['plan'] ?? null );
		$quota = self::quota( $context['quota'] ?? null );
		return array(
			'attachment_id'            => $attachment_id,
			'source'                   => 'remote',
			'dry_run'                  => false,
			'cached'                   => true,
			'stale'                    => false,
			'checked_at'               => gmdate( 'Y-m-d\TH:i:s\Z', self::num( $context['checked_at'] ?? 0 ) ),
			'fingerprint_ready'        => true,
			'fingerprint_needed'       => (bool) ( $plan['fingerprint_needed'] ?? false ),
			'target_fingerprinted'     => (bool) ( $context['uploaded'] ?? false ),
			'indexed_candidates_count' => self::num( $plan['indexed_candidates_count'] ?? 0 ),
			'compared_count'           => count( self::arr( $plan['valid_candidates'] ?? null ) ),
			'local_cap'                => self::num( $plan['local_cap'] ?? 0 ),
			'max_candidates_per_batch' => $quota->max_candidates,
			'compare_batches'          => count( self::arr( $plan['batches'] ?? null ) ),
			'estimated_cost'           => self::num( $plan['estimated_cost'] ?? 0 ),
			'sufficient_quota'         => true,
			'excluded'                 => self::arr( $plan['excluded'] ?? null ),
			'quota'                    => $quota->to_array(),
			'matches'                  => MatchingCandidates::filter_cached_matches( self::arr( $context['stored_matches'] ?? null ) ),
		);
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function index_plan( string $preview_id, array $context ): array {
		$screened = self::arr( $context['screened'] ?? null );
		$quota    = self::quota( $context['quota'] ?? null );
		$cost     = self::num( $context['cost'] ?? 0 );
		return array(
			'preview_id'        => $preview_id,
			'mode'              => self::str( $context['mode'] ?? '' ),
			'dry_run'           => true,
			'selected_count'    => self::num( $context['selected'] ?? 0 ),
			'eligible_ids'      => self::arr( $context['eligible_ids'] ?? null ),
			'queued_ids'        => array(),
			'fingerprinted_ids' => array(),
			'failed'            => array(),
			'excluded'          => self::arr( $screened['excluded'] ?? null ),
			'estimated_cost'    => $cost,
			'max_cost'          => $cost,
			'sufficient_quota'  => $quota->can_afford( $cost ),
			'quota'             => $quota->to_array(),
		);
	}

	/**
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function index_result( array $context ): array {
		$screened = self::arr( $context['screened'] ?? null );
		$quota    = self::quota( $context['quota'] ?? null );
		return array(
			'mode'              => self::str( $context['mode'] ?? '' ),
			'dry_run'           => false,
			'selected_count'    => self::num( $context['selected'] ?? 0 ),
			'eligible_ids'      => array_column( self::arr( $screened['eligible'] ?? null ), 'attachment_id' ),
			'queued_ids'        => array(),
			'fingerprinted_ids' => array(),
			'failed'            => array(),
			'excluded'          => self::arr( $screened['excluded'] ?? null ),
			'estimated_cost'    => self::num( $context['cost'] ?? 0 ),
			'sufficient_quota'  => true,
			'quota'             => $quota->to_array(),
		);
	}

	/**
	 * @param array<mixed>|null        $cached
	 * @param array{hash: string}|null $binding
	 */
	private static function is_cache_bound( ?array $cached, string $site_id, ?array $binding ): bool {
		if ( null === $cached || null === $binding ) {
			return false;
		}
		if ( '' !== $site_id && self::str( $cached['site_id'] ?? '' ) !== $site_id ) {
			return false;
		}
		return hash_equals( self::str( $cached['file_hash'] ?? '' ), $binding['hash'] );
	}

	/** @return array<mixed> */
	private static function arr( mixed $value ): array {
		return is_array( $value ) ? $value : array();
	}

	private static function num( mixed $value ): int {
		return is_int( $value ) || is_numeric( $value ) ? (int) $value : 0;
	}

	private static function str( mixed $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/** @return array{hash: string}|null */
	private static function binding( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! is_string( $value['hash'] ?? null ) ) {
			return null;
		}
		return array( 'hash' => $value['hash'] );
	}

	private static function quota( mixed $value ): MatchingQuota {
		if ( ! $value instanceof MatchingQuota ) {
			throw new \InvalidArgumentException( 'Expected MatchingQuota in matching response context.' );
		}
		return $value;
	}
}
