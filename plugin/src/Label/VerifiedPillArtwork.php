<?php

declare(strict_types=1);

namespace Hypertyr\Label;

// Because the pill text follows the site language and the artwork stays.
final class VerifiedPillArtwork {

	public static function key( string $verdict, string $locale, string $wording ): string {
		return $verdict . Placement::WORDINGS[ $wording ] . ( str_starts_with( $locale, 'de' ) ? '-de' : '' );
	}

	public static function slug( string $key, bool $qr ): string {
		return 'verified-' . $key . ( $qr ? '-qr' : '' );
	}
}
