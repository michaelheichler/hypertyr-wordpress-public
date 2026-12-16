<?php

declare(strict_types=1);

namespace Hypertyr\Label;

use Hypertyr\Support\PluginInfo;

/**
 * @phpstan-import-type MetadataRecord from Metadata
 */
final class Xmp {

	public const NS_HYPERTYR  = 'https://ns.hypertyr.de/label/1.0/';
	public const NS_IPTC_EXT  = 'http://iptc.org/std/Iptc4xmpExt/2008-02-29/';
	public const NS_DC        = 'http://purl.org/dc/elements/1.1/';
	public const NS_PHOTOSHOP = 'http://ns.adobe.com/photoshop/1.0/';
	public const NS_PLUS      = 'http://ns.useplus.org/ldf/xmp/1.0/';

	private const RIGHTS_FIELDS = array(
		'creator'     => 'dc:creator',
		'copyright'   => 'dc:rights',
		'credit_line' => 'photoshop:Credit',
		'data_mining' => 'plus:DataMining',
	);

	/**
	 * @param MetadataRecord $record
	 * @return list<string>
	 */
	public static function replaced_rights( array $record ): array {
		return array_values( array_intersect_key( self::RIGHTS_FIELDS, array_filter( $record, static fn ( mixed $value ): bool => null !== $value ) ) );
	}

	/**
	 * @param MetadataRecord $record
	 */
	public static function description( LabelKind $kind, array $record ): string {
		$fields = array(
			'DeclarationKind' => $kind->value,
			'SiteUrl'         => $record['site_url'],
			'DeclaredAt'      => $record['declared_at'],
			'PluginVersion'   => PluginInfo::VERSION,
			'Unverified'      => ! empty( $record['verified'] ) ? 'False' : 'True',
			'Recommendation'  => $record['recommendation'],
			'VerifyUrl'       => $record['verify_url'],
		);
		$xml    = '<rdf:Description rdf:about="" xmlns:htyr="' . self::NS_HYPERTYR . '" xmlns:Iptc4xmpExt="' . self::NS_IPTC_EXT . '"'
			. ' xmlns:dc="' . self::NS_DC . '" xmlns:photoshop="' . self::NS_PHOTOSHOP . '" xmlns:plus="' . self::NS_PLUS . '">';
		foreach ( $fields as $name => $value ) {
			$xml .= '<htyr:' . $name . '>' . self::text( $value ) . '</htyr:' . $name . '>';
		}
		$source_type = $kind->iptc_source_type();
		if ( null !== $source_type ) {
			$xml .= '<Iptc4xmpExt:DigitalSourceType>' . $source_type . '</Iptc4xmpExt:DigitalSourceType>';
		}
		return $xml . self::rights( $record ) . '</rdf:Description>';
	}

	/**
	 * @param list<string> $replaced
	 */
	public static function merge( ?string $packet, string $description, bool $replaces_source_type, array $replaced = array() ): string {
		if ( null === $packet || ! str_contains( $packet, '</rdf:RDF>' ) ) {
			return self::wrap( $description );
		}
		$packet = preg_replace( '#<rdf:Description[^>]*xmlns:htyr=.*?</rdf:Description>#s', '', $packet ) ?? $packet;
		if ( $replaces_source_type ) {
			$replaced[] = 'Iptc4xmpExt:DigitalSourceType';
		}
		foreach ( $replaced as $name ) {
			$packet = self::without( $packet, $name );
		}
		return str_replace( '</rdf:RDF>', $description . '</rdf:RDF>', $packet );
	}

	private static function without( string $packet, string $name ): string {
		$quoted = preg_quote( $name, '#' );
		$packet = preg_replace( '#<' . $quoted . '\b[^>]*(?:/>|>.*?</' . $quoted . '>)#s', '', $packet ) ?? $packet;
		return preg_replace( '#\s+' . $quoted . '="[^"]*"#', '', $packet ) ?? $packet;
	}

	/**
	 * @param MetadataRecord $record
	 */
	private static function rights( array $record ): string {
		$xml = '';
		if ( null !== $record['creator'] ) {
			$xml .= '<dc:creator><rdf:Seq><rdf:li>' . self::text( $record['creator'] ) . '</rdf:li></rdf:Seq></dc:creator>';
		}
		if ( null !== $record['copyright'] ) {
			$xml .= '<dc:rights><rdf:Alt><rdf:li xml:lang="x-default">' . self::text( $record['copyright'] ) . '</rdf:li></rdf:Alt></dc:rights>';
		}
		if ( null !== $record['credit_line'] ) {
			$xml .= '<photoshop:Credit>' . self::text( $record['credit_line'] ) . '</photoshop:Credit>';
		}
		if ( null !== $record['data_mining'] ) {
			$xml .= '<plus:DataMining>' . self::text( $record['data_mining'] ) . '</plus:DataMining>';
		}
		return $xml;
	}

	private static function text( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}

	public static function wrap( string $description ): string {
		return '<?xpacket begin="' . "\u{FEFF}" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
			. '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
			. $description
			. '</rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
	}

	public static function read_field( string $packet, string $field ): ?string {
		return preg_match( '#<htyr:' . preg_quote( $field, '#' ) . '>(.*?)</htyr:#s', $packet, $match ) ? html_entity_decode( $match[1], ENT_XML1 ) : null;
	}
}
