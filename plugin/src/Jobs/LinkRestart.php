<?php

declare(strict_types=1);

namespace Hypertyr\Jobs;

use Hypertyr\Brand\ArtworkTrust;
use Hypertyr\Brand\BrandVerificationException;
use Hypertyr\Brand\SiteAssetStore;
use Hypertyr\Brand\TrustProfile;
use Hypertyr\Check\CheckIdentity;
use Hypertyr\Connection\Connection;
use Hypertyr\Label\AttachmentWrite;
use Hypertyr\Label\ChosenLabels;
use Hypertyr\Label\LabelError;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\RenderVersion;

final class LinkRestart {

	/**
	 * @param array<int|string, mixed> $check
	 * @return array<int|string, mixed>|null
	 */
	public static function stop( int $id, array $check, string $version ): ?array {
		// Read the latest Check because certification can succeed before a download refresh fails.
		$current = self::pending_check( $id, $check, $version );
		if ( null === $current ) {
			return null;
		}
		$next = self::clear_pending( $id, $current );
		if ( null === $next && null !== self::pending_check( $id, $current, $version ) ) {
			Jobs::schedule_link_retry( $id, 60 );
		}
		return $next;
	}

	/**
	 * @param array<int|string, mixed> $current
	 * @return array<int|string, mixed>|null
	 */
	private static function clear_pending( int $id, array $current ): ?array {
		$next = $current;
		unset( $next[ ChosenLabels::WAITING_KEY ], $next[ ChosenLabels::RENDER_KEY ] );
		try {
			return AttachmentState::replace_test( $id, $current, $next ) ? $next : null;
		} catch ( LabelError $error ) {
			if ( AttachmentWrite::BUSY !== $error->reason ) {
				throw $error;
			}
			return null;
		}
	}

	/**
	 * @param array<int|string, mixed> $expected
	 * @return array<int|string, mixed>|null
	 */
	private static function pending_check( int $id, array $expected, string $version ): ?array {
		AttachmentState::forget_cached_meta( $id );
		$current = AttachmentState::test( $id );
		if ( ! self::same_image( $id, $current, $version, $expected['owner_override'] ?? null ) ) {
			return null;
		}
		if ( ! self::same_attempt( $current, $expected ) ) {
			return null;
		}
		return self::same_choice( $id, $current['chosen_label'] ?? null, $expected['chosen_label'] ?? null ) ? $current : null;
	}

	/** @param array<int|string, mixed> $current */
	private static function same_image( int $id, array $current, mixed $version, mixed $override ): bool {
		return empty( $current['stale'] )
			&& RenderVersion::get( $id ) === $version
			&& ( $current['owner_override'] ?? null ) === $override;
	}

	/**
	 * @param array<int|string, mixed> $current
	 * @param array<int|string, mixed> $expected
	 */
	private static function same_attempt( array $current, array $expected ): bool {
		foreach ( array( 'id', ChosenLabels::WAITING_KEY, ChosenLabels::RENDER_KEY ) as $key ) {
			if ( ( $current[ $key ] ?? null ) !== ( $expected[ $key ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	private static function same_choice( int $id, mixed $chosen, mixed $expected ): bool {
		return $chosen === $expected || ( null === $expected && AttachmentState::applied_kind( $id ) === $chosen );
	}

	/** @param array<int|string, mixed> $job */
	public static function matches( int $id, array $job ): bool {
		AttachmentState::forget_cached_meta( $id );
		$check = AttachmentState::test( $id );
		if ( ! self::same_image( $id, $check, $job['version'] ?? null, $job['owner_override'] ?? null ) ) {
			return false;
		}
		return ( $check['id'] ?? null ) === ( $job['check_id'] ?? null )
			&& ( $job['chosen_label'] ?? null ) === ( $check['chosen_label'] ?? null )
			&& empty( $check[ ChosenLabels::WAITING_KEY ] )
			&& ! isset( $check[ ChosenLabels::RENDER_KEY ] );
	}

	public static function available( int $id, ?TrustProfile $profile ): bool {
		$profile ??= ArtworkTrust::current();
		if ( ! $profile?->requires_product_lockups() || ! Connection::is_usable() || null === AttachmentState::label_state( $id ) ) {
			return false;
		}
		try {
			SiteAssetStore::for_current_site()->read_active_product_lockups( $profile );
			return true;
		} catch ( BrandVerificationException ) {
			return false;
		}
	}

	public static function message( bool $available ): string {
		return $available
			? __( 'The original artwork for the Certificate link is unavailable. "Try again" starts a new link with the currently verified artwork.', 'hypertyr' )
			: __( 'The Certificate link requires verified artwork and an active connection.', 'hypertyr' );
	}

	/** @param array<int|string, mixed> $job */
	public static function start( int $id, string $check_id, array $job, ?TrustProfile $profile ): bool {
		if ( ! self::available( $id, $profile ) ) {
			throw new LabelError( 'missing_artwork', esc_html( self::message( false ) ) );
		}
		$render = RenderJob::capture_required( $profile );
		if ( null === $render ) {
			throw new LabelError( 'missing_artwork', esc_html( self::message( false ) ) );
		}
		if ( ! self::matches( $id, $job ) ) {
			throw CheckIdentity::replaced();
		}
		return ChosenLabels::create( $render, $profile )->link_when_issued( $id, $check_id );
	}
}
