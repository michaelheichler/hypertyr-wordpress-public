<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

use Hypertyr\Support\Crypto;

/**
 * @phpstan-type C2paInspectionResult array{c2pa: array{present: bool, generator: ?string, active_generator: ?string, signer: ?string, chain_length: int, valid: ?bool, validation_state: string, validation_codes: list<string>, source_types: list<string>, ai_actions: bool}, iptc_digital_source_type: ?string, xmp_source_types: list<string>, ai_detected: bool}
 */
final class C2paReader {

	private const MAX_BOX_DEPTH = 16;
	private const MAX_BOXES     = 2000;
	private const XMP_PATTERN   = '/DigitalSourceType(?:\s*=\s*["\']|\s*>\s*)([^<"\'\s]+)/i';
	private const RAW_DST_REGEX = '/https?:\/\/(?:cv\.iptc\.org\/newscodes|c2pa\.org)\/digitalsourcetype\/([A-Za-z0-9_.-]+)/i';
	private const MANIFEST_TAGS = array( 'c2ma', 'c2um' );

	private int $boxes_visited  = 0;
	private bool $cbor_decoded  = false;
	private int $chain_length   = 0;
	private bool $has_signature = false;
	private ?string $signer     = null;
	/** @var list<string> */
	private array $source_types = array();
	/** @var list<string> */
	private array $generators = array();

	/**
	 * @return C2paInspectionResult
	 */
	public static function inspect_file( string $path ): array {
		[ , $xmp, $c2pa ] = MetadataBlocks::of_file_with_c2pa( $path );
		return self::inspect_blocks( $xmp, $c2pa );
	}

	/**
	 * @return C2paInspectionResult
	 */
	public static function inspect_blocks( string $xmp, string $c2pa ): array {
		$reader       = new self();
		$c2pa_present = '' !== $c2pa;
		if ( $c2pa_present ) {
			$reader->walk_jumbf( $c2pa, 0, strlen( $c2pa ), 0 );
			// Scan raw bytes because malformed manifests still hide source-type URIs.
			if ( ! $reader->cbor_decoded || array() === $reader->source_types ) {
				$reader->scan_raw_uris( $c2pa );
			}
		}

		$xmp_sources = self::xmp_source_types( $xmp );
		$c2pa_terms  = array_values( array_unique( $reader->source_types ) );
		$all_terms   = array_values( array_unique( array_merge( $c2pa_terms, $xmp_sources ) ) );
		$suggested   = SourceRules::classify( $all_terms );

		// Read the final generator because C2PA 2.2 §11.1 makes the last manifest active.
		$active_generator = array() !== $reader->generators
			? $reader->generators[ count( $reader->generators ) - 1 ]
			: null;
		$chain_length     = $c2pa_present ? max( $reader->chain_length, null !== $active_generator || $reader->cbor_decoded ? 1 : 0 ) : 0;

		$valid            = null;
		$validation_state = $c2pa_present ? 'unverified_local' : 'absent';
		$validation_codes = array();
		if ( $c2pa_present && ! $reader->cbor_decoded ) {
			$valid            = false;
			$validation_state = 'invalid';
			$validation_codes = array( 'jumbf.malformed' );
		} elseif ( $c2pa_present && $reader->chain_length > 0 && ! $reader->has_signature ) {
			$valid            = false;
			$validation_state = 'invalid';
			$validation_codes = array( 'claimSignature.missing' );
		}

		return array(
			'c2pa'                     => array(
				'present'          => $c2pa_present,
				'generator'        => $active_generator,
				'active_generator' => $active_generator,
				'signer'           => $reader->signer,
				'chain_length'     => $chain_length,
				'valid'            => $valid,
				'validation_state' => $validation_state,
				'validation_codes' => $validation_codes,
				'source_types'     => $c2pa_terms,
				'ai_actions'       => null !== SourceRules::classify( $c2pa_terms ),
			),
			'iptc_digital_source_type' => $xmp_sources[0] ?? null,
			'xmp_source_types'         => $xmp_sources,
			'ai_detected'              => null !== $suggested,
		);
	}

	/**
	 * @return list<string>
	 */
	private static function xmp_source_types( string $xmp ): array {
		if ( '' === $xmp || ! preg_match_all( self::XMP_PATTERN, $xmp, $matches ) ) {
			return array();
		}
		$terms = array();
		foreach ( $matches[1] as $raw ) {
			$term = SourceRules::normalize( (string) $raw );
			if ( '' !== $term ) {
				$terms[] = $term;
			}
		}
		return array_values( array_unique( $terms ) );
	}

