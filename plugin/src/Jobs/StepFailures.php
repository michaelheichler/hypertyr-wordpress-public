<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Brand\TrustProfile;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Label\RenderArtwork;

// Persists terminal background step failures so admins see them and can retry cleanly.
final class StepFailures {

	public const META        = '_hypertyr_step_failure';
	public const RETRY_META  = '_hypertyr_step_retries';
	public const MAX_RETRIES = 6;
	private const RETRY_TTL  = 3600;

	/**
	 * @return array{kind: string, message: string, at: int, retryable: bool, check_id?: string, restart_token?: string}|null
	 */
	public static function get( int $attachment_id, ?TrustProfile $profile = null ): ?array {
		AttachmentState::forget_cached_meta( $attachment_id );
		$stored = self::stored( $attachment_id );
		$kind   = $stored['kind'] ?? null;
		if ( ! is_string( $kind ) || '' === $kind ) {
			return null;
		}
		$job      = is_array( $stored['job'] ?? null ) ? $stored['job'] : array();
		$check_id = $job['check_id'] ?? null;
		if ( in_array( $kind, array( 'poll', 'certify', 'link' ), true ) && isset( $job['check_id'] ) ) {
			if ( ( AttachmentState::test( $attachment_id )['id'] ?? null ) !== $check_id ) {
				self::consume( $attachment_id, $stored );
				return null;
			}
		}
		$failure = self::failure_details( $kind, $stored, $check_id );
		if ( RenderJob::retryable( $job['render'] ?? null, $profile ) ) {
			return $failure;
		}
		$recovery = self::artwork_recovery( $attachment_id, $kind, $job, $stored['token'] ?? null, $profile );
		if ( null === $recovery ) {
			self::consume( $attachment_id, $stored );
			return null;
		}
		$recovery['retryable'] = $recovery['retryable'] && $failure['retryable'];
		return array_replace( $failure, $recovery );
	}

	/**
	 * @param array<int|string, mixed> $stored
	 * @return array{kind: string, message: string, at: int, retryable: bool, check_id?: string}
	 */
	private static function failure_details( string $kind, array $stored, mixed $check_id ): array {
		$failure = array(
			'kind'      => $kind,
			'message'   => is_string( $stored['message'] ?? null ) ? $stored['message'] : '',
			'at'        => is_numeric( $stored['at'] ?? null ) ? (int) $stored['at'] : 0,
			'retryable' => ! empty( $stored['retryable'] ),
		);
		if ( is_string( $check_id ) ) {
			$failure['check_id'] = $check_id;
		}
		return $failure;
	}

	/**
	 * @param array<int|string, mixed> $job
	 * @return array{message: string, retryable: bool, restart_token?: string}|null
	 */
	private static function artwork_recovery( int $id, string $kind, array $job, mixed $token, ?TrustProfile $profile ): ?array {
		if ( 'link' !== $kind || ! isset( $job['version'] ) ) {
			return array(
				'message'   => RenderArtwork::missing( 'pin_not_found' )->getMessage(),
				'retryable' => false,
			);
		}
		if ( ! LinkRestart::matches( $id, $job ) ) {
			return null;
		}
		$available = is_string( $token ) && '' !== $token && LinkRestart::available( $id, $profile );
		$recovery  = array(
			'message'   => LinkRestart::message( $available ),
			'retryable' => $available,
		);
		if ( $available ) {
			$recovery['restart_token'] = $token;
		}
		return $recovery;
	}

	public static function record( int $attachment_id, string $kind, string $message ): void {
		self::record_job( $attachment_id, array( $kind => array() ), $message );
	}

	/** @param non-empty-array<string, array<string, mixed>> $step */
	public static function record_job( int $attachment_id, array $step, string $message ): void {
		$kind = array_key_first( $step );
		if ( ! is_string( $kind ) ) {
			return;
		}
		self::save(
			$attachment_id,
			array(
				'kind'      => sanitize_key( $kind ),
				'job'       => $step[ $kind ],
				'token'     => wp_generate_uuid4(),
				'message'   => sanitize_text_field( $message ),
				'at'        => time(),
				'retryable' => true,
			)
		);
	}

	/** @param array<int|string, mixed> $failure */
	public static function consume( int $attachment_id, array $failure ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE post_id = %d AND meta_key = %s AND BINARY meta_value = %s',
				$wpdb->postmeta,
				$attachment_id,
				self::META,
				maybe_serialize( $failure )
			)
		);
		AttachmentState::forget_cached_meta( $attachment_id );
	}

	/** @return array<int|string, mixed> */
	public static function stored( int $attachment_id ): array {
		$stored = get_post_meta( $attachment_id, self::META, true );
		return is_array( $stored ) ? $stored : array();
	}

	/** @param array<string, mixed> $failure */
	private static function save( int $attachment_id, array $failure ): void {
		update_post_meta( $attachment_id, self::META, $failure );
		AttachmentState::forget_cached_meta( $attachment_id );
	}

	public static function clear( int $attachment_id ): void {
		delete_post_meta( $attachment_id, self::META );
		AttachmentState::forget_cached_meta( $attachment_id );
	}

	public static function can_retry( string $hook, int $attachment_id, string $operation = '' ): bool {
		$key    = sanitize_key( $hook );
		$stored = self::retry_map( $attachment_id );
		$entry  = is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : array();
		if ( ( $entry['operation'] ?? '' ) !== $operation ) {
			$entry = array();
		}
		$now   = time();
		$first = is_numeric( $entry['at'] ?? null ) ? (int) $entry['at'] : $now;
		$count = is_numeric( $entry['count'] ?? null ) ? (int) $entry['count'] : 0;
		if ( $count >= self::MAX_RETRIES || $now - $first >= self::RETRY_TTL ) {
			return false;
		}
		$stored[ $key ] = array(
			'count'     => $count + 1,
			'at'        => $first,
			'operation' => $operation,
		);
		self::save_retry_map( $attachment_id, $stored );
		return true;
	}

	public static function reset_retries( string $hook, int $attachment_id ): void {
		$key    = sanitize_key( $hook );
		$stored = self::retry_map( $attachment_id );
		if ( isset( $stored[ $key ] ) ) {
			unset( $stored[ $key ] );
			self::save_retry_map( $attachment_id, $stored );
		}
	}

	/** @return array<int|string, mixed> */
	private static function retry_map( int $attachment_id ): array {
		$stored = get_post_meta( $attachment_id, self::RETRY_META, true );
		return is_array( $stored ) ? $stored : array();
	}

	/** @param array<int|string, mixed> $map */
	private static function save_retry_map( int $attachment_id, array $map ): void {
		if ( array() === $map ) {
			delete_post_meta( $attachment_id, self::RETRY_META );
			return;
		}
		update_post_meta( $attachment_id, self::RETRY_META, $map );
	}

	/**
	 * @return list<array{id: int, title: string, edit_url: string, kind: string, check_id: ?string, message: string, at: int, retryable: bool, restart_token?: string}>
	 */
	public static function recent( int $limit = 10 ): array {
		$posts = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => $limit,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'meta_key'       => self::META,
				'no_found_rows'  => true,
			)
		);
		$rows  = array();
		foreach ( $posts as $post ) {
			$failure = self::get( $post->ID );
			if ( null === $failure ) {
				continue;
			}
			$rows[] = array(
				'id'       => $post->ID,
				'title'    => get_the_title( $post ),
				'edit_url' => (string) get_edit_post_link( $post->ID, 'raw' ),
				'kind'     => $failure['kind'],
				'check_id' => $failure['check_id'] ?? null,
			) + $failure;
		}
		return $rows;
	}
}
