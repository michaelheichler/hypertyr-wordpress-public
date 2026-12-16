<?php

declare(strict_types=1);

namespace Hypertyr\Inspection;

// Because camera firmware also fills Software, only known editors count as edits.
final class PhotoEditors {

	private const NAMES = array(
		'Photoshop',
		'Lightroom',
		'GIMP',
		'Affinity',
		'Capture One',
		'Snapseed',
		'darktable',
		'RawTherapee',
		'Luminar',
		'Pixelmator',
		'DxO PhotoLab',
		'ON1 Photo',
		'Paint.NET',
		'Photopea',
		'PaintShop Pro',
		'ACDSee',
	);

	public static function named_in( string $software ): bool {
		foreach ( self::NAMES as $name ) {
			if ( 1 === preg_match( '/\b' . preg_quote( $name, '/' ) . '\b/i', $software ) ) {
				return true;
			}
		}
		return false;
	}
}
