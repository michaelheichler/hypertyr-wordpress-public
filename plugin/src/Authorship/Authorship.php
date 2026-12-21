<?php

declare(strict_types=1);

namespace Hypertyr\Authorship;

use Hypertyr\Inspection\ExifStrings;
use Hypertyr\Inspection\MetadataBlocks;
use Hypertyr\Label\Metadata;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\Settings;

/**
 * @phpstan-type Suggestion array{name: string, source: 'frequent', count: int}
 * @phpstan-type EditorView array{creator: ?string, source: string, suggestion: Suggestion|null, downloadable: bool, rights: array{copyright: bool, ai_training_optout: bool}, credit_role: string}
 * @phpstan-type SiteSuggestions array{company: ?string, creator: ?string}
 * @phpstan-type FrequentValue array{value: string, count: int}
 */
final class Authorship {

	public const CREATOR_META          = '_hypertyr_creator';
	public const IMAGE_CREDIT_META     = '_hypertyr_image_credit';
	public const SUGGESTIONS_TRANSIENT = 'hypertyr_authorship_suggestions';
	private const MAX_LENGTH           = 160;

	private const CACHE_GROUP  = 'hypertyr_authorship';
	private const CREDIT_CACHE = 'frequent_image_credit';

	public static function register(): void {
		add_filter( 'update_attached_file', array( self::class, 'forget_image_credit' ), 10, 2 );
		add_action( 'added_post_meta', array( self::class, 'credit_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'credit_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( self::class, 'credit_changed' ), 10, 4 );
	}

	public static function credit_changed( mixed $meta_id, mixed $object_id, string $meta_key, mixed $value ): void {
		// An empty addition leaves the ranking intact because only named images count.
		if ( self::IMAGE_CREDIT_META !== $meta_key || ( '' === $value && 'added_post_meta' === current_action() ) ) {
			return;
		}
		wp_cache_delete( self::CREDIT_CACHE, self::CACHE_GROUP );
	}

	public static function creator( int $id ): ?string {
		return self::named( $id );
	}

	public static function creator_source( int $id ): string {
		if ( null !== self::owner( $id ) ) {
			return 'owner';
		}
		if ( null !== self::image_credit( $id ) ) {
			return 'image';
		}
		return 'none';
	}

	public static function image_credit( int $id ): ?string {
		if ( metadata_exists( 'post', $id, self::IMAGE_CREDIT_META ) ) {
			$cached = get_post_meta( $id, self::IMAGE_CREDIT_META, true );
			return is_string( $cached ) && '' !== $cached ? $cached : null;
		}
		$file = self::original_file( $id );
		if ( null === $file ) {
			return null;
		}
		$credit = self::source_creator( $file );
		update_post_meta( $id, self::IMAGE_CREDIT_META, $credit ?? '' );
		return $credit;
	}

	// Because a replaced file may name another creator, or none.
	public static function forget_image_credit( string $file, int $id ): string {
		delete_post_meta( $id, self::IMAGE_CREDIT_META );
		return $file;
	}

	/** @return Suggestion|null */
	public static function suggestion( int $id ): ?array {
		if ( null !== self::named( $id ) ) {
			return null;
		}
		$frequent = self::most_frequent();
		return ! is_array( $frequent ) ? null : array(
			'name'   => $frequent['value'],
			'source' => 'frequent',
			'count'  => $frequent['count'],
		);
	}

	public static function save_owner( int $id, string $creator ): bool {
		$clean = self::clean( $creator );
		if ( self::owner( $id ) === $clean ) {
			return false;
		}
		if ( null === $clean ) {
			delete_post_meta( $id, self::CREATOR_META );
			return true;
		}
		update_post_meta( $id, self::CREATOR_META, $clean );
		return true;
	}

	public static function credit( int $id ): ?Credit {
		$rights  = Rights::of( $id );
		$company = self::clean( $rights['company'] );
		if ( null === $company ) {
			return null;
		}
		// Because the role belongs to the image's credit, like its company.
		$per_image = Settings::CREDIT_COMPANY === $rights['credit_role'];
		return new Credit( $company, $per_image ? self::creator( $id ) : null );
	}

	public static function burned_credit( int $id ): ?Credit {
		if ( ProtectionMode::Open === ProtectionMode::current() || ! Rights::of( $id )['copyright'] ) {
			return null;
		}
		return self::credit( $id );
	}

	public static function downloadable( int $id ): bool {
		return match ( ProtectionMode::current() ) {
			ProtectionMode::Open     => true,
			ProtectionMode::Blocked  => false,
			ProtectionMode::Credited => null !== self::credit( $id ),
		};
	}

	// Because the panel offers the Content Creator field by the role the image keeps.
	/** @return EditorView */
	public static function editor_view( int $id ): array {
		$rights = Rights::of( $id );
		return array(
			'creator'      => self::creator( $id ),
			'source'       => self::creator_source( $id ),
			'suggestion'   => self::suggestion( $id ),
			'downloadable' => self::downloadable( $id ),
			'rights'       => array(
				'copyright'          => $rights['copyright'],
				'ai_training_optout' => $rights['ai_training_optout'],
			),
			'credit_role'  => $rights['credit_role'],
		);
	}

	/** @return SiteSuggestions */
	public static function site_suggestions(): array {
		$kept = self::cached_suggestions( get_transient( self::SUGGESTIONS_TRANSIENT ) );
		if ( null !== $kept ) {
			return $kept;
		}
		$copyright   = self::frequent_copyright();
		$company     = is_string( $copyright ) ? self::clean( preg_replace( '/^\s*(?:©|\(c\)|copyright)?\s*(?:\d{4}\s*)?/iu', '', $copyright ) ) : null;
		$frequent    = self::most_frequent();
		$suggestions = array(
			'company' => $company ?? self::clean( get_bloginfo( 'name' ) ),
			'creator' => $frequent['value'] ?? null,
		);
		// An empty result is valid. Retry a failed query on the next request.
		if ( false !== $copyright && false !== $frequent ) {
			set_transient( self::SUGGESTIONS_TRANSIENT, $suggestions, 12 * HOUR_IN_SECONDS );
		}
		return $suggestions;
	}

	/** @return SiteSuggestions|null */
	private static function cached_suggestions( mixed $kept ): ?array {
		if ( ! is_array( $kept ) || ! array_key_exists( 'company', $kept ) || ! array_key_exists( 'creator', $kept ) ) {
			return null;
		}
		$company = $kept['company'];
		$creator = $kept['creator'];
		if ( ( ! is_string( $company ) && null !== $company ) || ( ! is_string( $creator ) && null !== $creator ) ) {
			return null;
		}
		return array(
			'company' => $company,
			'creator' => $creator,
		);
	}

	// Because Credit names the provider, the creator fields win over it.
	private static function source_creator( string $file ): ?string {
		$iim            = Metadata::iim( $file );
		[ $tiff, $xmp ] = MetadataBlocks::of_file( $file );
		$candidates     = array(
			self::iim_text( $iim['2#080'][0] ?? '' ),
			ExifStrings::ifd0( $tiff )[ ExifStrings::ARTIST ] ?? '',
			preg_match( '#<dc:creator>.*?<rdf:li[^>]*>(.*?)</rdf:li>#s', $xmp, $match ) ? html_entity_decode( $match[1], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) : '',
			self::iim_text( $iim['2#110'][0] ?? '' ),
		);
		foreach ( $candidates as $candidate ) {
			$clean = self::clean( $candidate );
			if ( null !== $clean ) {
				return $clean;
			}
		}
		return null;
	}

	private static function iim_text( string $value ): string {
		return mb_check_encoding( $value, 'UTF-8' ) ? $value : mb_convert_encoding( $value, 'UTF-8', 'ISO-8859-1' );
	}

	private static function named( int $id ): ?string {
		return self::owner( $id ) ?? self::image_credit( $id );
	}

	private static function owner( int $id ): ?string {
		return self::clean( get_post_meta( $id, self::CREATOR_META, true ) );
	}

	private static function original_file( int $id ): ?string {
		$file = get_attached_file( $id, true );
		return is_string( $file ) && is_file( $file ) ? $file : null;
	}

	private static function clean( mixed $value ): ?string {
		$text = mb_substr( trim( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) ), 0, self::MAX_LENGTH );
		return '' === $text ? null : $text;
	}

