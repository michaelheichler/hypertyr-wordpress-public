<?php

declare(strict_types=1);

namespace Hypertyr\Frontend;

use Hypertyr\Authorship\ProtectionMode;
use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Check\Certificates;
use Hypertyr\Check\CheckVerdict;
use Hypertyr\Check\ResultTier;
use Hypertyr\Config\Config;
use Hypertyr\Label\LabelState;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Media\PublicFacts;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Media\ResultName;
use Hypertyr\Support\PluginInfo;
use Hypertyr\Support\SiteZone;

/**
 * @phpstan-type ClientConfig array{rest: string, rest_nonce: string, site: string, protection: string, facts_version: string, locale: string, timezone: array{string: string, offset: float}, titles: array{ai_generated: string, ai_modified: string, human_generated: string, authentic: string, leaning_synthetic: string, synthetic: string, ai_edit: string}, checked: array<string, string>, results: array<string, string>, certainties: array{high: string, medium: string}, states: array<string, string>, strings: array<string, string>}
 */
final class Disclosure {

	private const DECLARED_TONE = 'declared';
	private const CORNER_CODES  = array(
		'bottom-right' => 'br',
		'bottom-left'  => 'bl',
		'top-right'    => 'tr',
		'top-left'     => 'tl',
	);

	private static int $sequence = 0;

	/** @var array<int, array<int, array{LabelState, string, string}>> */
	private static array $templates = array();

	/** @var array<int, array<string, string>> */
	private static array $disclosures = array();

	public static function register(): void {
		add_filter( 'wp_content_img_tag', array( self::class, 'content_image' ), 20, 3 );
		add_filter( 'wp_get_attachment_image', array( self::class, 'attachment_image' ), 20, 2 );
		add_action( 'wp_footer', array( self::class, 'render_layer' ), 20 );
		add_action( 'send_headers', array( self::class, 'protect_password_pages' ) );
	}

