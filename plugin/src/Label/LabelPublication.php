<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Media\AttachmentState;

/**
 * @phpstan-import-type LeaseValues from AttachmentWrite
 * @phpstan-type MetaRow array{meta_id: int|string, meta_key: string, meta_value: ?string}
 */
final class LabelPublication {

	private const KEYS = array( '_wp_attachment_metadata', AttachmentState::LABEL_META, AttachmentState::TEST_META, AttachmentState::CREDENTIALS_META );

	/**
	 * @param array<int|string, mixed>|null $check
	 * @param array<string, mixed>          $changes
	 */
	public function __construct( private readonly LabelState $label, private readonly ?array $check, private readonly array $changes ) {}

	/**
	 * @param array<string, mixed> $credentials
	 * @return \Closure(array<int|string, mixed>): void
	 */
	public function publisher( int $id, LabelRequest $request, callable $validate, array $credentials = array() ): \Closure {
		$values = array( AttachmentState::LABEL_META => $this->label->to_array() ) + $credentials;
		if ( null !== $this->check && ! $request->refresh ) {
			$check = $this->check;
			unset( $check[ ResultLabels::RENDER_KEY ] );
			if ( isset( $check[ ChosenLabels::RENDER_KEY ] ) ) {
				unset( $check[ ChosenLabels::RENDER_KEY ], $check[ ChosenLabels::WAITING_KEY ] );
			}
			$check['owner_override']              = empty( $this->label->placement['verified_pill'] ) && empty( $this->label->placement['detect'] );
			$values[ AttachmentState::TEST_META ] = array_merge( $check, $this->changes );
			if ( $request->owner_relabel ) {
				unset( $values[ AttachmentState::TEST_META ]['withdrawal'] );
			}
		}
		return static fn ( array $render ) => self::save( $id, array( '_wp_attachment_metadata' => $render ) + $values, $validate );
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public static function save( int $id, array $values, callable $validate ): void {
		global $wpdb;
		if ( array() !== array_diff( array_keys( $values ), self::KEYS ) ) {
			throw self::failed();
		}
		$rows    = self::rows( $id, $values );
		$inserts = array();
		foreach ( $values as $key => $value ) {
			$row = $rows[ $key ] ?? null;
			if ( sanitize_meta( $key, $value, 'post', 'attachment' ) !== $value ) {
				throw self::failed();
			}
			$adding = null === $row;
			$hook   = $adding ? 'add_post_metadata' : 'update_post_metadata';
			if ( null !== apply_filters( $hook, null, $id, $key, $value, $adding ? false : '' ) ) {
				throw self::failed();
			}
			if ( $adding ) {
				do_action( 'add_post_meta', $id, $key, $value );
			} else {
				do_action( 'update_post_meta', (int) $row['meta_id'], $id, $key, $value );
				do_action( 'update_postmeta', (int) $row['meta_id'], $id, $key, maybe_serialize( $value ) );
			}
			$inserts[] = array( $row['meta_id'] ?? 0, $id, $key, maybe_serialize( $value ) );
		}
		if ( self::rows( $id, $values ) !== $rows ) {
			throw new CopyChanged();
		}
		$validate();
		$lease   = AttachmentWrite::lease_values( $id );
		$written = count( $rows ) === count( $values ) ? self::update_existing( $id, $values, $lease ) : self::insert_rows( array_pad( $inserts, count( self::KEYS ), array( 0, $id, '', '' ) ), $lease );
		if ( 0 === $written && ! self::lease_held( $lease ) ) {
			throw AttachmentWrite::busy();
		}
		if ( false === $written ) {
			throw self::failed();
		}
		AttachmentState::forget_cached_meta( $id );
		self::notify_saved( $id, $values, $rows );
	}

	/**
	 * @param array<string, mixed>   $values
	 * @param array<string, MetaRow> $rows
	 */
	private static function notify_saved( int $id, array $values, array $rows ): void {
		$published = self::rows( $id, $values );
		foreach ( $values as $key => $value ) {
			$row_id = isset( $published[ $key ] ) ? (int) $published[ $key ]['meta_id'] : 0;
			if ( isset( $rows[ $key ] ) ) {
				do_action( 'updated_post_meta', $row_id, $id, $key, $value );
				do_action( 'updated_postmeta', $row_id, $id, $key, maybe_serialize( $value ) );
			} else {
				do_action( 'added_post_meta', $row_id, $id, $key, $value );
			}
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param LeaseValues          $lease
	 */
	private static function update_existing( int $id, array $values, array $lease ): int|bool {
		global $wpdb;
		$cases = array();
		foreach ( $values as $key => $value ) {
			array_push( $cases, $key, maybe_serialize( $value ) );
		}
		return $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meta_value = CASE meta_key ' . implode( ' ', array_fill( 0, count( $values ), 'WHEN %s THEN %s' ) ) . ' END WHERE post_id = %d AND meta_key IN (' . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ') AND EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND BINARY option_value = %s AND UNIX_TIMESTAMP() < %d FOR UPDATE)',
				array_merge( array( $wpdb->postmeta ), $cases, array( $id ), array_keys( $values ), $lease )
			)
		);
	}