	/** @return FrequentValue|null|false False on a database error. */
	private static function most_frequent(): array|null|false {
		global $wpdb;
		$row = wp_cache_get( self::CREDIT_CACHE, self::CACHE_GROUP );
		if ( false === $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_value AS value, COUNT(*) AS count FROM %i WHERE meta_key = %s AND meta_value <> '' GROUP BY meta_value ORDER BY count DESC, meta_value ASC LIMIT 1", $wpdb->postmeta, self::IMAGE_CREDIT_META ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			wp_cache_set( self::CREDIT_CACHE, $row ?? array(), self::CACHE_GROUP, null === $row ? MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		}
		if ( ! is_array( $row ) || ! is_scalar( $row['value'] ?? null ) || ! is_numeric( $row['count'] ?? null ) ) {
			return null;
		}
		return array(
			'value' => (string) $row['value'],
			'count' => (int) $row['count'],
		);
	}

	private static function frequent_copyright(): string|null|false {
		global $wpdb;
		$counts = array();
		$rows   = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s LIMIT 500', $wpdb->postmeta, '_wp_attachment_metadata' ) );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		foreach ( $rows as $raw ) {
			$meta       = maybe_unserialize( $raw );
			$image_meta = is_array( $meta ) && is_array( $meta['image_meta'] ?? null ) ? $meta['image_meta'] : array();
			$value      = self::clean( $image_meta['copyright'] ?? '' );
			if ( null !== $value ) {
				$counts[ $value ] = ( $counts[ $value ] ?? 0 ) + 1;
			}
		}
		if ( array() === $counts ) {
			return null;
		}
		arsort( $counts );
		return (string) array_key_first( $counts );
	}
}
