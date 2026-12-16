<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Check\FileBinding;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;

final class MatchingCandidates {

	/** @return array<string, string>|null */
	public static function file_binding( int $attachment_id ): ?array {
		try {
			$path = FileBinding::source( $attachment_id );
		} catch ( LabelError ) {
			return null;
		}
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		$hash = FileBinding::hash( $path );
		if ( '' === $hash ) {
			return null;
		}
		return array(
			'path' => $path,
			'hash' => $hash,
		);
	}

	public static function local_cap(): int {
		$cap = function_exists( 'apply_filters' )
			? (int) apply_filters( 'hypertyr_matching_local_cap', MatchingStore::MAX_CANDIDATES )
			: MatchingStore::MAX_CANDIDATES;
		return max( 1, min( MatchingStore::MAX_CANDIDATES, $cap ) );
	}

	/**
	 * @param list<int>|null $selected_ids
	 * @return array<string, mixed>
	 */
	public static function resolve_compare( int $target_id, string $site_id, ?array $selected_ids ): array {
		$explicit = null !== $selected_ids;
		$cap      = self::local_cap();
		$ids      = $explicit
			? self::unique_positive_ids( $selected_ids )
			: MatchingStore::fingerprinted_attachment_ids( $target_id, $site_id, MatchingStore::MAX_CANDIDATES );
		$valid    = array();
		$excluded = array();
		foreach ( $ids as $cid ) {
			$check = self::evaluate_compare_candidate( $target_id, $cid, $site_id );
			if ( is_string( $check ) && $explicit ) {
				$excluded[] = array(
					'attachment_id' => $cid,
					'reason'        => $check,
				);
			}
			if ( is_string( $check ) ) {
				continue;
			}
			$valid[] = $check;
		}
		usort(
			$valid,
			static fn ( array $left, array $right ): int => (int) $left['attachment_id'] <=> (int) $right['attachment_id']
		);
		return array(
			'valid'                    => array_slice( $valid, 0, $cap ),
			'excluded'                 => $excluded,
			'indexed_candidates_count' => $explicit ? self::count_ready( $target_id, $site_id ) : count( $valid ),
			'local_cap'                => $cap,
		);
	}

