<?php

declare(strict_types=1);

namespace Hypertyr\Protect;

use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Authorship\Rights;
use Hypertyr\Connection\Connection;
use Hypertyr\Media\DownloadRendition;
use Hypertyr\Media\PublicFacts;

// Because the EU DSM Art. 4 opt-out needs a machine-readable reservation.
/** @phpstan-type TdmRule array{location: string, 'tdm-reservation': int} */
final class TdmRep {

	public const PATH       = '/.well-known/tdmrep.json';
	public const CACHE_KEY  = 'hypertyr_tdmrep_rules';
	private const CACHE_TTL = 300;

	public static function register(): void {
		add_action( 'parse_request', array( self::class, 'serve' ), 0 );
		add_action( 'wp_head', array( self::class, 'meta' ), 1 );
		add_filter( 'wp_headers', array( self::class, 'headers' ) );
		add_action( 'updated_option', array( self::class, 'on_option_change' ), 10, 1 );
		// Parent visibility and passwords can change without touching any attachment metadata.
		add_action( 'clean_post_cache', array( self::class, 'flush_cache' ), 10, 0 );
		add_action( 'added_post_meta', array( self::class, 'on_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'on_meta_change' ), 10, 3 );
	}

	public static function flush_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	public static function on_option_change( string $option ): void {
		if ( 'hypertyr_settings' === $option ) {
			self::flush_cache();
		}
	}

	public static function on_meta_change( mixed $meta_id, int $object_id, string $meta_key ): void {
		if ( in_array( $meta_key, array( '_hypertyr_label', Rights::META, '_wp_attachment_metadata' ), true ) ) {
			self::flush_cache();
		}
	}

	public static function reachable(): bool {
		return '' === trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	}

	/** @return list<TdmRule> */
	public static function rules(): array {
		$policy = ProtectionService::current();
		if ( null === $policy || ! Connection::effective_account()->can( 'protect' ) ) {
			return array();
		}
		$signature = $policy['revision'] . '|' . $policy['training'] . '|' . $policy['download'];
		$cached    = self::cached_rules( get_transient( self::CACHE_KEY ), $signature );
		if ( null !== $cached ) {
			return $cached;
		}
		$rules = array();
		foreach ( Rights::labelled_ids() as $id ) {
			$reserved = Rights::of( $id )['ai_training_optout'] ? 1 : 0;
			foreach ( self::public_paths( $id ) as $path ) {
				$rules[] = self::rule( $path, $reserved );
			}
		}
		foreach ( $policy['patterns'] as $pattern ) {
			$rules[] = self::rule( self::uploads_path() . '/' . $pattern, 1 );
		}
		if ( $policy['site_reservation'] ) {
			$rules[] = self::rule( '/', 1 );
		}
		set_transient(
			self::CACHE_KEY,
			array(
				'sig'   => $signature,
				'rules' => $rules,
			),
			self::CACHE_TTL
		);
		return $rules;
	}

	/** @return list<TdmRule>|null */
	private static function cached_rules( mixed $cached, string $signature ): ?array {
		if ( ! is_array( $cached ) || ( $cached['sig'] ?? '' ) !== $signature || ! is_array( $cached['rules'] ?? null ) ) {
			return null;
		}
		$rules = array();
		foreach ( $cached['rules'] as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['location'] ?? null ) || ! is_int( $entry['tdm-reservation'] ?? null ) ) {
				return null;
			}
			$rules[] = self::rule( $entry['location'], $entry['tdm-reservation'] );
		}
		return $rules;
	}

	public static function serve(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( self::PATH !== $path || ! self::reachable() ) {
			return;
		}
		status_header( 200 );
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
		}
		echo wp_json_encode( self::rules(), JSON_UNESCAPED_SLASHES );
		// Because the ajax die handler ends the request without an HTML page.
		add_filter( 'wp_doing_ajax', '__return_true' );
		wp_die( '', '', array( 'response' => 200 ) );
	}

	public static function meta(): void {
		if ( AiProtection::Site === AiProtection::current() ) {
			echo '<meta name="tdm-reservation" content="1">' . "\n";
		}
	}

	/**
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	public static function headers( array $headers ): array {
		if ( AiProtection::Site !== AiProtection::current() || is_admin() || wp_is_serving_rest_request() ) {
			return $headers;
		}
		$headers['tdm-reservation'] = '1';
		return $headers;
	}

	/** @return list<string> */
	private static function public_paths( int $id ): array {
		if ( ! PublicFacts::is_public( $id, require_unprotected: true ) ) {
			return array();
		}
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! is_array( $meta ) || ! is_string( $meta['file'] ?? null ) || '' === $meta['file'] ) {
			return array();
		}
		$dir    = dirname( $meta['file'] );
		$prefix = '.' === $dir ? '' : $dir . '/';
		$names  = array( wp_basename( $meta['file'] ) );
		$sizes  = is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array();
		foreach ( $sizes as $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) && '' !== $size['file'] ) {
				$names[] = wp_basename( $size['file'] );
			}
		}
		if ( ProtectionMode::Open === ProtectionMode::current() ) {
			foreach ( array_filter( DownloadRendition::names( $meta ), 'is_string' ) as $copy ) {
				if ( ! PrivateCopies::private_name( $copy ) ) {
					$names[] = $copy;
				}
			}
		}
		$paths = array();
		foreach ( array_unique( $names ) as $name ) {
			$paths[] = self::uploads_path() . '/' . $prefix . wp_basename( $name );
		}
		return array_values( array_unique( $paths ) );
	}

	private static function uploads_path(): string {
		return untrailingslashit( (string) wp_parse_url( wp_upload_dir()['baseurl'], PHP_URL_PATH ) );
	}

	/** @return TdmRule */
	private static function rule( string $location, int $reservation ): array {
		return array(
			'location'        => $location,
			'tdm-reservation' => $reservation,
		);
	}
}
