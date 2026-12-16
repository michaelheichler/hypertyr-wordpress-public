<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\RenderVersion;

/**
 * @phpstan-import-type Snapshot from AttachmentWrite
 */
final class WithdrawalPublication {

	private const RENDER = '_wp_attachment_metadata';

	private ?\Throwable $listener_failure = null;

	/**
	 * @param Snapshot                 $snapshot
	 * @param array<int|string, mixed> $withdrawn_check
	 */
	public function __construct(
		private readonly array $snapshot,
		private readonly LabelState $label,
		private readonly array $withdrawn_check
	) {}

	public function publish( int $id, callable $validate, callable $owned ): string {
		$previous = $this->snapshot['label'];
		if ( null === $previous ) {
			throw new CopyChanged();
		}
		$raw_render = wp_get_attachment_metadata( $id, true );
		$render     = is_array( $raw_render ) ? $raw_render : array();
		$version    = wp_generate_uuid4();
		$before     = array(
			self::RENDER                => $render,
			AttachmentState::LABEL_META => $previous->to_array(),
			AttachmentState::TEST_META  => $this->snapshot['check'],
		);
		$after      = array(
			self::RENDER                => array_merge( $render, DownloadRendition::NONE, array( RenderVersion::VERSION => $version ) ),
			AttachmentState::LABEL_META => $this->label->to_array(),
			AttachmentState::TEST_META  => $this->withdrawn_check,
		);

		[ $ids, $after ] = self::prepare_updates( $id, $before, $after );
		$validate();
		$owned();
		self::compare_and_publish( $ids, $before, $after );
		AttachmentState::forget_cached_meta( $id );
		DownloadRendition::delete_copies( $id );
		$this->notify( $id, $ids, $after );
		return $version;
	}

	/**
	 * @param array<string, array<int|string, mixed>> $before
	 * @param array<string, array<int|string, mixed>> $after
	 * @return array{0: array<string, int>, 1: array<string, array<int|string, mixed>>}
	 */
	private static function prepare_updates( int $id, array $before, array $after ): array {
		$ids = self::row_ids( $id );
		foreach ( $after as $key => $expected ) {
			$value = sanitize_meta( $key, $expected, 'post', 'attachment' );
			if ( ! is_array( $value ) || ! self::preserves_withdrawal( $key, $expected, $value ) || null !== apply_filters( 'update_post_metadata', null, $id, $key, $value, $before[ $key ] ) ) {
				throw self::write_failed();
			}
			$after[ $key ] = $value;
			do_action( 'update_post_meta', $ids[ $key ], $id, $key, $value );
			do_action( 'update_postmeta', $ids[ $key ], $id, $key, maybe_serialize( $value ) );
		}
		return array( $ids, $after );
	}

	/**
	 * @param array<int|string, mixed> $expected
	 */
	private static function preserves_withdrawal( string $key, array $expected, mixed $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		$keys = match ( $key ) {
			self::RENDER => array( RenderVersion::VERSION, ...array_keys( DownloadRendition::NONE ) ),
			AttachmentState::TEST_META => array( 'id', 'certificate_id', 'withdrawal', 'published', 'stale', 'owner_override' ),
			AttachmentState::LABEL_META => array( 'kind', 'status', 'hash', 'output_hash', 'original', 'source_name' ),
			default => throw self::write_failed(),
		};
		$required = array_fill_keys( $keys, null );
		$project  = static fn ( array $row ): array => array_replace( $required, array_intersect_key( $row, $required ) );
		if ( $project( $value ) !== $project( $expected ) ) {
			return false;
		}
		return AttachmentState::LABEL_META !== $key || ( is_string( $expected['kind'] ?? null ) && self::is_plain_placement( $value['placement'] ?? null, $expected['kind'] ) );
	}

	private static function is_plain_placement( mixed $placement, string $kind ): bool {
		return is_array( $placement ) && ( $placement['kind'] ?? null ) === $kind
			&& empty( $placement['verified_pill'] ) && empty( $placement['detect'] );
	}

	/**
	 * @param array<string, int>                      $ids
	 * @param array<string, array<int|string, mixed>> $after
	 */
	private function notify( int $id, array $ids, array $after ): void {
		try {
			foreach ( $after as $key => $value ) {
				do_action( 'updated_post_meta', $ids[ $key ], $id, $key, $value );
				do_action( 'updated_postmeta', $ids[ $key ], $id, $key, maybe_serialize( $value ) );
			}
		} catch ( \Throwable $failure ) {
			$this->listener_failure = $failure;
		}
	}

	public function report_listener_failure( ?callable $report ): void {
		if ( null === $this->listener_failure ) {
			return;
		}
		if ( null === $report ) {
			throw $this->listener_failure;
		}
		$report( $this->listener_failure );
	}

	/**
	 * @return array<string, int>
	 */
	private static function row_ids( int $id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT meta_key, meta_id FROM %i WHERE post_id = %d AND meta_key IN (%s, %s, %s)',
				$wpdb->postmeta,
				$id,
				self::RENDER,
				AttachmentState::LABEL_META,
				AttachmentState::TEST_META
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw self::write_failed();
		}
		$ids = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && is_string( $row['meta_key'] ?? null ) && is_numeric( $row['meta_id'] ?? null ) ) {
				$ids[ $row['meta_key'] ] = (int) $row['meta_id'];
			}
		}
		if ( 3 !== count( $rows ) || ! isset( $ids[ self::RENDER ], $ids[ AttachmentState::LABEL_META ], $ids[ AttachmentState::TEST_META ] ) ) {
			throw new CopyChanged();
		}
		return $ids;
	}

	/**
	 * @param array<string, int>                      $ids
	 * @param array<string, array<int|string, mixed>> $before
	 * @param array<string, array<int|string, mixed>> $after
	 */
	private static function compare_and_publish( array $ids, array $before, array $after ): void {
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i r JOIN %i l ON l.post_id = r.post_id JOIN %i c ON c.post_id = r.post_id
				 SET r.meta_value = %s, l.meta_value = %s, c.meta_value = %s
				 WHERE r.meta_id = %d AND l.meta_id = %d AND c.meta_id = %d
				 AND BINARY r.meta_value = %s AND BINARY l.meta_value = %s AND BINARY c.meta_value = %s',
				$wpdb->postmeta,
				$wpdb->postmeta,
				$wpdb->postmeta,
				maybe_serialize( $after[ self::RENDER ] ),
				maybe_serialize( $after[ AttachmentState::LABEL_META ] ),
				maybe_serialize( $after[ AttachmentState::TEST_META ] ),
				$ids[ self::RENDER ],
				$ids[ AttachmentState::LABEL_META ],
				$ids[ AttachmentState::TEST_META ],
				maybe_serialize( $before[ self::RENDER ] ),
				maybe_serialize( $before[ AttachmentState::LABEL_META ] ),
				maybe_serialize( $before[ AttachmentState::TEST_META ] )
			)
		);
		if ( false === $changed ) {
			throw self::write_failed();
		}
		if ( 0 === $changed ) {
			throw new CopyChanged();
		}
	}

	private static function write_failed(): LabelError {
		return new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
	}
}
