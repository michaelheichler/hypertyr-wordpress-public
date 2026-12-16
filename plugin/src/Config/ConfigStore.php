<?php

declare(strict_types=1);

namespace Hypertyr\Config;

use Hypertyr\Support\PluginInfo;

final class ConfigStore {

	public const OPTION = 'hypertyr_config_cache';

	/** @return array{config?: array<string, mixed>, fetched_at?: int, failed_at?: int} */
	public function entry( string $language ): array {
		return $this->cache()[ $language ] ?? array();
	}

	/** @param array<string, mixed> $config */
	public function save( string $language, array $config ): void {
		$cache              = $this->cache();
		$cache[ $language ] = array(
			'config'     => $config,
			'fetched_at' => time(),
		);
		update_option( self::OPTION, $cache, false );
	}

	public function mark_failed( string $language ): void {
		$cache                           = $this->cache();
		$cache[ $language ]['failed_at'] = time();
		update_option( self::OPTION, $cache, false );
	}

	/** @return array<string, mixed> */
	public function bundled( string $language ): array {
		$json    = file_get_contents( plugin_dir_path( PluginInfo::file() ) . "config/fallback-{$language}.json" );
		$decoded = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $decoded ) ? self::string_keyed( $decoded ) : array();
	}

	/** @return array<string, array{config?: array<string, mixed>, fetched_at?: int, failed_at?: int}> */
	private function cache(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $lang => $entry ) {
			if ( is_string( $lang ) && is_array( $entry ) ) {
				$out[ $lang ] = self::normalize_entry( $entry );
			}
		}
		return $out;
	}

	/**
	 * @param array<mixed> $entry
	 * @return array{config?: array<string, mixed>, fetched_at?: int, failed_at?: int}
	 */
	private static function normalize_entry( array $entry ): array {
		$clean = array();
		if ( isset( $entry['config'] ) && is_array( $entry['config'] ) ) {
			$clean['config'] = self::string_keyed( $entry['config'] );
		}
		if ( isset( $entry['fetched_at'] ) && is_numeric( $entry['fetched_at'] ) ) {
			$clean['fetched_at'] = (int) $entry['fetched_at'];
		}
		if ( isset( $entry['failed_at'] ) && is_numeric( $entry['failed_at'] ) ) {
			$clean['failed_at'] = (int) $entry['failed_at'];
		}
		return $clean;
	}

	/**
	 * @param array<mixed> $items
	 * @return array<string, mixed>
	 */
	private static function string_keyed( array $items ): array {
		$out = array();
		foreach ( $items as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
