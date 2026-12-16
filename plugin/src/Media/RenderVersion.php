<?php

declare(strict_types=1);

namespace Hypertyr\Media;

use Hypertyr\Protect\ProtectedDownload;

final class RenderVersion {

	public const QUERY   = 'hv';
	public const VERSION = 'hypertyr_render_version';

	public static function register(): void {
		ProtectedDownload::register();
		add_action( 'delete_attachment', array( DownloadRendition::class, 'delete_copies' ), 10 );
	}

	public static function get( int $id ): string {
		$meta = wp_get_attachment_metadata( $id, true );
		return is_array( $meta ) && is_string( $meta[ self::VERSION ] ?? null ) ? $meta[ self::VERSION ] : '';
	}

	public static function publish( int $id ): string {
		$version               = wp_generate_uuid4();
		$raw                   = wp_get_attachment_metadata( $id, true );
		$meta                  = is_array( $raw ) ? $raw : array();
		$meta[ self::VERSION ] = $version;
		update_post_meta( $id, '_wp_attachment_metadata', $meta );
		return $version;
	}

	public static function invalidate_pages( int $id, string $version ): void {
		$posts = EmbeddingPosts::ids( $id );
		foreach ( $posts as $post ) {
			clean_post_cache( $post );
		}
		self::purge_page_caches( $posts );
		do_action( 'hypertyr_attachment_rendered', $id, $version, $posts );
	}

	/**
	 * @param list<int> $posts
	 */
	private static function purge_page_caches( array $posts ): void {
		foreach ( $posts as $post_id ) {
			$post = (int) $post_id;
			if ( function_exists( 'rocket_clean_post' ) ) {
				rocket_clean_post( $post );
			}
			do_action( 'litespeed_purge_post', $post );
			if ( function_exists( 'w3tc_flush_post' ) ) {
				w3tc_flush_post( $post );
			}
			if ( function_exists( 'wpsc_delete_post_cache' ) ) {
				wpsc_delete_post_cache( $post );
			}
		}
	}

	public static function url( string $url, string $version ): string {
		return '' === $url || '' === $version ? $url : add_query_arg( self::QUERY, $version, $url );
	}
}
