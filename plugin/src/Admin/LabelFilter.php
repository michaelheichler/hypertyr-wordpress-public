<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\MetaQuery;

final class LabelFilter {

	public const PARAM         = 'hypertyr_view';
	public const UNLABELLED    = 'unlabelled';
	public const AI_UNLABELLED = 'ai_unlabelled';

	public static function register(): void {
		add_action( 'restrict_manage_posts', array( self::class, 'dropdown' ) );
		add_action( 'pre_get_posts', array( self::class, 'apply' ) );
		add_filter( 'ajax_query_attachments_args', array( self::class, 'apply_to_grid' ) );
	}

	// Because core drops unknown keys from the grid query before this filter runs.
	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public static function apply_to_grid( array $args ): array {
		$query = isset( $_REQUEST['query'] ) && is_array( $_REQUEST['query'] ) ? wp_unslash( $_REQUEST['query'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$view  = is_string( $query[ self::PARAM ] ?? null ) ? sanitize_key( $query[ self::PARAM ] ) : '';
		return self::query_args( $args, $view );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>
	 */
	public static function query_args( array $args, string $view ): array {
		if ( ! in_array( $view, array( self::UNLABELLED, self::AI_UNLABELLED ), true ) ) {
			return $args;
		}
		$clauses = array(
			array(
				'key'     => AttachmentState::LABEL_META,
				'compare' => 'NOT EXISTS',
			),
		);
		if ( self::AI_UNLABELLED === $view ) {
			$clauses[] = array(
				'key'     => AttachmentState::AI_SIGNAL_META,
				'compare' => 'EXISTS',
			);
		}
		$mimes = self::labelable( $args['post_mime_type'] ?? '' );
		if ( array() === $mimes ) {
			$args['post__in'] = array( 0 );
		} else {
			$args['post_mime_type'] = $mimes;
		}
		return MetaQuery::require_all( $args, $clauses );
	}

	/**
	 * @return list<string>
	 */
	private static function labelable( mixed $requested ): array {
		$parts     = is_array( $requested ) ? array_filter( $requested, 'is_string' ) : ( is_string( $requested ) ? explode( ',', $requested ) : array() );
		$requested = array_filter( array_map( 'trim', $parts ) );
		if ( array() === $requested ) {
			return AttachmentState::MIMES;
		}
		$matches = static fn ( string $mime ): bool => in_array( $mime, $requested, true ) || in_array( strtok( $mime, '/' ), $requested, true );
		return array_values( array_filter( AttachmentState::MIMES, $matches ) );
	}

	public static function dropdown( string $post_type ): void {
		if ( 'attachment' !== $post_type ) {
			return;
		}
		$current = self::current();
		$options = array(
			''                  => __( 'All Labels', 'hypertyr' ),
			self::UNLABELLED    => __( 'Unlabelled', 'hypertyr' ),
			self::AI_UNLABELLED => __( 'AI provenance, without Label', 'hypertyr' ),
		);
		echo '<label for="hypertyr-view" class="screen-reader-text">' . esc_html__( 'Filter by Label', 'hypertyr' ) . '</label>';
		echo '<select name="' . esc_attr( self::PARAM ) . '" id="hypertyr-view">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	public static function apply( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) {
			return;
		}
		$current = array_filter(
			array(
				'post_mime_type' => $query->get( 'post_mime_type' ),
				'meta_query'     => $query->get( 'meta_query' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			)
		);
		$args    = self::query_args( $current, self::current() );
		foreach ( $args as $key => $value ) {
			$query->set( $key, $value );
		}
	}

	private static function current(): string {
		return isset( $_GET[ self::PARAM ] ) && is_string( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
}
