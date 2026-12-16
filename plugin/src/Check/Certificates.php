<?php

declare(strict_types=1);

namespace Hypertyr\Check;

use Hypertyr\Api\ApiError;
use Hypertyr\Api\Client;
use Hypertyr\Connection\Connection;
use Hypertyr\Label\QrMatrix;
use Hypertyr\Media\AttachmentState;

final class Certificates {

	public const PUBLICATION_META = '_hypertyr_certificate_public';
	private const FACTS_TTL       = 15 * MINUTE_IN_SECONDS;
	public const NEGATIVE_TTL     = 60;
	private const FAILED_SENTINEL = '__hypertyr_failed';

	public static function wants_publication( int $attachment_id ): bool {
		return '1' === get_post_meta( $attachment_id, self::PUBLICATION_META, true );
	}

	public function __construct( private readonly Client $client ) {}

	public static function create(): self {
		return new self( Connection::client() );
	}

	public static function active_id( int $attachment_id ): ?string {
		$test    = AttachmentState::test( $attachment_id );
		$cert_id = self::certificate_id( $test );
		return null !== $cert_id && empty( $test['stale'] ) && CheckVerdict::of( $test )?->is_public() && self::is_published( $test ) ? $cert_id : null;
	}

	public static function linked_id( int $attachment_id ): ?string {
		$test    = AttachmentState::test( $attachment_id );
		$cert_id = self::certificate_id( $test );
		$unclear = CheckVerdict::Diffuse === CheckVerdict::of( $test );
		return null !== $cert_id && self::label_matches( $attachment_id ) && $unclear && empty( $test['stale'] ) && self::is_published( $test ) ? $cert_id : null;
	}

	public static function label_matches( int $attachment_id ): bool {
		$test  = AttachmentState::test( $attachment_id );
		$state = AttachmentState::label_state( $attachment_id );
		if ( null === $state ) {
			return false;
		}
		if ( ResultTier::Diffuse === ResultTier::of( $test ) ) {
			return ( $test['chosen_label'] ?? null ) === $state->kind->value;
		}
		return empty( $test['owner_override'] );
	}

	// Because records from before private Certificates were always shared.
	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function is_published( array $test ): bool {
		return null !== self::certificate_id( $test ) && false !== ( $test['published'] ?? true );
	}

	/**
	 * @param array<int|string, mixed> $test
	 */
	private static function certificate_id( array $test ): ?string {
		$id = $test['certificate_id'] ?? null;
		return is_string( $id ) && '' !== $id ? $id : null;
	}

	/**
	 * @return array<int|string, mixed>
	 */
	public function publish( int $attachment_id, ?string $check_id = null ): array {
		AttachmentState::forget_cached_meta( $attachment_id );
		$test = AttachmentState::test( $attachment_id );
		if ( null !== $check_id && ( $test['id'] ?? null ) !== $check_id ) {
			return $test;
		}
		$cert_id = self::certificate_id( $test );
		if ( ( ! empty( $test['owner_override'] ) && ! self::label_matches( $attachment_id ) ) || ! self::wants_publication( $attachment_id ) || null === $cert_id || self::is_published( $test ) ) {
			return $test;
		}
		$this->client->publish_certificate( $cert_id );
		return self::mark_published( $attachment_id, $test );
	}

	/**
	 * @param array<int|string, mixed> $test
	 * @return array<int|string, mixed>
	 */
	private static function mark_published( int $attachment_id, array $test ): array {
		AttachmentState::forget_cached_meta( $attachment_id );
		$current = AttachmentState::test( $attachment_id );
		if ( ( $current['id'] ?? null ) !== ( $test['id'] ?? null ) || ( $current['certificate_id'] ?? null ) !== ( $test['certificate_id'] ?? null ) ) {
			return $current;
		}
		$published = array( 'published' => true ) + $current;
		return AttachmentState::replace_test( $attachment_id, $current, $published ) ? $published : AttachmentState::test( $attachment_id );
	}

	public function qr( string $certificate_id ): ?QrMatrix {
		$facts = $this->facts( $certificate_id );
		if ( 'active' !== ( $facts['status'] ?? '' ) ) {
			return null;
		}
		$qr      = $facts['qr'] ?? null;
		$modules = is_array( $qr ) && is_array( $qr['modules'] ?? null ) ? $qr['modules'] : array();
		return QrMatrix::from_rows( $modules );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function facts( string $certificate_id, bool $fresh = false ): array {
		if ( ! Connection::is_usable() ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		$key    = 'hypertyr_facts_' . hash( 'sha256', $certificate_id );
		$cached = $fresh ? null : self::cached_facts( $key );
		if ( null !== $cached ) {
			return $cached;
		}
		// Public facts route uses a short timeout and negative-caches transient failures so outages cannot stall PHP-FPM.
		try {
			$facts = $this->client->get_public_json( '/api/v1/public/facts/' . rawurlencode( $certificate_id ) );
		} catch ( ApiError $error ) {
			if ( $error->is_transient() ) {
				set_transient( $key, array( self::FAILED_SENTINEL => true ), self::NEGATIVE_TTL );
			}
			throw $error;
		}
		set_transient( $key, $facts, self::FACTS_TTL );
		return $facts;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function cached_facts( string $key ): ?array {
		$cached = get_transient( $key );
		if ( ! is_array( $cached ) ) {
			return null;
		}
		if ( ! empty( $cached[ self::FAILED_SENTINEL ] ) ) {
			throw new ApiError( esc_html( ApiError::UNREACHABLE ), esc_html__( 'The hypertyr service could not be reached.', 'hypertyr' ) );
		}
		return array_filter( $cached, 'is_string', ARRAY_FILTER_USE_KEY );
	}
}