	private function walk_jumbf( string $bytes, int $start, int $end, int $depth, string $parent_uuid_tag = '' ): void {
		if ( $depth > self::MAX_BOX_DEPTH ) {
			return;
		}
		$offset      = $start;
		$current_tag = $parent_uuid_tag;
		while ( $offset + 8 <= $end && $this->boxes_visited < self::MAX_BOXES ) {
			++$this->boxes_visited;
			$size = self::unpack_uint( 'N', substr( $bytes, $offset, 4 ) ) ?? -1;
			$type = substr( $bytes, $offset + 4, 4 );
			$hdr  = 8;
			if ( 1 === $size ) {
				if ( $offset + 16 > $end ) {
					return;
				}
				$size = self::unpack_uint( 'J', substr( $bytes, $offset + 8, 8 ) ) ?? -1;
				$hdr  = 16;
			} elseif ( 0 === $size ) {
				$size = $end - $offset;
			}
			if ( $size < $hdr || $offset + $size > $end ) {
				return;
			}
			$body_start = $offset + $hdr;
			$body_end   = $offset + $size;

			if ( 'jumd' === $type && $body_end - $body_start >= 4 ) {
				$tag         = substr( $bytes, $body_start, 4 );
				$current_tag = $tag;
				if ( in_array( $tag, self::MANIFEST_TAGS, true ) ) {
					++$this->chain_length;
					// Reset signature flag for the newly encountered manifest so it tracks the active (last) manifest.
					$this->has_signature = false;
				} elseif ( 'c2cs' === $tag ) {
					$this->has_signature = true;
				}
			} elseif ( 'jumb' === $type ) {
				$this->walk_jumbf( $bytes, $body_start, $body_end, $depth + 1, $current_tag );
			} elseif ( 'cbor' === $type ) {
				$raw_cbor = substr( $bytes, $body_start, $body_end - $body_start );
				$decoded  = CborDecoder::decode( $raw_cbor );
				if ( is_array( $decoded ) ) {
					$this->cbor_decoded = true;
					if ( 'c2cs' === $current_tag ) {
						$this->has_signature = true;
						$signer              = self::extract_signer_from_cose( $decoded );
						if ( null !== $signer ) {
							$this->signer = $signer;
						}
					} else {
						$this->extract_from_cbor( $decoded, 0 );
					}
				}
			} elseif ( 'json' === $type ) {
				$decoded = json_decode( substr( $bytes, $body_start, $body_end - $body_start ), true );
				if ( is_array( $decoded ) ) {
					$this->cbor_decoded = true;
					$this->extract_from_cbor( $decoded, 0 );
				}
			}

			$offset = $body_end;
		}
	}

	/**
	 * Extract leaf certificate O/CN from a decoded COSE_Sign1 structure (x5chain label 33).
	 *
	 * @param array<int|string, mixed> $cose
	 */
	private static function extract_signer_from_cose( array $cose ): ?string {
		$headers = array();
		if ( isset( $cose[1] ) && is_array( $cose[1] ) ) {
			$headers[] = $cose[1];
		}
		if ( isset( $cose[0] ) && is_string( $cose[0] ) && '' !== $cose[0] ) {
			$protected = CborDecoder::decode( $cose[0] );
			if ( is_array( $protected ) ) {
				$headers[] = $protected;
			}
		}
		foreach ( $headers as $map ) {
			$x5chain = $map[33] ?? ( $map['33'] ?? null );
			$leaf    = null;
			if ( is_string( $x5chain ) && '' !== $x5chain ) {
				$leaf = $x5chain;
			} elseif ( is_array( $x5chain ) && isset( $x5chain[0] ) && is_string( $x5chain[0] ) ) {
				$leaf = $x5chain[0];
			}
			if ( null === $leaf || ! function_exists( 'openssl_x509_parse' ) ) {
				continue;
			}
			$pem    = "-----BEGIN CERTIFICATE-----\n" . chunk_split( Crypto::base64( $leaf ), 64, "\n" ) . "-----END CERTIFICATE-----\n";
			$parsed = @openssl_x509_parse( $pem ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $parsed ) && is_array( $parsed['subject'] ?? null ) ) {
				$org = $parsed['subject']['O'] ?? null;
				$cn  = $parsed['subject']['CN'] ?? null;
				$raw = is_string( $org ) && '' !== trim( $org ) ? $org : ( is_string( $cn ) ? $cn : '' );
				if ( '' !== trim( $raw ) ) {
					return trim( $raw );
				}
			}
		}
		return null;
	}

	/**
	 * @param array<int|string, mixed> $node
	 */
	private function extract_from_cbor( array $node, int $depth ): void {
		if ( $depth > 20 ) {
			return;
		}
		foreach ( $node as $key => $value ) {
			if ( 'digitalSourceType' === $key && is_string( $value ) ) {
				$term = SourceRules::normalize( $value );
				if ( '' !== $term ) {
					$this->source_types[] = $term;
				}
			} elseif ( 'claim_generator' === $key && is_string( $value ) && '' !== trim( $value ) ) {
				$this->generators[] = trim( $value );
			} elseif ( 'claim_generator_info' === $key && is_array( $value ) ) {
				$this->extract_generator_info( $value );
			} elseif ( is_array( $value ) ) {
				$this->extract_from_cbor( $value, $depth + 1 );
			}
		}
	}

	/**
	 * @param array<int|string, mixed> $info
	 */
	private function extract_generator_info( array $info ): void {
		if ( isset( $info['name'] ) && is_string( $info['name'] ) && '' !== trim( $info['name'] ) ) {
			$this->generators[] = trim( $info['name'] );
			return;
		}
		foreach ( $info as $entry ) {
			if ( is_array( $entry ) && isset( $entry['name'] ) && is_string( $entry['name'] ) && '' !== trim( $entry['name'] ) ) {
				$this->generators[] = trim( $entry['name'] );
			}
		}
	}

	private function scan_raw_uris( string $bytes ): void {
		if ( preg_match_all( self::RAW_DST_REGEX, $bytes, $matches ) ) {
			foreach ( $matches[1] as $raw ) {
				$term = SourceRules::normalize( (string) $raw );
				if ( '' !== $term ) {
					$this->source_types[] = $term;
				}
			}
		}
	}

	private static function unpack_uint( string $format, string $bytes ): ?int {
		$unpacked = unpack( $format, $bytes );
		return is_array( $unpacked ) && isset( $unpacked[1] ) && is_int( $unpacked[1] ) ? $unpacked[1] : null;
	}
}
