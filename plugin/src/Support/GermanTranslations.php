<?php

declare(strict_types=1);

namespace Hypertyr\Support;

// Because only de_DE ships, every other German locale borrows its files.
final class GermanTranslations {

	private const DOMAIN = 'hypertyr';
	private const SOURCE = 'de_DE';
	private const FILE   = '/^hypertyr-(de_[A-Z]{2}(?:_[a-z]+)?)([.-].+)$/';

	public static function register(): void {
		add_filter( 'lang_dir_for_domain', array( self::class, 'language_dir' ), 10, 3 );
		add_filter( 'load_textdomain_mofile', array( self::class, 'mofile' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
	}

	// WordPress 6.8 skips the Domain Path header for network-activated plugins.
	public static function language_dir( mixed $path, string $domain, string $locale ): mixed {
		if ( false === $path && self::DOMAIN === $domain && str_starts_with( $locale, 'de_' ) ) {
			return self::directory();
		}
		return $path;
	}

	public static function mofile( string $mofile, string $domain ): string {
		return self::DOMAIN === $domain ? self::borrowed( $mofile ) : $mofile;
	}

	public static function script_file( mixed $file, string $handle, string $domain ): mixed {
		return self::DOMAIN === $domain && is_string( $file ) ? self::borrowed( $file ) : $file;
	}

	private static function borrowed( string $file ): string {
		if ( is_readable( $file ) || 1 !== preg_match( self::FILE, basename( $file ), $match ) || self::SOURCE === $match[1] ) {
			return $file;
		}
		$source = self::directory() . 'hypertyr-' . self::SOURCE . $match[2];
		return is_readable( $source ) ? $source : $file;
	}

	private static function directory(): string {
		return PluginInfo::dir() . 'languages/';
	}
}
