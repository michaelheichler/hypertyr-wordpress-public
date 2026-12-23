<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Check\CheckStatus;
use Hypertyr\Check\CheckSubmission;
use Hypertyr\Check\ResultTier;
use Hypertyr\Jobs\StepFailures;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\MetaQuery;

final class Overview {

	public const RECENT = 5;

	// Because the Check date sits inside serialized meta, SQL cannot sort by it.
	public const RECENT_WINDOW = 50;

	/**
	 * @return array{counts: array{labelled: int, unlabelled: int, ai_unlabelled: int, running: int}, links: array{unlabelled: string, ai_unlabelled: string}, recent: list<array{id: int, title: string, thumbnail: ?string, edit_url: string, status: ?string, tier: ?string, at: int}>, failures: array<int, mixed>}
	 */
	public static function build(): array {
		return array(
			'counts'   => array(
				'labelled'      => self::count( self::labelled() ),
				'unlabelled'    => self::count( LabelFilter::query_args( array(), LabelFilter::UNLABELLED ) ),
				'ai_unlabelled' => self::count( LabelFilter::query_args( array(), LabelFilter::AI_UNLABELLED ) ),
				'running'       => self::count( self::running() ),
			),
			'links'    => array(
				'unlabelled'    => self::library_view( LabelFilter::UNLABELLED ),
				'ai_unlabelled' => self::library_view( LabelFilter::AI_UNLABELLED ),
			),
			'recent'   => self::recent(),
			'failures' => array_values( array_filter( StepFailures::recent(), static fn ( array $failure ): bool => current_user_can( 'edit_post', $failure['id'] ) ) ),
		);
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private static function count( array $args ): int {
		$query = new \WP_Query(
			$args + array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return (int) $query->found_posts;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function labelled(): array {
		return MetaQuery::require_all(
			array( 'post_mime_type' => AttachmentState::MIMES ),
			array(
				array(
					'key'     => AttachmentState::LABEL_META,
					'compare' => 'EXISTS',
				),
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function running(): array {
		$pending = array(
			'relation' => 'OR',
			array(
				'key'     => CheckSubmission::META,
				'compare' => 'EXISTS',
			),
		);
		foreach ( array( CheckStatus::Queued, CheckStatus::Processing ) as $status ) {
			$pending[ $status->value ] = array(
				'key'     => AttachmentState::TEST_META,
				'value'   => sprintf( '"status";s:%d:"%s"', strlen( $status->value ), $status->value ),
				'compare' => 'LIKE',
			);
		}
		return MetaQuery::require_all( array(), array( $pending ) );
	}

	// Because the grid view of the library offers no AI provenance filter.
	private static function library_view( string $view ): string {
		return add_query_arg(
			array(
				'mode'             => 'list',
				LabelFilter::PARAM => $view,
			),
			admin_url( 'upload.php' )
		);
	}

	/**
	 * @return list<array{id: int, title: string, thumbnail: ?string, edit_url: string, status: ?string, tier: ?string, at: int}>
	 */
	private static function recent(): array {
		$checked = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => self::RECENT_WINDOW,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => AttachmentState::TEST_META,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => CheckSubmission::META,
						'compare' => 'EXISTS',
					),
				),
				'no_found_rows'  => true,
			)
		);
		$checked = array_filter( $checked, static fn ( \WP_Post $post ): bool => current_user_can( 'edit_post', $post->ID ) );
		$rows    = array_map( static fn ( \WP_Post $post ): array => self::row( $post ), $checked );
		$rows    = array_values( array_filter( $rows, static fn ( array $row ): bool => null !== $row['status'] ) );
		usort( $rows, static fn ( array $a, array $b ): int => $b['at'] <=> $a['at'] );
		return array_slice( $rows, 0, self::RECENT );
	}

	/**
	 * @return array{id: int, title: string, thumbnail: ?string, edit_url: string, status: ?string, tier: ?string, at: int}
	 */
	private static function row( \WP_Post $post ): array {
		$test     = CheckSubmission::for_display( $post->ID );
		$status   = CheckStatus::of( $test );
		$finished = CheckStatus::Complete === $status;
		$thumb    = wp_get_attachment_image_url( $post->ID, 'thumbnail' );
		$at       = $test['finished_at'] ?? $test['started_at'] ?? 0;
		return array(
			'id'        => $post->ID,
			'title'     => get_the_title( $post ),
			'thumbnail' => $thumb ? $thumb : null,
			'edit_url'  => (string) get_edit_post_link( $post->ID, 'raw' ),
			'status'    => $status?->value,
			'tier'      => $finished ? ( ResultTier::of( $test ) ?? ResultTier::Diffuse )->value : null,
			'at'        => is_int( $at ) || is_numeric( $at ) ? (int) $at : 0,
		);
	}
}
