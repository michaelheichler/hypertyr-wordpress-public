<?php

declare(strict_types=1);

namespace Hypertyr\Brand;

final class SiteSerialPolicy {

	public static function assert_primary_only_allowed( TrustProfile $profile ): void {
		if ( $profile->requires_product_lockups() ) {
			throw new BrandVerificationException( 'incomplete_pack', 'A signed product lockup companion is required for this trust profile.' );
		}
	}

	public static function evaluate_verified( SiteBrandState $state, VerifiedPack|VerifiedBundle $verified ): ?ReleasePointer {
		$manifest   = $verified instanceof VerifiedBundle ? $verified->pack->manifest : $verified->manifest;
		$lockup_sha = $verified instanceof VerifiedBundle ? $verified->lockups->frame_sha256 : null;
		return self::evaluate( $state, $manifest, $lockup_sha );
	}

	public static function pointer_for_verified( VerifiedPack|VerifiedBundle $verified, int $activated_at ): ReleasePointer {
		return $verified instanceof VerifiedBundle
			? ReleasePointer::from_bundle( $verified, $activated_at )
			: ReleasePointer::from_manifest( $verified->manifest, $activated_at );
	}

	public static function evaluate(
		SiteBrandState $state,
		VerifiedManifest $manifest,
		?string $lockup_frame_sha256
	): ?ReleasePointer {
		$highest = $state->highest_accepted_serial;
		if ( $manifest->serial > $highest ) {
			return null;
		}
		$active = $state->active;
		if ( null !== $active && $active->serial === $manifest->serial && self::matches_active( $active, $manifest, $lockup_frame_sha256 ) ) {
			return $active;
		}
		if ( $manifest->serial < $highest ) {
			throw new BrandVerificationException( 'replay_detected', 'Pack serial is lower than the highest accepted serial for this site.' );
		}
		if ( null === $active || $active->serial !== $highest ) {
			throw new BrandVerificationException( 'replay_detected', 'Pack serial was already accepted before rollback for this site.' );
		}
		throw new BrandVerificationException( 'serial_conflict', 'A different manifest or lockup companion was already accepted at this serial for this site.' );
	}

	public static function lockup_digests_match( ?string $expected, ?string $actual ): bool {
		if ( null === $expected ) {
			return null === $actual;
		}
		return null !== $actual && hash_equals( $expected, $actual );
	}

	private static function matches_active(
		ReleasePointer $active,
		VerifiedManifest $manifest,
		?string $lockup_frame_sha256
	): bool {
		return hash_equals( $active->manifest_sha256, $manifest->manifest_sha256 )
			&& hash_equals( $active->pack_sha256, $manifest->pack_sha256 )
			&& self::lockup_digests_match( $active->lockup_frame_sha256, $lockup_frame_sha256 );
	}
}
