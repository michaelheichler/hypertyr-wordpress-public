<?php

declare(strict_types=1);

namespace Hypertyr\Frontend;

use Hypertyr\Check\CheckStatus;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Support\MetaQuery;
use Hypertyr\Support\PluginInfo;

/**
 * Zero-backend EU AI Act Article 50 Site Transparency Statement.
 *
 * Exposes the `[hypertyr_statement]` shortcode and the dynamic `hypertyr/statement`
 * Gutenberg block for imprint, footer, and editorial transparency pages.
 */
final class TransparencyStatement {

	public const SHORTCODE     = 'hypertyr_statement';
	public const BLOCK_NAME    = 'hypertyr/statement';
	public const TRANSIENT_KEY = 'hypertyr_statement_counts';
	private const CACHE_TTL    = 5 * MINUTE_IN_SECONDS;

	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'render_shortcode' ) );
		add_action( 'init', array( self::class, 'register_block' ) );
		add_action( 'added_post_meta', array( self::class, 'maybe_invalidate_cache' ), 10, 3 );
		add_action( 'updated_post_meta', array( self::class, 'maybe_invalidate_cache' ), 10, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'maybe_invalidate_cache' ), 10, 3 );
	}

	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		register_block_type(
			PluginInfo::dir() . 'assets/blocks/statement',
			array(
				'title'           => __( 'Image transparency statement', 'hypertyr' ),
				'description'     => __( 'Displays an EU AI Act image transparency notice with live site counts.', 'hypertyr' ),
				'render_callback' => array( self::class, 'render_block' ),
			)
		);
	}

	/**
	 * @param array<string, mixed>|string $atts
	 */
	public static function render_shortcode( array|string $atts = array() ): string {
		$parsed = shortcode_atts(
			array(
				'style'       => 'card',
				'show_counts' => 'true',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		return self::render(
			array(
				'style'       => (string) $parsed['style'],
				'show_counts' => filter_var( $parsed['show_counts'], FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public static function render_block( array $attributes = array() ): string {
		return self::render( $attributes );
	}

	/**
	 * @param array<string, mixed>       $options
	 * @param array{labelled:int,checked:int}|null $counts_override Optional test seam.
	 */
	public static function render( array $options = array(), ?array $counts_override = null ): string {
		self::enqueue_styles();

		$style       = 'compact' === ( $options['style'] ?? 'card' ) ? 'compact' : 'card';
		$show_counts = ! array_key_exists( 'show_counts', $options ) || (bool) $options['show_counts'];
		$counts      = $counts_override ?? self::counts();

		$labelled = max( 0, (int) ( $counts['labelled'] ?? 0 ) );
		$checked  = max( 0, (int) ( $counts['checked'] ?? 0 ) );

		$stats_html = '';
		if ( $show_counts && $labelled > 0 ) {
			$labelled_text = sprintf(
				/* translators: because plural forms vary, %s holds the labelled image count */
				_n( '%s labelled image', '%s labelled images', $labelled, 'hypertyr' ),
				number_format_i18n( $labelled )
			);
			$items = array(
				'<span class="hypertyr-statement__stat">' . esc_html( $labelled_text ) . '</span>',
			);
			if ( $checked > 0 ) {
				$checked_text = sprintf(
					/* translators: because plural forms vary, %s holds the checked image count */
					_n( '%s checked image', '%s checked images', $checked, 'hypertyr' ),
					number_format_i18n( $checked )
				);
				$items[] = '<span class="hypertyr-statement__stat is-checked">' . esc_html( $checked_text ) . '</span>';
			}
			$stats_html = '<div class="hypertyr-statement__stats">' . implode( '', $items ) . '</div>';
		}

		$heading = __( 'Image transparency', 'hypertyr' );
		$body    = __( 'Images published on this website are disclosed with visible origin Labels and embedded provenance metadata in accordance with EU AI Act Article 50.', 'hypertyr' );
		$aria    = __( 'Image transparency disclosure', 'hypertyr' );

		return '<aside class="hypertyr-statement is-' . esc_attr( $style ) . '" aria-label="' . esc_attr( $aria ) . '">'
			. '<div class="hypertyr-statement__head">'
			. '<span class="hypertyr-statement__title">' . esc_html( $heading ) . '</span>'
			. '<span class="hypertyr-statement__brand" aria-hidden="true">' . BadgeSvg::detect_lockup_svg() . '</span>'
			. '</div>'
			. '<p class="hypertyr-statement__copy">' . esc_html( $body ) . '</p>'
			. $stats_html
			. '</aside>';
	}

	private static function enqueue_styles(): void {
		if ( ! function_exists( 'wp_enqueue_style' ) || ! defined( 'HYPERTYR_URL' ) || ! defined( 'HYPERTYR_VERSION' ) ) {
			return;
		}
		wp_enqueue_style( 'hypertyr-frontend-tokens', HYPERTYR_URL . 'assets/frontend/frontend-tokens.css', array(), HYPERTYR_VERSION );
		wp_enqueue_style( 'hypertyr-frontend', HYPERTYR_URL . 'assets/frontend/frontend.css', array( 'hypertyr-frontend-tokens' ), HYPERTYR_VERSION );
		wp_enqueue_style( 'hypertyr-frontend-popover', HYPERTYR_URL . 'assets/frontend/frontend-popover.css', array( 'hypertyr-frontend' ), HYPERTYR_VERSION );
		wp_enqueue_style( 'hypertyr-frontend-popover-details', HYPERTYR_URL . 'assets/frontend/frontend-popover-details.css', array( 'hypertyr-frontend-popover' ), HYPERTYR_VERSION );
		wp_enqueue_style( 'hypertyr-frontend-statement', HYPERTYR_URL . 'assets/frontend/frontend-statement.css', array( 'hypertyr-frontend-popover-details' ), HYPERTYR_VERSION );
	}

	/**
	 * @return array{labelled: int, checked: int}
	 */
	public static function counts(): array {
		$cached = get_transient( self::TRANSIENT_KEY );
		if ( is_array( $cached ) && is_numeric( $cached['labelled'] ?? null ) && is_numeric( $cached['checked'] ?? null ) ) {
			return array(
				'labelled' => (int) $cached['labelled'],
				'checked'  => (int) $cached['checked'],
			);
		}
		$counts = array(
			'labelled' => self::query_count(
				MetaQuery::require_all(
					array( 'post_mime_type' => AttachmentState::MIMES ),
					array(
						array(
							'key'     => AttachmentState::LABEL_META,
							'compare' => 'EXISTS',
						),
					)
				)
			),
			'checked'  => self::query_count(
				MetaQuery::require_all(
					array( 'post_mime_type' => AttachmentState::MIMES ),
					array(
						array(
							'key'     => AttachmentState::TEST_META,
							'value'   => sprintf( '"status";s:%d:"%s"', strlen( CheckStatus::Complete->value ), CheckStatus::Complete->value ),
							'compare' => 'LIKE',
						),
					)
				)
			),
		);
		set_transient( self::TRANSIENT_KEY, $counts, self::CACHE_TTL );
		return $counts;
	}

	/**
	 * @param mixed $meta_id
	 * @param mixed $object_id
	 * @param mixed $meta_key
	 */
	public static function maybe_invalidate_cache( mixed $meta_id, mixed $object_id, mixed $meta_key ): void {
		unset( $meta_id, $object_id );
		if ( in_array( $meta_key, array( AttachmentState::LABEL_META, AttachmentState::TEST_META ), true ) ) {
			delete_transient( self::TRANSIENT_KEY );
		}
	}

	/** @param array<string, mixed> $args */
	private static function query_count( array $args ): int {
		$query = new \WP_Query(
			$args + array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return (int) $query->found_posts;
	}
}
