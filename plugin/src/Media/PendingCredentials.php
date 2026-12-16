<?php

declare(strict_types=1);

namespace Hypertyr\Media;

// Keeps credentials whose record met a busy write lock, so the retry records them without a second upload.
final class PendingCredentials {

	private const META = '_hypertyr_pending_credentials';

	public static function holds( int $id, string $name ): bool {
		return isset( self::all( $id )[ $name ] );
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	public static function add( int $id, array $entry ): void {
		$name = is_string( $entry['download_name'] ?? null ) ? $entry['download_name'] : '';
		if ( '' === $name ) {
			return;
		}
		$hash                 = is_string( $entry['signed_file_hash'] ?? null ) ? $entry['signed_file_hash'] : '';
		$pending              = self::all( $id )[ $name ] ?? array( 'entries' => array() );
		$pending['entries'][] = $entry;
		$pending['hash']      = $hash;
		self::put( $id, $name, $pending );
	}

	// Because changed bytes void the kept credentials, the copy then signs afresh.
	public static function flush( int $id, string $path ): void {
		$name    = basename( $path );
		$pending = self::all( $id )[ $name ] ?? array( 'entries' => array() );
		$current = isset( $pending['hash'] ) && hash_file( 'sha256', $path ) === $pending['hash'];
		while ( $current && array() !== $pending['entries'] ) {
			$entry = array_shift( $pending['entries'] );
			self::store( $id, $entry );
			self::put( $id, $name, $pending );
		}
		self::put( $id, $name, null );
	}

	/**
	 * @param array<string, mixed> $entry
	 */
	public static function store( int $id, array $entry ): void {
		$superseded = IssuedCredentials::record( $id, $entry );
		if ( $superseded ) {
			IssuedCredentials::withdraw_declarations( $id, $superseded );
		}
	}

	/**
	 * @return array<string, array{entries: list<array<string, mixed>>, hash?: string}>
	 */
	private static function all( int $id ): array {
		$stored = get_post_meta( $id, self::META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( $stored as $name => $bucket ) {
			if ( ! is_string( $name ) || ! is_array( $bucket ) ) {
				continue;
			}
			$out[ $name ] = self::normalize_bucket( $bucket );
		}
		return $out;
	}

	/**
	 * @param array<int|string, mixed> $bucket
	 * @return array{entries: list<array<string, mixed>>, hash?: string}
	 */
	private static function normalize_bucket( array $bucket ): array {
		$entries = array();
		if ( is_array( $bucket['entries'] ?? null ) ) {
			foreach ( $bucket['entries'] as $entry ) {
				if ( is_array( $entry ) ) {
					$entries[] = self::string_keyed( $entry );
				}
			}
		}
		$item = array( 'entries' => $entries );
		if ( is_string( $bucket['hash'] ?? null ) ) {
			$item['hash'] = $bucket['hash'];
		}
		return $item;
	}

	/**
	 * @param array<int|string, mixed> $raw
	 * @return array<string, mixed>
	 */
	private static function string_keyed( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @param array{entries: list<array<string, mixed>>, hash?: string}|null $pending
	 */
	private static function put( int $id, string $name, ?array $pending ): void {
		$names = array_map( 'basename', array_filter( DownloadRendition::paths( $id ) ) );
		$map   = array_intersect_key( self::all( $id ), array_flip( $names ) );
		unset( $map[ $name ] );
		if ( null !== $pending && in_array( $name, $names, true ) ) {
			$map[ $name ] = $pending;
		}
		if ( array() === $map ) {
			delete_post_meta( $id, self::META );
			return;
		}
		update_post_meta( $id, self::META, $map );
	}
}
