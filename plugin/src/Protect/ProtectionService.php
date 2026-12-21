<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Api\ApiError;
use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Connection\Connection;
use Hypertyr\Support\PlanSettings;
use Hypertyr\Support\Settings;

/** @phpstan-type Policy array{download: string, training: string, revision: string, patterns: list<string>, site_reservation: bool, image_reservation: bool} */
final class ProtectionService {

	public const OPTION = 'hypertyr_protection_policy';

	private static function binding(): string {
		$account = Connection::effective_account();
		$key     = Connection::key();
		return ! $account->can( 'download_protection' ) || ! $key || '' === $account->site_id
			? ''
			: hash_hmac( 'sha256', home_url() . '|' . get_current_blog_id() . '|' . $account->site_id . '|' . $account->connection_verified_at, $key );
	}

	private static function serial( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/', $value );
	}

	/**
	 * @param array<mixed> $record
	 * @return Policy|null
	 */
	private static function validated( array $record ): ?array {
		$download = $record['download'] ?? null;
		$training = $record['training'] ?? null;
		$revision = $record['revision'] ?? null;
		$patterns = $record['patterns'] ?? null;
		if ( ! is_string( $download ) || ! ProtectionMode::tryFrom( $download ) || ! is_string( $training ) || ! AiProtection::tryFrom( $training ) || ! is_string( $revision ) || ! self::serial( $revision ) ) {
			return null;
		}
		$site   = $record['site_reservation'] ?? null;
		$images = $record['image_reservation'] ?? null;
		if ( ( 'site' === $training ) !== $site || ( 'off' !== $training ) !== $images || ! is_array( $patterns ) || ! array_is_list( $patterns ) || ( array() !== $patterns ) !== $images || count( $patterns ) > 64 ) {
			return null;
		}
		foreach ( $patterns as $pattern ) {
			if ( ! is_string( $pattern ) || 1 !== preg_match( '/\A\*\.[a-z0-9]{2,8}\z/i', $pattern ) ) {
				return null;
			}
		}
		return array(
			'download'          => $download,
			'training'          => $training,
			'revision'          => $revision,
			'patterns'          => array_values( array_unique( $patterns ) ),
			'site_reservation'  => $site,
			'image_reservation' => $images,
		);
	}

	/** @return Policy|null */
	public static function current(): ?array {
		$record = get_option( self::OPTION );
		if ( ! is_array( $record ) || empty( $record['binding'] ) || self::binding() !== $record['binding'] ) {
			return null;
		}
		return self::validated( $record );
	}

	public static function configure( string $download, string $training ): void {
		$binding = self::binding();
		if ( '' === $binding || ( 'off' !== $training && ! Connection::effective_account()->can( 'protect' ) ) ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		$response = ProtectionClient::request(
			'policy',
			array(
				'download' => $download,
				'training' => $training,
			)
		);
		$policy   = self::validated( $response );
		if ( null === $policy || $policy['download'] !== $download || $policy['training'] !== $training || self::binding() !== $binding ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		update_option( self::OPTION, $policy + array( 'binding' => $binding ), false );
		if ( self::current() !== $policy ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		TdmRep::flush_cache();
	}

	/** @param array<mixed> $input */
	public static function settings( array $input ): void {
		if ( ! isset( $input['download_protection'] ) && ! isset( $input['ai_protection'] ) ) {
			return;
		}
		$account  = Connection::effective_account();
		$visible  = PlanSettings::visible( $account );
		$clean    = Settings::sanitize( array_merge( $visible, $input ) );
		$download = $clean['download_protection'];
		$training = $account->can( 'protect' ) ? $clean['ai_protection'] : 'off';
		$previous = self::current();
		if ( ( $previous['download'] ?? 'open' ) === $download && ( $previous['training'] ?? 'off' ) === $training ) {
			// An explicit retry can repair a lost policy reply. Keep hUp independent.
			if ( null === $previous || $visible['signed_c2pa_declaration'] !== $clean['signed_c2pa_declaration'] || $visible['declarant_role'] !== $clean['declarant_role'] ) {
				return;
			}
		}
		if ( 'open' !== $download ) {
			PrivateCopies::require_storage();
		}
		self::configure( $download, $training );
	}

	public static function reservation( int $id, bool $choice ): bool {
		$policy = self::current();
		if ( null === $policy ) {
			if ( ! $choice ) {
				return false;
			}
			// A site can reserve a single image while the site-wide default stays off.
			self::configure( 'open', 'off' );
			$policy = self::current();
		}
		if ( null === $policy || ! Connection::effective_account()->can( 'protect' ) ) {
			throw new ApiError( esc_html( ApiError::NOT_CONNECTED ) );
		}
		$ref    = hash_hmac( 'sha256', 'image|' . $id, self::binding() );
		$result = ProtectionClient::request(
			'reservations',
			array(
				'revision' => $policy['revision'],
				'items'    => array(
					array(
						'ref'    => $ref,
						'optout' => $choice,
					),
				),
			)
		);
		if ( ( $result['revision'] ?? null ) !== $policy['revision'] || self::current() !== $policy ) {
			throw new ApiError( esc_html( ApiError::SERVER ) );
		}
		if ( array( $ref ) === ( $result['reserved'] ?? null ) && array() === ( $result['permitted'] ?? null ) ) {
			return true;
		}
		if ( array( $ref ) === ( $result['permitted'] ?? null ) && array() === ( $result['reserved'] ?? null ) ) {
			return false;
		}
		throw new ApiError( esc_html( ApiError::SERVER ) );
	}

	public static function allows_download( string $ref, string $size, bool $credited ): bool {
		$policy = self::current();
		if ( ! $credited || 'credited' !== ( $policy['download'] ?? null ) || ! in_array( $size, array( 'big', 'small' ), true ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $ref ) ) {
			return false;
		}
		$payload = array(
			'revision'  => $policy['revision'],
			'ref'       => $ref,
			'size'      => $size,
			'challenge' => bin2hex( random_bytes( 16 ) ),
		);
		try {
			$reply = ProtectionClient::request( 'download', $payload + array( 'credited' => true ) );
		} catch ( ApiError ) {
			return false;
		}
		foreach ( $payload as $field => $value ) {
			if ( ( $reply[ $field ] ?? null ) !== $value ) {
				return false;
			}
		}
		$expires = $reply['expires_at'] ?? null;
		$now     = time();
		return is_int( $expires ) && $expires > $now && $expires <= $now + 30
			&& self::serial( $reply['grant'] ?? null ) && self::current() === $policy;
	}
}
