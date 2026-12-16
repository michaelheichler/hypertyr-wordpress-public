<?php

declare(strict_types=1);

namespace Hypertyr\Wizard;

final class AttachmentLock {

	private const PREFIX = 'hypertyr_lock_';

	/**
	 * @var array<string, string>
	 */
	private static array $tokens = array();

	public static function name( int $attachment_id, string $key ): string {
		return self::PREFIX . $key . '_' . $attachment_id;
	}

	// Because INSERT IGNORE and a value-matched DELETE let exactly one claimer win.
	public static function claim( int $attachment_id, string $key, int $seconds ): bool {
		global $wpdb;
		$name    = self::name( $attachment_id, $key );
		$token   = time() . ':' . wp_generate_uuid4();
		$created = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO %i ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'off' )", $wpdb->options, $name, $token )
		);
		if ( $created ) {
			wp_cache_delete( $name, 'options' );
			$notoptions = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
				unset( $notoptions[ $name ] );
				wp_cache_set( 'notoptions', $notoptions, 'options' );
			}
			self::$tokens[ $name ] = $token;
			return true;
		}
		$held  = self::held_token( $name );
		$since = (int) $held;
		if ( 0 === $since || $since > time() - $seconds ) {
			return false;
		}
		return self::delete_matching( $name, $held ) && self::claim( $attachment_id, $key, $seconds );
	}

	public static function token( int $attachment_id, string $key ): string {
		return self::$tokens[ self::name( $attachment_id, $key ) ];
	}

	public static function owns( int $attachment_id, string $key, string $token, int $seconds ): bool {
		return (int) $token > time() - $seconds && self::held_token( self::name( $attachment_id, $key ) ) === $token;
	}

	public static function held_elsewhere( int $attachment_id, string $key, int $seconds ): bool {
		$name = self::name( $attachment_id, $key );
		$held = self::held_token( $name );
		return '' !== $held && (int) $held > time() - $seconds && ( self::$tokens[ $name ] ?? null ) !== $held;
	}

	private static function held_token( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
	}

	// Because a holder that outlived its lock must not free the next owner's.
	public static function release( int $attachment_id, string $key, ?string $token = null ): void {
		$name  = self::name( $attachment_id, $key );
		$token = $token ?? self::$tokens[ $name ] ?? null;
		if ( null !== $token && ( self::$tokens[ $name ] ?? null ) === $token ) {
			self::delete_matching( $name, $token );
			unset( self::$tokens[ $name ] );
		}
	}

	// Because a background job finishes a guard it holds no token for.
	public static function clear( int $attachment_id, string $key ): void {
		delete_option( self::name( $attachment_id, $key ) );
	}

	private static function delete_matching( string $name, string $value ): bool {
		global $wpdb;
		$deleted = (bool) $wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $value )
		);
		wp_cache_delete( $name, 'options' );
		return $deleted;
	}
}
