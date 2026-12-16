<?php

declare(strict_types=1);

namespace Hypertyr\Admin;

use Hypertyr\Analytics\Consent;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Authorship\Rights;
use Hypertyr\Config\Config;
use Hypertyr\Rest\AnalyticsController;
use Hypertyr\Rest\DeclarationProof;
use Hypertyr\Rest\SiteController;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\OAuth;
use Hypertyr\Events\EventQueue;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Brand\DisplayArtwork;
use Hypertyr\Label\ImageIo;
use Hypertyr\Label\Placement;
use Hypertyr\Media\AttachmentState;
use Hypertyr\Privacy;
use Hypertyr\Protect\TdmRep;
use Hypertyr\Support\PlanSettings;
use Hypertyr\Support\SiteZone;
use Hypertyr\Check\CheckService;
use Hypertyr\Wizard\WizardAccess;

final class ClientState {

	/**
	 * @return array<string, mixed>
	 */
	public static function build( bool $suggestions = false ): array {
		$config  = Config::get();
		$account = Connection::effective_account();
		$state   = array(
			'version'          => defined( 'HYPERTYR_VERSION' ) ? (string) HYPERTYR_VERSION : '',
			'connection'       => self::connection(),
			'locale'           => str_replace( '_', '-', get_user_locale() ),
			'siteLocale'       => str_replace( '_', '-', get_locale() ),
			'timezone'         => SiteZone::settings(),
			'canManage'        => current_user_can( 'manage_options' ),
			'canTest'          => $account->can( 'tests' ) && current_user_can( CheckService::capability() ),
			'settings'         => PlanSettings::visible( $account ),
			'badgeHeights'     => Placement::BADGE_HEIGHTS,
			'tdmrep_reachable' => TdmRep::reachable(),
			'tier'             => $account->tier,
			'capabilities'     => $account->capabilities,
			'analytics'        => array(
				'interaction' => Consent::interaction(),
				'endpoint'    => esc_url_raw( add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( SiteController::NAMESPACE . AnalyticsController::PATH ) ) ),
			),
			'limits'           => array(
				'sizeMin'    => Placement::SIZE_MIN,
				'sizeMax'    => Placement::SIZE_MAX,
				'opacityMin' => Placement::OPACITY_MIN,
			),
			'config'           => self::config( $config ),
			'urls'             => self::urls(),
			'uploadMax'        => wp_max_upload_size(),
			'uploadWizard'     => array(
				'active' => WizardAccess::wizard_active( get_current_user_id() ),
				'mimes'  => AttachmentState::MIMES,
			),
			'preview'          => AttachmentState::latest_preview_url() ?? DisplayImage::url( DisplayArtwork::SAMPLE ),
			'privacy'          => Privacy::notice(),
			'health'           => null,
			'imagick'          => ImageIo::imagick_available(),
			'queue'            => array(
				'bulk'   => Jobs::pending_bulk(),
				'events' => EventQueue::pending(),
			),
		);
		if ( $suggestions ) {
			$state['authorship_suggestions'] = Authorship::site_suggestions();
			$state['labelled_count']         = Rights::labelled_count();
		}
		return $state;
	}

	/**
	 * @return array{connect: string, overview: string, settings: string, notifications: string, status: string, upload: string, artwork: string, brand: string, pdf: string, overviewCsv: string, privacyPage: string, media: string, library: string, plugins: string}
	 */
	private static function urls(): array {
		return array(
			'connect'       => OAuth::start_url(),
			'overview'      => SettingsPage::url(),
			'settings'      => SettingsPage::url( SettingsPage::SETTINGS_SLUG ),
			'notifications' => SettingsPage::url( SettingsPage::NOTIFICATIONS_SLUG ),
			'status'        => SettingsPage::url( SettingsPage::STATUS_SLUG ),
			'upload'        => admin_url( 'media-new.php' ),
			'artwork'       => DisplayImage::url( 'labels/' ),
			'brand'         => DisplayImage::url( 'brand/' ),
			'pdf'           => PdfDownload::url(),
			'overviewCsv'   => OverviewExport::url(),
			'privacyPage'   => admin_url( 'options-privacy.php?tab=policyguide' ),
			'media'         => rest_url( 'wp/v2/media' ),
			'library'       => admin_url( 'upload.php' ),
			'plugins'       => admin_url( 'plugins.php' ),
		);
	}

	/**
	 * @return array{state: string, usable: bool, service: string, account: array{email_masked?: string, display_name?: string}, quota: array<string, string|int|float|bool|null>, features: array<string, bool>, trust: array<string, mixed>|null, declarationsAvailable: bool, wordpressOnly: bool, betaPhase: bool, connectedAt: int, verifiedAt: ?string, notifications: array<string, mixed>|null, checkedAt: int, graceEndsAt: int, method: string}
	 */
	private static function connection(): array {
		$summary = Connection::summary();
		$account = $summary['account'];
		return array(
			'state'                 => $summary['state'],
			'usable'                => Connection::is_usable(),
			'service'               => Connection::service(),
			'account'               => current_user_can( 'manage_options' ) ? array(
				'email_masked' => $account->email_masked,
				'display_name' => $account->display_name,
			) : array(),
			'quota'                 => $account->quota->to_array(),
			'features'              => $account->features,
			'trust'                 => current_user_can( 'manage_options' ) ? $account->trust : null,
			'declarationsAvailable' => 'disconnected' === $summary['state'] ? DeclarationProof::available() : $account->declarations_available,
			'wordpressOnly'         => $account->wordpress_only,
			'betaPhase'             => $account->beta_phase,
			'connectedAt'           => $summary['connected_at'],
			'verifiedAt'            => $account->connection_verified_at,
			'notifications'         => current_user_can( 'manage_options' ) ? $account->notifications : null,
			'checkedAt'             => $summary['checked_at'],
			'graceEndsAt'           => $summary['grace_ends'],
			'method'                => $summary['method'],
		);
	}

	/**
	 * @param array<int|string, mixed> $config
	 * @return array{company: string, links: array<string, string>, texts: array<string, string>, enterprise: array{title: string, intro: string, points: list<string>, cta_label: string, cta_url: string}}
	 */
	private static function config( array $config ): array {
		$raw_links              = is_array( $config['links'] ?? null ) ? $config['links'] : array();
		$web_links              = array_intersect_key( $raw_links, array_flip( array( 'verify', 'homepage', 'privacy', 'register' ) ) );
		$links                  = array_map( static fn ( string $url ): string => esc_url_raw( $url, array( 'https' ) ), array_filter( $web_links, 'is_string' ) );
		$support                = $raw_links['support_email'] ?? null;
		$links['support_email'] = is_string( $support ) && is_email( $support ) ? $support : 'support@hypertyr.de';
		$links['contact']       = 'mailto:' . $links['support_email'];
		$raw_texts              = is_array( $config['texts'] ?? null ) ? $config['texts'] : array();
		$texts                  = array_map( 'sanitize_text_field', array_filter( $raw_texts, 'is_string' ) );
		return array(
			'company'    => sanitize_text_field( is_string( $config['company'] ?? null ) ? $config['company'] : '' ),
			'links'      => $links,
			'texts'      => $texts,
			'enterprise' => self::enterprise( is_array( $config['enterprise_panel'] ?? null ) ? $config['enterprise_panel'] : array(), $links['contact'] ),
		);
	}

	/**
	 * @param array<int|string, mixed> $panel
	 * @return array{title: string, intro: string, points: list<string>, cta_label: string, cta_url: string}
	 */
	private static function enterprise( array $panel, string $contact ): array {
		$raw_points = is_array( $panel['points'] ?? null ) ? $panel['points'] : array();
		$points     = array_values( array_map( static fn ( string|int|float $point ): string => sanitize_text_field( (string) $point ), array_filter( $raw_points, static fn ( mixed $point ): bool => is_string( $point ) || is_int( $point ) || is_float( $point ) ) ) );
		return array(
			'title'     => sanitize_text_field( is_string( $panel['title'] ?? null ) ? $panel['title'] : '' ),
			'intro'     => sanitize_text_field( is_string( $panel['intro'] ?? null ) ? $panel['intro'] : '' ),
			'points'    => $points,
			'cta_label' => sanitize_text_field( is_string( $panel['cta_label'] ?? null ) ? $panel['cta_label'] : '' ),
			'cta_url'   => $contact,
		);
	}
}