	public static function protect_password_pages(): void {
		// Password-protected media can appear on other pages after the theme sends headers.
		if ( defined( 'COOKIEHASH' ) && isset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ) && ! headers_sent() ) {
			nocache_headers();
		}
	}

	public static function reset(): void {
		self::$sequence    = 0;
		self::$templates   = array();
		self::$disclosures = array();
	}

	public static function content_image( string $html, string $context, int $attachment_id ): string {
		return self::decorate( $html, $attachment_id );
	}

	public static function attachment_image( string $html, int $attachment_id ): string {
		if ( is_admin() ) {
			return $html;
		}
		return self::decorate( $html, $attachment_id );
	}

	public static function decorate( string $html, int $attachment_id ): string {
		if ( $attachment_id <= 0 || str_contains( $html, 'data-hypertyr' ) || str_contains( $html, 'hypertyr-d-' ) || ! preg_match( '/<img\b/i', $html ) ) {
			return $html;
		}
		$state = AttachmentState::label_state( $attachment_id );
		if ( null === $state || ! PublicFacts::can_view( $attachment_id ) ) {
			return $html;
		}
		if ( ! headers_sent() && ! PublicFacts::is_public( $attachment_id ) ) {
			nocache_headers();
		}
		$tone = self::tone( $attachment_id, $state );
		if ( null === $tone ) {
			return $html;
		}
		self::enqueue();
		$version    = RenderVersion::get( $attachment_id );
		$seq        = ++self::$sequence;
		$desc_id    = 'hypertyr-d-' . $attachment_id . '-' . $seq;
		$key        = 'hypertyr-i-' . $attachment_id . '-' . $seq;
		$look       = self::look( $state );
		$checked    = self::DECLARED_TONE !== $tone;
		$title      = ResultName::checked_title( Placement::from_array( array( 'kind' => $state->kind->value ) + $state->placement ) );
		$disclosure = $state->kind->disclosure( $checked, $title );

		$site_id = get_current_blog_id();
		self::$templates[ $site_id ][ $attachment_id ] ??= array( $state, $tone, $title );
		self::$disclosures[ $site_id ][ $desc_id ]       = $disclosure;

		$html = self::describe( $html, $desc_id );
		$html = self::inject_img_attributes(
			$html,
			array(
				'data-hypertyr'         => (string) $attachment_id,
				'data-hypertyr-key'     => $key,
				'data-corner'           => $look['corner'],
				'data-render-version'   => $version,
				'data-hypertyr-tone'    => $tone,
				'data-hypertyr-scheme'  => $look['scheme'],
				'data-hypertyr-checked' => $checked ? '1' : '0',
				'data-hypertyr-title'   => $title,
				'data-hypertyr-h'       => $look['height'],
				'data-hypertyr-opacity' => $look['opacity'],
			)
		);
		// Because the checked line already names the pill words, the fallback skips the title prefix.
		return self::append_noscript( $html, $checked ? '' : $title, $disclosure );
	}

	/**
	 * @return array{corner: string, scheme: string, height: string, opacity: string}
	 */
	private static function look( LabelState $state ): array {
		$corner  = self::placement_string( $state, 'corner', Placement::CORNER_DEFAULT );
		$variant = self::placement_string( $state, 'variant', 'black' );
		$opacity = self::placement_int( $state, 'opacity', 100 );
		return array(
			'corner'  => self::CORNER_CODES[ $corner ] ?? 'br',
			'scheme'  => str_starts_with( $variant, 'white' ) ? 'light' : 'dark',
			'height'  => (string) self::badge_height_px( self::placement_int( $state, 'size', Placement::SIZE_DEFAULT ) ),
			'opacity' => (string) ( max( Placement::OPACITY_MIN, min( 100, $opacity ) ) / 100 ),
		);
	}

	public static function layer_html(): string {
		$site_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		if ( empty( self::$templates[ $site_id ] ) ) {
			return '';
		}
		$badges = new BadgeSvg();
		$out    = '<div id="hypertyr-badge-layer" class="hypertyr-badge-layer">';
		foreach ( self::$disclosures[ $site_id ] as $desc_id => $text ) {
			$out .= '<span id="' . esc_attr( $desc_id ) . '" class="hypertyr-sr">' . esc_html( $text ) . '</span>';
		}
		foreach ( self::$templates[ $site_id ] as $attachment_id => [ $state, $tone, $title ] ) {
			$button_html = self::badge_button( $badges, $state, $tone, $title );
			$out        .= '<template data-hypertyr-tpl="' . esc_attr( (string) $attachment_id ) . '">' . $button_html . '</template>';
		}
		$out .= '</div>';
		return $out;
	}

	public static function render_layer(): void {
		$html = self::layer_html();
		self::reset();
		if ( '' !== $html ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piece-by-piece in layer_html() and badge_button().
		}
	}

	/**
	 * Inject data attributes onto the first <img> tag without wrapping it.
	 *
	 * @param array<string, string> $attributes
	 */
	public static function inject_img_attributes( string $html, array $attributes ): string {
		$pairs = '';
		foreach ( $attributes as $name => $value ) {
			$pairs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		$updated = preg_replace( '/<img\b/i', '<img' . $pairs, $html, 1 );
		return is_string( $updated ) ? $updated : $html;
	}

	/**
	 * Emit the R73 plain-text <noscript> disclosure right after the labelled image as a sibling.
	 */
	public static function append_noscript( string $html, string $title, string $disclosure ): string {
		$text = '' !== $title && '' !== $disclosure ? $title . ': ' . $disclosure : trim( $title . $disclosure );
		if ( '' === $text ) {
			return $html;
		}
		$fallback = '<noscript><span class="hypertyr-noscript" role="note">' . esc_html( $text ) . '</span></noscript>';
		$pattern  = preg_match( '/<\/picture>/i', $html ) ? '/<\/picture>/i' : '/<img\b[^>]*>/i';
		$updated  = preg_replace_callback(
			$pattern,
			static fn ( array $matches ): string => $matches[0] . $fallback,
			$html,
			1
		);
		return is_string( $updated ) ? $updated : $html . $fallback;
	}

	private static function badge_button( BadgeSvg $badges, LabelState $state, string $tone, string $title ): string {
		$checked = self::DECLARED_TONE !== $tone;
		$variant = self::placement_string( $state, 'variant', 'black' );
		$scheme  = str_starts_with( $variant, 'white' ) ? 'light' : 'dark';
		$size    = self::placement_int( $state, 'size', Placement::SIZE_DEFAULT );
		$height  = self::badge_height_px( $size );
		$layers  = $state->badge_layers();

		$button = '<button type="button" class="hypertyr-badge-btn"'
			. ' data-tone="' . esc_attr( $tone ) . '"'
			. ' data-scheme="' . esc_attr( $scheme ) . '"'
			. ' data-checked="' . ( $checked ? '1' : '0' ) . '"'
			. ' data-title="' . esc_attr( $title ) . '"'
			. ' style="--hypertyr-badge-h:' . esc_attr( (string) $height ) . 'px"'
			. ' aria-haspopup="dialog" aria-expanded="false"'
			. ' aria-label="' . esc_attr( $title ) . '">';
		$medal  = $badges->medal( $state->kind, $tone, $variant, $layers );
		if ( '' === $medal ) {
			return $button . '<span style="background:var(--badge-bg)">' . esc_html( $title ) . '</span></button>';
		}
		$meta = $checked
			? '<span class="hypertyr-badge-wing__meta">'
				. BadgeSvg::certified_symbol_svg()
				. '<span class="hypertyr-badge-wing__meta-text is-strong">' . esc_html__( 'Certified', 'hypertyr' ) . '</span>'
				. '</span>'
			: '<span class="hypertyr-badge-wing__meta">'
				. '<span class="hypertyr-badge-wing__meta-text">' . esc_html__( 'Declared', 'hypertyr' ) . '</span>'
				. '</span>';

		return $button
			. '<span class="hypertyr-badge-shell">'
			. '<span class="hypertyr-badge-glow" aria-hidden="true"></span>'
			. '<span class="hypertyr-badge-sheen" aria-hidden="true"></span>'
			. '<span class="hypertyr-badge-medal">' . $medal . '</span>'
			. '<span class="hypertyr-badge-wing" aria-hidden="true">'
			. '<span class="hypertyr-badge-wing__inner">'
			. '<span class="hypertyr-badge-wing__row">'
			. '<span class="hypertyr-badge-wing__label">' . esc_html( $title ) . '</span>'
			. '<span class="hypertyr-badge-wing__sep"></span>'
			. $meta
			. '</span>'
			. '</span>'
			. '</span>'
			. '</span>'
			. '</button>';
	}

	public static function badge_height_px( int $size ): int {
		$clamped = max( Placement::SIZE_MIN, min( Placement::SIZE_MAX, $size ) );
		return Placement::BADGE_HEIGHTS[ $clamped ];
	}

	private static function tone( int $attachment_id, LabelState $state ): ?string {
		$verified_pill = self::placement_string( $state, 'verified_pill', '' );
		if ( '' === $verified_pill && empty( $state->placement['detect'] ) ) {
			return self::DECLARED_TONE;
		}
		$tier = self::shown_tier( $attachment_id, $state );
		if ( null === $tier ) {
			return null;
		}
		if ( '' !== $verified_pill ) {
			return self::verified_pill_tone( $tier, $verified_pill, $state );
		}
		return $tier->offers( $state->kind->value ) ? BadgeSvg::normalize_tone( $tier->value ) : null;
	}

	private static function shown_tier( int $attachment_id, LabelState $state ): ?ResultTier {
		$test = AttachmentState::test( $attachment_id );
		$tier = AttachmentState::result_tier( $attachment_id );
		if ( null === $tier || $tier->is_diffuse() || $tier->verdict() !== CheckVerdict::of( $test ) ) {
			return null;
		}
		if ( isset( $test['withdrawal'] ) || ! empty( $test['owner_override'] ) || null === Certificates::active_id( $attachment_id ) ) {
			return null;
		}
		$placement = Placement::from_array( array( 'kind' => $state->kind->value ) + $state->placement );
		$slug      = $placement->artwork_slug( determine_locale() );
		if ( ! $placement->is_checked() || null === DisplayArtwork::for_current_site()->bytes( "labels/svg/{$slug}.svg" ) ) {
			return null;
		}
		return $tier;
	}

	private static function verified_pill_tone( ResultTier $tier, string $verified_pill, LabelState $state ): ?string {
		$matches = $tier->offers( ResultTier::VERIFIED_PILL ) && $verified_pill === $tier->verdict()->value && $state->kind->fits( $tier->verdict() );
		return $matches ? BadgeSvg::normalize_tone( $verified_pill ) : null;
	}

	private static function describe( string $html, string $id ): string {
		if ( preg_match( '/\saria-describedby="([^"]*)"/', $html, $match ) ) {
			return str_replace( $match[0], ' aria-describedby="' . esc_attr( trim( $match[1] . ' ' . $id ) ) . '"', $html );
		}
		return preg_replace( '/<img\s/', '<img aria-describedby="' . esc_attr( $id ) . '" ', $html, 1 ) ?? $html;
	}

	private static function enqueue(): void {
		if ( wp_script_is( 'hypertyr-frontend', 'enqueued' ) ) {
			return;
		}
		$url = PluginInfo::url();
		wp_enqueue_style( 'hypertyr-frontend-tokens', $url . 'assets/frontend/frontend-tokens.css', array(), PluginInfo::VERSION );
		wp_enqueue_style( 'hypertyr-frontend', $url . 'assets/frontend/frontend.css', array( 'hypertyr-frontend-tokens' ), PluginInfo::VERSION );
		wp_enqueue_style( 'hypertyr-frontend-popover', $url . 'assets/frontend/frontend-popover.css', array( 'hypertyr-frontend' ), PluginInfo::VERSION );
		wp_enqueue_style( 'hypertyr-frontend-popover-details', $url . 'assets/frontend/frontend-popover-details.css', array( 'hypertyr-frontend-popover' ), PluginInfo::VERSION );
		wp_enqueue_style( 'hypertyr-frontend-statement', $url . 'assets/frontend/frontend-statement.css', array( 'hypertyr-frontend-popover-details' ), PluginInfo::VERSION );
		wp_enqueue_style(
			'hypertyr-frontend-badge',
			$url . 'assets/frontend/frontend-badge.css',
			array(
				'hypertyr-frontend',
				'hypertyr-frontend-popover',
				'hypertyr-frontend-popover-details',
				'hypertyr-frontend-statement',
			),
			PluginInfo::VERSION
		);
		$asset = require PluginInfo::dir() . 'assets/dist/frontend.asset.php';
		wp_enqueue_script(
			'hypertyr-frontend',
			$url . 'assets/dist/frontend.js',
			$asset['dependencies'],
			$asset['version'],
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( 'hypertyr-frontend', 'window.hypertyrFrontend = ' . wp_json_encode( self::client_config() ) . ';', 'before' );
	}

	/** @return ClientConfig */
	private static function client_config(): array {
		$results = ResultName::all();
		return array(
			'rest'          => esc_url_raw( rest_url( 'hypertyr/v1/facts/' ) ),
			'rest_nonce'    => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
			'site'          => esc_url_raw( Config::link( 'homepage' ), array( 'https' ) ),
			'protection'    => ProtectionMode::current()->value,
			'facts_version' => PublicFacts::facts_version(),
			'locale'        => str_replace( '_', '-', determine_locale() ),
			'timezone'      => SiteZone::settings(),
			'titles'        => array(
				'ai_generated'      => 'AI GENERATED',
				'ai_modified'       => 'AI MODIFIED',
				'human_generated'   => 'HUMAN CREATED',
				'authentic'         => mb_strtoupper( $results['authentic'] ),
				'leaning_synthetic' => mb_strtoupper( $results['leaning_synthetic'] ),
				'synthetic'         => mb_strtoupper( $results['synthetic'] ),
				'ai_edit'           => ResultName::AI_EDIT,
			),
			'checked'       => ResultName::checked_words(),
			'results'       => $results,
			'certainties'   => ResultName::certainties(),
			'states'        => self::provenance_states(),
			'strings'       => self::strings(),
		);
	}

	/** @return array<string, string> */
	private static function provenance_states(): array {
		return array(
			'absent'       => __( 'absent', 'hypertyr' ),
			'invalid'      => __( 'invalid', 'hypertyr' ),
			'untrusted'    => __( 'unverified signer', 'hypertyr' ),
			'detected'     => __( 'detected', 'hypertyr' ),
			'not_detected' => __( 'not detected', 'hypertyr' ),
			'not_checked'  => __( 'not checked', 'hypertyr' ),
		);
	}

	/** @return array<string, string> */
	private static function strings(): array {
		$company = Config::get()['company'] ?? 'hypertyr';
		return array(
			'c2pa'                   => __( 'C2PA (origin)', 'hypertyr' ),
			'hypertyr_credential'    => __( 'hypertyr C2PA', 'hypertyr' ),
			'hup'                    => 'hypertyr hUp',
			'credential_declaration' => __( 'Signed self-declaration', 'hypertyr' ),
			'technical_details'      => __( 'Technical details', 'hypertyr' ),
			'credential_cert'        => __( 'hypertyr CERT', 'hypertyr' ),
			'credential_mark'        => __( 'hypertyr MARK', 'hypertyr' ),
			'c2pa_signer'            => __( 'C2PA signer', 'hypertyr' ),
			'date'                   => __( 'Labelled on', 'hypertyr' ),
			'result'                 => __( 'Result', 'hypertyr' ),
			'certainty'              => __( 'Signal strength', 'hypertyr' ),
			'tested_at'              => __( 'Checked on', 'hypertyr' ),
			'certificate_number'     => __( 'Certificate number', 'hypertyr' ),
			'certificate'            => __( 'View Certificate', 'hypertyr' ),
			'download_big'           => __( 'Big', 'hypertyr' ),
			'download_small'         => __( 'Small', 'hypertyr' ),
			'blocked'                => __( 'The site offers no download of this image.', 'hypertyr' ),
			'close'                  => __( 'Close', 'hypertyr' ),
			'dialog'                 => __( 'Image provenance', 'hypertyr' ),
			'qr'                     => __( 'QR code that opens the public Certificate', 'hypertyr' ),
			'qr_mobile_hint'         => __( 'The QR code opens the signed Certificate on another device.', 'hypertyr' ),
			'file_journey'           => __( 'File & metadata', 'hypertyr' ),
			'passport'               => __( 'Authenticity passport', 'hypertyr' ),
			'checked_by'             => __( 'Checked by', 'hypertyr' ),
			'analysis_drawer'        => __( 'Analysis & metadata', 'hypertyr' ),
			'details_drawer'         => __( 'Certificate & provenance details', 'hypertyr' ),
			/* translators: because word order varies, %d holds the passport check count */
			'checks_count'           => __( '%d checks', 'hypertyr' ),
			/* translators: because word order varies, %d holds the detail count */
			'facts_count'            => __( '%d details', 'hypertyr' ),
			'loading'                => __( 'Loading provenance details…', 'hypertyr' ),
			'load_error'             => __( 'The provenance details could not be loaded.', 'hypertyr' ),
			'retry'                  => __( 'Try again', 'hypertyr' ),
			'opens_new_tab'          => __( 'opens in a new tab', 'hypertyr' ),
			'protected_toast'        => __( 'Direct saving is protected. Download Big or Small for the labelled copy.', 'hypertyr' ),
			'blocked_toast'          => __( 'Direct saving is protected. Downloads are disabled for this image.', 'hypertyr' ),
			/* translators:because word order varies, %s holds the withdrawal date */
			'withdrawn_on'           => __( 'Publication withdrawn on %s', 'hypertyr' ),
			'withdrawn'              => __( 'Publication withdrawn', 'hypertyr' ),
			'by'                     => is_string( $company ) ? $company : 'hypertyr',
		);
	}

	private static function placement_string( LabelState $state, string $key, string $fallback ): string {
		$value = $state->placement[ $key ] ?? null;
		return is_string( $value ) ? $value : $fallback;
	}

	private static function placement_int( LabelState $state, string $key, int $fallback ): int {
		$value = $state->placement[ $key ] ?? null;
		return is_numeric( $value ) ? (int) $value : $fallback;
	}
}
