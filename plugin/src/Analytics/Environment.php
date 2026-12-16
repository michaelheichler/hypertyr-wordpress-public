<?php

declare(strict_types=1);

namespace Hypertyr\Analytics;

use Hypertyr\Authorship\Rights;
use Hypertyr\Label\ImageIo;

// Because aggregate analytics omits environment fingerprints, this summary stays local only.
final class Environment {

	/** @return array{image_editor: 'imagick'|'gd'|'none', labelled_count: int} */
	public static function details(): array {
		return array(
			'image_editor'   => self::image_editor(),
			'labelled_count' => Rights::labelled_count(),
		);
	}

	/** @return 'imagick'|'gd'|'none' */
	private static function image_editor(): string {
		if ( ImageIo::imagick_available() ) {
			return 'imagick';
		}
		return function_exists( 'imagecreatetruecolor' ) ? 'gd' : 'none';
	}
}
