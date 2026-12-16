<?php

declare(strict_types=1);

namespace Hypertyr\Media;

final class EmbeddingPosts {

	public const MAX_POSTS = 200;

	/**
	 * @return list<int>
	 */
	public static function ids( int $id ): array {
		$args   = array(
			'post_type'      => array_values( array_diff( get_post_types(), array( 'attachment', 'revision' ) ) ),
			'post_status'    => array_values( get_post_stati( array( 'internal' => false ) ) ),
			'fields'         => 'ids',
			'posts_per_page' => self::MAX_POSTS,
			'no_found_rows'  => true,
			'cache_results'  => false,
		);
		$search = array(
			'wp-image-' . $id . '([^0-9]|$)',
			'"(id|mediaId)"[[:space:]]*:[[:space:]]*' . $id . '([^0-9]|$)',
			'(wp:gallery|\\[gallery)[^>]*ids["[:space:]]*[:=]["\'[:space:]\\[]*([0-9]+[[:space:]]*,[[:space:]]*)*' . $id . '([^0-9]|$)',
		);
		return self::with_content( $args, $search, self::paths( $id ), $id );
	}

	/**
	 * @return list<string>
	 */
	private static function paths( int $id ): array {
		$meta = wp_get_attachment_metadata( $id );
		$raw  = is_array( $meta ) && isset( $meta['file'] ) ? $meta['file'] : get_post_meta( $id, '_wp_attached_file', true );
		$file = is_string( $raw ) ? $raw : '';
		if ( '' === $file ) {
			return array();
		}
		$paths = array( $file );
		$sizes = is_array( $meta ) && is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array();
		foreach ( $sizes as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) && '' !== $size['file'] ) {
				$paths[] = path_join( dirname( $file ), $size['file'] );
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * @param array<string, mixed> $args
	 * @param list<string>         $patterns
	 * @param list<string>         $paths
	 * @return list<int>
	 */
	private static function with_content( array $args, array $patterns, array $paths, int $id ): array {
		$query = new \WP_Query();
		$where = static function ( string $sql, \WP_Query $current ) use ( $query, $patterns, $paths, $id ): string {
			if ( $current !== $query ) {
				return $sql;
			}
			global $wpdb;
			$clauses = array(
				$wpdb->prepare( '%i.post_content REGEXP %s', $wpdb->posts, implode( '|', $patterns ) ),
				$wpdb->prepare(
					'EXISTS (SELECT 1 FROM %i WHERE post_id = %i.ID AND meta_key = %s AND meta_value = %s)',
					$wpdb->postmeta,
					$wpdb->posts,
					'_thumbnail_id',
					(string) $id
				),
			);
			foreach ( $paths as $path ) {
				foreach ( array_unique( array( $path, str_replace( '%2F', '/', rawurlencode( $path ) ) ) ) as $spelling ) {
					$clauses[] = $wpdb->prepare( '%i.post_content LIKE %s', $wpdb->posts, '%' . $wpdb->esc_like( '/' . $spelling ) . '%' );
				}
			}
			return $sql . ' AND (' . implode( ' OR ', $clauses ) . ')';
		};
		add_filter( 'posts_where', $where, 10, 2 );
		try {
			return self::extract_ids( $query->query( $args ) );
		} finally {
			remove_filter( 'posts_where', $where, 10 );
		}
	}

	/**
	 * @param array<int, \WP_Post|int> $found
	 * @return list<int>
	 */
	private static function extract_ids( array $found ): array {
		$ids = array();
		foreach ( $found as $item ) {
			if ( is_int( $item ) ) {
				$ids[] = $item;
			} elseif ( $item instanceof \WP_Post ) {
				$ids[] = $item->ID;
			}
		}
		return $ids;
	}
}
