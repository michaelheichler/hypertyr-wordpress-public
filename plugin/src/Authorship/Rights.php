<?php

declare(strict_types=1);

namespace Hypertyr\Authorship;

use Hypertyr\Connection\Connection;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Protect\AiProtection;
use Hypertyr\Protect\ProtectionService;
use Hypertyr\Support\Settings;

// Because a changed site credit applies to old images only on request.
/** @phpstan-type RightsMap array{company: ?string, copyright: bool, ai_training_optout: bool, credit_role: string} */
final class Rights {

	public const META  = '_hypertyr_rights';
	public const FLAGS = array( 'copyright', 'ai_training_optout' );

	/** @return RightsMap */
	public static function site(): array {
		$settings = Settings::all();
		$company  = trim( $settings['company'] );
		return array(
			'company'            => '' === $company ? null : $company,
			'copyright'          => $settings['copyright_notice'],
			'ai_training_optout' => AiProtection::current()->reserves_images(),
			'credit_role'        => $settings['credit_role'],
		);
	}

	/** @return array<mixed>|null */
	public static function stored( int $id ): ?array {
		$stored = get_post_meta( $id, self::META, true );
		return is_array( $stored ) ? $stored : null;
	}

	/** @return RightsMap */
	public static function of( int $id ): array {
		$site   = self::site();
		$stored = self::stored( $id );
		if ( null === $stored ) {
			return $site;
		}
		$company = is_string( $stored['company'] ?? null ) && '' !== trim( $stored['company'] ) ? $stored['company'] : $site['company'];
		$role    = $stored['credit_role'] ?? null;
		return array(
			'company'            => $company,
			'copyright'          => (bool) ( $stored['copyright'] ?? $site['copyright'] ),
			'ai_training_optout' => (bool) ( $stored['ai_training_optout'] ?? $site['ai_training_optout'] ) && Connection::effective_account()->can( 'protect' ) && null !== ProtectionService::current(),
			'credit_role'        => is_string( $role ) && in_array( $role, Settings::CREDIT_ROLES, true ) ? $role : $site['credit_role'],
		);
	}

	/** @return RightsMap */
	public static function ensure( int $id ): array {
		$stored = self::stored( $id );
		if ( null !== $stored ) {
			return self::of( $id );
		}
		$site = self::site();
		update_post_meta( $id, self::META, $site );
		return $site;
	}

	/**
	 * @param array<string, mixed> $changes
	 * @return RightsMap
	 */
	public static function update( int $id, array $changes ): array {
		$rights = self::ensure( $id );
		if ( ! Connection::effective_account()->can( 'protect' ) ) {
			unset( $changes['ai_training_optout'] );
		} elseif ( isset( $changes['ai_training_optout'] ) && (bool) $changes['ai_training_optout'] !== $rights['ai_training_optout'] ) {
			$changes['ai_training_optout'] = ProtectionService::reservation( $id, (bool) $changes['ai_training_optout'] );
		}
		foreach ( self::FLAGS as $flag ) {
			if ( array_key_exists( $flag, $changes ) ) {
				$rights[ $flag ] = (bool) $changes[ $flag ];
			}
		}
		update_post_meta( $id, self::META, $rights );
		return $rights;
	}

	/** @param RightsMap $values */
	public static function freeze_missing( array $values ): void {
		foreach ( self::labelled_ids() as $id ) {
			$stored = self::stored( $id );
			if ( null === $stored ) {
				update_post_meta( $id, self::META, $values );
				continue;
			}
			$merged = self::fill_missing( $stored, $values );
			if ( $merged !== $stored ) {
				update_post_meta( $id, self::META, $merged );
			}
		}
	}

	/**
	 * @param array<mixed> $stored
	 * @param RightsMap    $values
	 * @return array<mixed>
	 */
	private static function fill_missing( array $stored, array $values ): array {
		$defaults = array(
			'company'            => $values['company'],
			'copyright'          => (bool) $values['copyright'],
			'ai_training_optout' => (bool) $values['ai_training_optout'],
			'credit_role'        => $values['credit_role'],
		);
		$merged   = $stored + $defaults;
		if ( ! in_array( $merged['credit_role'] ?? null, Settings::CREDIT_ROLES, true ) ) {
			$merged['credit_role'] = $values['credit_role'];
		}
		return $merged;
	}

	public static function rewrite_labelled(): void {
		$site = self::site();
		foreach ( self::labelled_ids() as $id ) {
			update_post_meta( $id, self::META, $site );
		}
	}

	public static function labelled_count(): int {
		return count( self::labelled_ids() );
	}

	/** @return list<int> */
	public static function labelled_ids(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return array();
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s', $wpdb->postmeta, AttachmentState::LABEL_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_values( array_map( 'intval', $ids ) );
	}
}