	public static function count_ready( int $target_id, string $site_id ): int {
		if ( '' === $site_id ) {
			return 0;
		}
		$ids   = MatchingStore::fingerprinted_attachment_ids( $target_id, $site_id, MatchingStore::MAX_CANDIDATES );
		$count = 0;
		foreach ( $ids as $cid ) {
			if ( ! is_string( self::evaluate_compare_candidate( $target_id, $cid, $site_id ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * @param list<array<string, mixed>> $candidates
	 * @return list<list<array<string, mixed>>>
	 */
	public static function batches( array $candidates, int $max_candidates ): array {
		if ( array() === $candidates ) {
			return array();
		}
		$size = min( MatchingQuota::SERVER_MAX_CANDIDATES, max( 1, $max_candidates ) );
		return array_chunk( $candidates, $size );
	}

	/** @param list<array<string, mixed>> $batch */
	public static function request_hash( string $target_fingerprint, array $batch ): string {
		$parts = array( hash( 'sha256', $target_fingerprint ) );
		foreach ( $batch as $candidate ) {
			$attachment_id = $candidate['attachment_id'] ?? 0;
			$fingerprint   = $candidate['fingerprint'] ?? '';
			$cid           = is_int( $attachment_id ) || is_numeric( $attachment_id ) ? (int) $attachment_id : 0;
			$fp            = is_string( $fingerprint ) ? $fingerprint : '';
			$parts[]       = $cid . ':' . hash( 'sha256', $fp );
		}
		return hash( 'sha256', implode( '|', $parts ) );
	}

	/**
	 * @param array<mixed> $raw_matches
	 * @return list<array<string, mixed>>
	 */
	public static function filter_cached_matches( array $raw_matches ): array {
		$matches = array();
		$seen    = array();
		foreach ( $raw_matches as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$other_id  = is_int( $item['attachment_id'] ?? null ) ? $item['attachment_id'] : 0;
			$kind      = is_string( $item['kind'] ?? null ) ? $item['kind'] : '';
			$file_hash = is_string( $item['candidate_file_hash'] ?? null ) ? $item['candidate_file_hash'] : '';
			if ( $other_id <= 0 || isset( $seen[ $other_id ] ) || ! in_array( $kind, MatchingClient::ALLOWED_KINDS, true ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( $other_id ) || ! current_user_can( 'edit_post', $other_id ) ) {
				continue;
			}
			$binding = self::file_binding( $other_id );
			if ( null === $binding || ( '' !== $file_hash && ! hash_equals( $file_hash, $binding['hash'] ) ) ) {
				continue;
			}
			$seen[ $other_id ] = true;
			$matches[]         = self::enrich_match( $other_id, $kind );
		}
		return self::sort_matches( $matches );
	}

	/** @return array<string, mixed> */
	public static function enrich_match( int $other_id, string $kind ): array {
		return array(
			'attachment_id' => $other_id,
			'kind'          => $kind,
			'title'         => (string) get_the_title( $other_id ),
			'edit_url'      => (string) get_edit_post_link( $other_id, 'raw' ),
			'checked'       => null !== AttachmentState::result_tier( $other_id ),
			'label_kind'    => AttachmentState::label_state( $other_id )?->kind->value,
		);
	}

	/**
	 * @param list<array<string, mixed>> $matches
	 * @return list<array<string, mixed>>
	 */
	public static function sort_matches( array $matches ): array {
		$order = array(
			'exact'     => 0,
			'reencoded' => 1,
			'cropped'   => 2,
		);
		usort(
			$matches,
			static function ( array $left, array $right ) use ( $order ): int {
				$left_kind  = is_string( $left['kind'] ?? null ) ? $left['kind'] : '';
				$right_kind = is_string( $right['kind'] ?? null ) ? $right['kind'] : '';
				$rank_cmp   = ( $order[ $left_kind ] ?? 9 ) <=> ( $order[ $right_kind ] ?? 9 );
				if ( 0 !== $rank_cmp ) {
					return $rank_cmp;
				}
				$left_raw  = $left['attachment_id'] ?? 0;
				$right_raw = $right['attachment_id'] ?? 0;
				$left_id   = is_int( $left_raw ) || is_numeric( $left_raw ) ? (int) $left_raw : 0;
				$right_id  = is_int( $right_raw ) || is_numeric( $right_raw ) ? (int) $right_raw : 0;
				return $left_id <=> $right_id;
			}
		);
		return $matches;
	}

	/**
	 * @param array<mixed> $raw_ids
	 * @return list<int>
	 */
	public static function unique_positive_ids( array $raw_ids ): array {
		$ids = array();
		foreach ( $raw_ids as $raw_id ) {
			if ( is_int( $raw_id ) && $raw_id > 0 ) {
				$ids[ $raw_id ] = $raw_id;
			} elseif ( is_numeric( $raw_id ) && (int) $raw_id > 0 ) {
				$parsed         = (int) $raw_id;
				$ids[ $parsed ] = $parsed;
			}
		}
		return array_values( $ids );
	}

	/**
	 * @param list<int> $ids
	 * @return array<string, mixed>
	 */
	public static function screen_selection( array $ids, string $site_id, bool $force_refresh ): array {
		$eligible = array();
		$excluded = array();
		foreach ( $ids as $cid ) {
			$check = self::evaluate_selection_item( $cid, $site_id, $force_refresh );
			if ( is_string( $check ) ) {
				$excluded[] = array(
					'attachment_id' => $cid,
					'reason'        => $check,
				);
				continue;
			}
			$eligible[] = $check;
		}
		return array(
			'eligible' => $eligible,
			'excluded' => $excluded,
		);
	}

	/** @return string|array<string, mixed> */
	private static function evaluate_selection_item( int $cid, string $site_id, bool $force_refresh ): string|array {
		if ( 'attachment' !== get_post_type( $cid ) ) {
			return 'not_found';
		}
		if ( ! current_user_can( 'edit_post', $cid ) ) {
			return 'permission_denied';
		}
		if ( ! AttachmentState::is_supported_image( $cid ) ) {
			return 'unsupported_format';
		}
		$binding = self::file_binding( $cid );
		if ( null === $binding ) {
			return 'missing_file';
		}
		if ( ! $force_refresh && null !== MatchingStore::bound_fingerprint( $cid, $site_id, $binding['hash'] ) ) {
			return 'already_fingerprinted';
		}
		return array(
			'attachment_id' => $cid,
			'binding'       => $binding,
		);
	}

	/** @return string|array<string, int|string> */
	private static function evaluate_compare_candidate( int $target_id, int $cid, string $site_id ): string|array {
		if ( $cid === $target_id ) {
			return 'self';
		}
		if ( 'attachment' !== get_post_type( $cid ) ) {
			return 'not_found';
		}
		if ( ! current_user_can( 'edit_post', $cid ) ) {
			return 'permission_denied';
		}
		if ( ! AttachmentState::is_supported_image( $cid ) ) {
			return 'unsupported_format';
		}
		$binding = self::file_binding( $cid );
		if ( null === $binding ) {
			return 'missing_file';
		}
		$stored = MatchingStore::read_fingerprint( $cid );
		if ( null === $stored || $stored['site_id'] !== $site_id ) {
			return 'missing_fingerprint';
		}
		if ( ! hash_equals( (string) $stored['file_hash'], $binding['hash'] ) ) {
			return 'stale_fingerprint';
		}
		return array(
			'attachment_id' => $cid,
			'fingerprint'   => (string) $stored['fingerprint'],
			'file_hash'     => $binding['hash'],
		);
	}
}
