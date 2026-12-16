<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Support\LocalFiles;
use Hypertyr\Wizard\AttachmentLock;

final class MatchingRunner {

	private const LOCK_KEY         = 'matching';
	private const LOCK_LEASE       = 90;
	private const MAX_UPLOAD_BYTES = 52428800;

	public function __construct( private readonly MatchingClient $client ) {}

	public function fetch_quota( string $site_id ): MatchingQuota {
		$quota = $this->client->quota();
		$quota->cache_save( $site_id );
		return $quota;
	}

	/**
	 * @param array<string, string> $binding
	 * @return array{fingerprint:string,quota:MatchingQuota}
	 */
	public function fingerprint_attachment( int $attachment_id, string $site_id, array $binding ): array {
		$path = $binding['path'];
		$size = is_file( $path ) ? filesize( $path ) : false;
		if ( false === $size || $size <= 0 || $size > self::MAX_UPLOAD_BYTES ) {
			throw new MatchingError( esc_html( MatchingError::MISSING_FILE ), '', 422 );
		}
		$bytes = LocalFiles::read( $path );
		if ( false === $bytes || ! hash_equals( $binding['hash'], hash( 'sha256', $bytes ) ) ) {
			throw new MatchingError( esc_html( MatchingError::FILE_CHANGED ), '', 409 );
		}
		if ( isset( $binding['grant_id'] ) && '' !== $binding['grant_id'] ) {
			$live_grant = MatchingStore::read_opt_in_fresh( $attachment_id );
			if ( null === $live_grant || $live_grant['grant_id'] !== $binding['grant_id'] ) {
				throw new MatchingError( esc_html( MatchingError::OPT_IN_REQUIRED ), '', 409 );
			}
		}
		$mime         = (string) wp_get_image_mime( $path );
		$operation_id = MatchingStore::fingerprint_operation_id( $attachment_id, $site_id, $binding['hash'] );
		$result       = $this->send_fingerprint(
			$attachment_id,
			$operation_id,
			array(
				'filename' => basename( $path ),
				'bytes'    => $bytes,
				'mime'     => '' !== $mime ? $mime : 'application/octet-stream',
			)
		);
		unset( $bytes );
		try {
			$this->assert_binding_unchanged( $attachment_id, $binding );
		} catch ( MatchingError $error ) {
			MatchingStore::clear_fingerprint_operation( $attachment_id, $operation_id );
			throw $error;
		}
		MatchingStore::save_fingerprint(
			$attachment_id,
			array(
				'site_id'     => $site_id,
				'file_hash'   => $binding['hash'],
				'fingerprint' => $result['fingerprint'],
			)
		);
		if ( MatchingStore::bound_fingerprint( $attachment_id, $site_id, $binding['hash'] ) !== $result['fingerprint'] ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_UNAVAILABLE ), '', 503 );
		}
		MatchingStore::clear_fingerprint_operation( $attachment_id, $operation_id );
		$result['quota']->cache_save( $site_id );
		return $result;
	}

	/**
	 * @param array{fingerprint:string,batches:list<list<array<string,mixed>>>,quota:MatchingQuota} $context
	 * @return array{0:list<array<string,mixed>>,1:MatchingQuota,2:list<array{hash:string,operation_id:string}>}
	 */
	public function run_compare_batches( int $attachment_id, string $site_id, array $context ): array {
		$quota      = $context['quota'];
		$target_fp  = $context['fingerprint'];
		$by_id      = array();
		$operations = array();
		foreach ( $context['batches'] as $batch ) {
			[ $batch_matches, $quota, $op ] = $this->compare_single_batch(
				$attachment_id,
				$site_id,
				array(
					'fingerprint' => $target_fp,
					'batch'       => $batch,
					'quota'       => $quota,
				)
			);
			$operations[]                   = $op;
			foreach ( $batch_matches as $mid => $entry ) {
				$by_id[ $mid ] = $entry;
			}
		}
		return array( array_values( $by_id ), $quota, $operations );
	}

	/** @param array<string, string> $binding */
	public function assert_binding_unchanged( int $attachment_id, array $binding ): void {
		clearstatcache();
		$current = MatchingCandidates::file_binding( $attachment_id );
		if ( null === $current || ! hash_equals( $binding['hash'], $current['hash'] ) ) {
			throw new MatchingError( esc_html( MatchingError::FILE_CHANGED ), '', 409 );
		}
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public function with_lock( int $attachment_id, callable $callback ): mixed {
		if ( ! AttachmentLock::claim( $attachment_id, self::LOCK_KEY, self::LOCK_LEASE ) ) {
			throw new MatchingError( esc_html( MatchingError::MATCHING_BUSY ), '', 423 );
		}
		$token = AttachmentLock::token( $attachment_id, self::LOCK_KEY );
		try {
			return $callback();
		} finally {
			AttachmentLock::release( $attachment_id, self::LOCK_KEY, $token );
		}
	}

	/**
	 * @param array{fingerprint:string,batch:list<array<string,mixed>>,quota:MatchingQuota} $context
	 * @return array{0:array<int,array<string,mixed>>,1:MatchingQuota,2:array{hash:string,operation_id:string}}
	 */
	private function compare_single_batch( int $attachment_id, string $site_id, array $context ): array {
		$target_fp    = $context['fingerprint'];
		$batch        = $context['batch'];
		$req_hash     = MatchingCandidates::request_hash( $target_fp, $batch );
		$operation_id = MatchingStore::compare_operation_id( $attachment_id, $site_id, $req_hash );
		$op_ref       = array(
			'hash'         => $req_hash,
			'operation_id' => $operation_id,
		);
		$preserved    = MatchingStore::read_completed_compare( $attachment_id, $site_id, $req_hash );
		if ( null !== $preserved ) {
			return array( $preserved, $context['quota'], $op_ref );
		}
		[ $payload, $hash_map ] = $this->batch_payload( $batch );
		try {
			$result = $this->client->compare( $operation_id, $target_fp, $payload );
		} catch ( MatchingError $error ) {
			if ( ! $error->is_retryable() ) {
				MatchingStore::clear_compare_operation( $attachment_id, $req_hash, $operation_id );
			}
			throw $error;
		}
		$matched = $this->index_batch_matches( $result['matches'], $hash_map );
		// Because a later batch can still fail, completed batch results and IDs stay preserved until all batches finish.
		MatchingStore::complete_compare_operation(
			$attachment_id,
			$req_hash,
			array(
				'operation_id' => $operation_id,
				'matches'      => $matched,
			)
		);
		$result['quota']->cache_save( $site_id );
		return array( $matched, $result['quota'], $op_ref );
	}

	/**
	 * @param list<array<string, mixed>> $batch
	 * @return array{0:list<array{attachment_id:int,fingerprint:string}>,1:array<int,string>}
	 */
	private function batch_payload( array $batch ): array {
		$payload  = array();
		$hash_map = array();
		foreach ( $batch as $candidate ) {
			$cid              = is_int( $candidate['attachment_id'] ?? null ) ? $candidate['attachment_id'] : 0;
			$file_hash        = is_string( $candidate['file_hash'] ?? null ) ? $candidate['file_hash'] : '';
			$fingerprint      = is_string( $candidate['fingerprint'] ?? null ) ? $candidate['fingerprint'] : '';
			$hash_map[ $cid ] = $file_hash;
			$payload[]        = array(
				'attachment_id' => $cid,
				'fingerprint'   => $fingerprint,
			);
		}
		return array( $payload, $hash_map );
	}

	/**
	 * @param list<array{attachment_id:int,kind:string}> $matches
	 * @param array<int, string>                         $hash_map
	 * @return array<int, array<string, mixed>>
	 */
	private function index_batch_matches( array $matches, array $hash_map ): array {
		$indexed = array();
		foreach ( $matches as $match ) {
			$mid             = $match['attachment_id'];
			$indexed[ $mid ] = array(
				'attachment_id'       => $mid,
				'kind'                => $match['kind'],
				'candidate_file_hash' => $hash_map[ $mid ] ?? '',
			);
		}
		return $indexed;
	}

	/**
	 * @param array{filename:string,bytes:string,mime:string} $file
	 * @return array{fingerprint:string,quota:MatchingQuota}
	 */
	private function send_fingerprint( int $attachment_id, string $operation_id, array $file ): array {
		try {
			return $this->client->fingerprint( $file, $operation_id );
		} catch ( MatchingError $error ) {
			if ( ! $error->is_retryable() ) {
				MatchingStore::clear_fingerprint_operation( $attachment_id, $operation_id );
			}
			throw $error;
		}
	}
}
