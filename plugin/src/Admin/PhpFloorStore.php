<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

final class PhpFloorStore {

	public const OPTION = 'hypertyr_php_floors';

	private const LOWEST_BRANCH = '8.2';
	private const MAX_BRANCHES  = 8;

	/**
	 * @return array<string, string>
	 */
	public static function load(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? self::valid_floors( $stored ) : array();
	}

	/**
	 * Merge the valid floors into the stored floors and keep the higher floor of each branch.
	 *
	 * @param array<mixed> $floors
	 */
	public static function save( array $floors ): void {
		$merged = self::load();
		foreach ( self::valid_floors( $floors ) as $branch => $version ) {
			if ( ! isset( $merged[ $branch ] ) || version_compare( $version, $merged[ $branch ], '>' ) ) {
				$merged[ $branch ] = $version;
			}
		}
		if ( array() === $merged ) {
			return;
		}
		uksort( $merged, static fn ( string $left, string $right ): int => version_compare( $left, $right ) );
		update_option( self::OPTION, array_slice( $merged, -self::MAX_BRANCHES, null, true ), false );
	}

	/**
	 * Keep only entries of the form "8.4" => "8.4.29" for branch 8.2 or newer.
	 *
	 * @param array<mixed> $floors
	 * @return array<string, string>
	 */
	public static function valid_floors( array $floors ): array {
		$valid = array();
		foreach ( $floors as $branch => $version ) {
			if ( count( $valid ) >= self::MAX_BRANCHES ) {
				break;
			}
			if ( self::is_floor( $branch, $version ) ) {
				$valid[ $branch ] = $version;
			}
		}
		return $valid;
	}

	/**
	 * @phpstan-assert-if-true string $branch
	 * @phpstan-assert-if-true string $version
	 */
	private static function is_floor( mixed $branch, mixed $version ): bool {
		if ( ! is_string( $branch ) || ! is_string( $version ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[1-9]\d?\.(?:0|[1-9]\d?)$/D', $branch ) ) {
			return false;
		}
		if ( 1 !== preg_match( '/^[1-9]\d?\.(?:0|[1-9]\d?)\.(?:0|[1-9]\d{0,2})$/D', $version ) ) {
			return false;
		}
		return str_starts_with( $version, $branch . '.' )
			&& version_compare( $branch, self::LOWEST_BRANCH, '>=' );
	}
}
