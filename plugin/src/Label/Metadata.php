<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Authorship\Credit;
use Hypertyr\Config\Config;
use Hypertyr\Inspection\ExifStrings;
use Hypertyr\Support\LocalFiles;

/**
 * @phpstan-type MetadataRecord array{kind: LabelKind, verified: bool, site_url: string, declared_at: string, recommendation: string, verify_url: string, disclosure: string, creator: ?string, copyright: ?string, credit_line: ?string, data_mining: ?string}
 */
final class Metadata {

	private const IIM_SPECIAL_INSTRUCTIONS = '2#040';
	private const IIM_CHARSET              = '1#090';
	private const IIM_TEXT_LIMIT           = 256;
	// Because IIM caps these fields in bytes, while XMP keeps the full text.
	private const IIM_RIGHTS                 = array(
		'creator'     => array( '2#080', 32 ),
		'copyright'   => array( '2#116', 128 ),
		'credit_line' => array( '2#110', 32 ),
	);
	private const MIMES                      = array( 'image/jpeg', 'image/png', 'image/webp' );
	public const DATA_MINING_PROHIBITED_AIML = 'http://ns.useplus.org/ldf/vocab/DMI-PROHIBITED-AIMLTRAINING';

	/**
	 * @return MetadataRecord
	 */
	public static function record( LabelKind $kind, ?Credit $credit = null, bool $optout = true, bool $copyright = true, bool $verified = false, ?string $title = null ): array {
		return array(
			'kind'           => $kind,
			'verified'       => $verified,
			'site_url'       => home_url(),
			'declared_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'recommendation' => Config::text( 'recommendation' ),
			'verify_url'     => Config::link( 'verify' ),
			'disclosure'     => $kind->disclosure( $verified, $title ?? $kind->title() ),
			'creator'        => $credit?->creator,
			'copyright'      => null === $credit || ! $copyright ? null : '© ' . gmdate( 'Y' ) . ' ' . $credit->company,
			'credit_line'    => null === $credit ? null : implode( ' · ', array_filter( array( $credit->company, $credit->creator ) ) ),
			'data_mining'    => $optout ? self::DATA_MINING_PROHIBITED_AIML : null,
		);
	}

	public static function inherit( string $from, string $to ): bool {
		$mime = (string) wp_get_image_mime( $to );
		if ( (string) wp_get_image_mime( $from ) !== $mime || ! in_array( $mime, self::MIMES, true ) ) {
			return false;
		}
		$target = self::container( $mime, (string) LocalFiles::read( $to ) );
		$target->replace_metadata( self::container( $mime, (string) LocalFiles::read( $from ) )->metadata() );
		$target->reset_exif_orientation();
		return LocalFiles::write( $to, $target->bytes() );
	}

	/**
	 * @param MetadataRecord $record
	 */
	public static function write( string $original, string $marked, array $record ): bool {
		$mime = (string) wp_get_image_mime( $marked );
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			return false;
		}
		$kind   = $record['kind'];
		$source = self::container( $mime, (string) LocalFiles::read( $original ) );
		$target = self::container( $mime, (string) LocalFiles::read( $marked ) );
		$target->replace_metadata( $source->metadata() );
		$target->blank_exif( self::replaced_exif( $record ) );
		$target->reset_exif_orientation();
		$target->set_xmp( Xmp::merge( $source->xmp(), Xmp::description( $kind, $record ), null !== $kind->iptc_source_type(), Xmp::replaced_rights( $record ) ) );
		if ( ! LocalFiles::write( $marked, $target->bytes() ) ) {
			return false;
		}
		if ( 'image/jpeg' === $mime ) {
			return self::write_iim( $marked, $record );
		}
		return true;
	}

	/**
	 * @return array{packet: string, kind: ?string, digital_source: ?string}|null
	 */
	public static function read( string $path ): ?array {
		$mime = (string) wp_get_image_mime( $path );
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			return null;
		}
		$packet = self::container( $mime, (string) LocalFiles::read( $path ) )->xmp();
		if ( null === $packet ) {
			return null;
		}
		return array(
			'packet'         => $packet,
			'kind'           => Xmp::read_field( $packet, 'DeclarationKind' ),
			'digital_source' => preg_match( '#DigitalSourceType[^>]*>([^<]+)<#', $packet, $match ) ? $match[1] : null,
		);
	}

	/**
	 * @return array<string, array<int, string>>
	 */
	public static function iim( string $path ): array {
		getimagesize( $path, $info );
		$parsed = isset( $info['APP13'] ) && is_string( $info['APP13'] ) ? iptcparse( $info['APP13'] ) : false;
		return is_array( $parsed ) ? $parsed : array();
	}

	/**
	 * @param MetadataRecord $record
	 * @return list<int>
	 */
	private static function replaced_exif( array $record ): array {
		return array_keys(
			array_filter(
				array(
					ExifStrings::ARTIST    => $record['creator'],
					ExifStrings::COPYRIGHT => $record['copyright'],
				),
				static fn ( ?string $value ): bool => null !== $value
			)
		);
	}

	private static function container( string $mime, string $bytes ): JpegSegments|PngChunks|WebpChunks {
		return match ( $mime ) {
			'image/jpeg' => JpegSegments::parse( $bytes ),
			'image/webp' => WebpChunks::parse( $bytes ),
			default      => PngChunks::parse( $bytes ),
		};
	}

	/**
	 * @param MetadataRecord $record
	 */
	private static function write_iim( string $path, array $record ): bool {
		$datasets   = self::iim( $path );
		$disclosure = $record['disclosure'];
		if ( empty( $datasets[ self::IIM_SPECIAL_INSTRUCTIONS ] ) && '' !== $disclosure ) {
			$datasets[ self::IIM_SPECIAL_INSTRUCTIONS ] = array( mb_strcut( $disclosure, 0, self::IIM_TEXT_LIMIT, 'UTF-8' ) );
		}
		foreach ( self::IIM_RIGHTS as $field => [ $tag, $limit ] ) {
			$value = $record[ $field ];
			if ( null !== $value ) {
				$datasets[ $tag ] = array( mb_strcut( $value, 0, $limit, 'UTF-8' ) );
			}
		}
		$datasets[ self::IIM_CHARSET ] = array( "\x1B%G" );
		$embedded                      = iptcembed( self::iim_bytes( $datasets ), $path );
		if ( ! is_string( $embedded ) ) {
			return false;
		}
		return LocalFiles::write( $path, $embedded );
	}

	/**
	 * @param array<string, array<int, string>> $datasets
	 */
	private static function iim_bytes( array $datasets ): string {
		ksort( $datasets );
		$bytes = '';
		foreach ( $datasets as $tag => $values ) {
			[ $record, $dataset ] = array_map( 'intval', explode( '#', $tag ) );
			foreach ( $values as $value ) {
				$bytes .= chr( 0x1C ) . chr( $record ) . chr( $dataset ) . pack( 'n', strlen( $value ) ) . $value;
			}
		}
		return $bytes;
	}
}