	/**
	 * @param LeaseValues $lease
	 */
	private static function lease_held( array $lease ): bool {
		global $wpdb;
		[ $options, $name, $token, $expires ] = $lease;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND BINARY option_value = %s AND UNIX_TIMESTAMP() < %d FOR UPDATE)', $options, $name, $token, $expires ) );
	}

	/**
	 * @param list<array{0: int|string, 1: int, 2: string, 3: mixed}> $inserts
	 * @param LeaseValues                                             $lease
	 */
	private static function insert_rows( array $inserts, array $lease ): int|bool {
		global $wpdb;
		[ $first, $second, $third, $fourth ]  = $inserts;
		[ $options, $name, $token, $expires ] = $lease;
		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (meta_id, post_id, meta_key, meta_value) SELECT mid, pid, mkey, mvalue FROM (SELECT NULLIF(%d, 0) AS mid, %d AS pid, %s AS mkey, %s AS mvalue UNION ALL SELECT NULLIF(%d, 0) AS mid, %d AS pid, %s AS mkey, %s AS mvalue UNION ALL SELECT NULLIF(%d, 0) AS mid, %d AS pid, %s AS mkey, %s AS mvalue UNION ALL SELECT NULLIF(%d, 0) AS mid, %d AS pid, %s AS mkey, %s AS mvalue) AS incoming WHERE EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND BINARY option_value = %s AND UNIX_TIMESTAMP() < %d FOR UPDATE) AND incoming.mkey <> '' ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)",
				$wpdb->postmeta,
				$first[0],
				$first[1],
				$first[2],
				$first[3],
				$second[0],
				$second[1],
				$second[2],
				$second[3],
				$third[0],
				$third[1],
				$third[2],
				$third[3],
				$fourth[0],
				$fourth[1],
				$fourth[2],
				$fourth[3],
				$options,
				$name,
				$token,
				$expires
			)
		);
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, MetaRow>
	 */
	private static function rows( int $id, array $values ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_key, meta_value FROM %i WHERE post_id = %d AND meta_key IN (%s, %s, %s, %s) ORDER BY meta_id', $wpdb->postmeta, $id, '_wp_attachment_metadata', AttachmentState::LABEL_META, AttachmentState::TEST_META, AttachmentState::CREDENTIALS_META ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			throw self::failed();
		}
		$indexed = array();
		foreach ( $rows as $row ) {
			if (
				! is_array( $row )
				|| ! isset( $row['meta_id'], $row['meta_key'] )
				|| ( ! is_int( $row['meta_id'] ) && ! is_string( $row['meta_id'] ) )
				|| ! is_string( $row['meta_key'] )
				|| ! array_key_exists( 'meta_value', $row )
				|| ( null !== $row['meta_value'] && ! is_string( $row['meta_value'] ) )
			) {
				throw self::failed();
			}
			$key = $row['meta_key'];
			if ( isset( $indexed[ $key ] ) ) {
				throw self::failed();
			}
			$indexed[ $key ] = $row;
		}
		return array_intersect_key( $indexed, $values );
	}

	private static function failed(): LabelError {
		return new LabelError( 'write_failed', esc_html__( 'The labelled image could not be written.', 'hypertyr' ) );
	}
}
