<?php

declare(strict_types=1);

namespace Hypertyr\Support;

final class MetaQuery {

	// Because a foreign OR group would turn our clauses into alternatives.
	/**
	 * @param array<string, mixed>           $args
	 * @param list<array<int|string, mixed>> $clauses
	 * @return array<string, mixed>
	 */
	public static function require_all( array $args, array $clauses ): array {
		if ( ! empty( $args['meta_query'] ) ) {
			$clauses[] = $args['meta_query'];
		}
		$args['meta_query'] = $clauses; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return $args;
	}
}
