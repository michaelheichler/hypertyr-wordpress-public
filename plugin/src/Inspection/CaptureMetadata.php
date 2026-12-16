<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

// Because hosts often lack the exif extension, the plugin reads the bytes itself.
final class CaptureMetadata {

	private function __construct(
		public readonly string $camera,
		public readonly string $editor
	) {}

	/**
	 * @param array<int|string, mixed> $data
	 */
	public static function from_array( array $data ): self {
		$camera = $data['camera'] ?? '';
		$editor = $data['editor'] ?? '';
		return new self(
			is_string( $camera ) ? $camera : '',
			is_string( $editor ) ? $editor : ''
		);
	}

	/**
	 * @return array{camera: string, editor: string}
	 */
	public function to_array(): array {
		return array(
			'camera' => $this->camera,
			'editor' => $this->editor,
		);
	}

	public static function read_file( string $path ): self {
		[ $tiff, $xmp ] = MetadataBlocks::of_file( $path );
		$tags           = ExifStrings::ifd0( $tiff );
		return new self(
			self::camera( $tags[ ExifStrings::MAKE ] ?? '', $tags[ ExifStrings::MODEL ] ?? '' ),
			self::editor( $tags[ ExifStrings::SOFTWARE ] ?? '', self::creator_tool( $xmp ) )
		);
	}

	private static function camera( string $make, string $model ): string {
		$make  = self::shown( $make );
		$model = self::shown( $model );
		if ( '' === $model ) {
			return '';
		}
		$brand = strtok( $make, ' ' );
		$named = '' === $make || false === $brand || 0 === stripos( $model, $brand );
		return $named ? $model : self::shown( $make . ' ' . $model );
	}

	private static function editor( string $software, string $creator_tool ): string {
		foreach ( array( $software, $creator_tool ) as $candidate ) {
			if ( PhotoEditors::named_in( $candidate ) ) {
				return self::shown( $candidate );
			}
		}
		return '';
	}

	// Because the text reaches the admin like the C2PA source name does.
	private static function shown( string $text ): string {
		return mb_strimwidth( sanitize_text_field( $text ), 0, Provenance::SOURCE_MAX_LENGTH, '…' );
	}

	private static function creator_tool( string $xmp ): string {
		$found = preg_match( '#xmp:CreatorTool\s*=\s*"([^"]*)"#', $xmp, $match ) || preg_match( '#<xmp:CreatorTool>(.*?)</xmp:CreatorTool>#s', $xmp, $match );
		return $found ? html_entity_decode( $match[1], ENT_XML1 ) : '';
	}
}
