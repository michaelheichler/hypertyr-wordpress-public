<?php

declare(strict_types=1);

namespace Hypertyr;

use Hypertyr\Admin\Assets;
use Hypertyr\Admin\DisplayImage;
use Hypertyr\Authorship\Authorship;
use Hypertyr\Admin\LabelFilter;
use Hypertyr\Admin\MediaLibrary;
use Hypertyr\Admin\NetworkOverview;
use Hypertyr\Admin\OverviewExport;
use Hypertyr\Admin\PdfDownload;
use Hypertyr\Admin\PhpSecurityNotice;
use Hypertyr\Admin\SettingsPage;
use Hypertyr\Admin\SiteHealth;
use Hypertyr\Admin\WizardScreen;
use Hypertyr\Config\Config;
use Hypertyr\Connection\Connection;
use Hypertyr\Connection\OAuth;
use Hypertyr\ErrorReports\FailureWatch;
use Hypertyr\Frontend\Disclosure;
use Hypertyr\Frontend\TransparencyStatement;
use Hypertyr\Inspection\CaptureHint;
use Hypertyr\Jobs\Jobs;
use Hypertyr\Media\AsideRepair;
use Hypertyr\Media\RenderVersion;
use Hypertyr\Protect\MatchingAutoFingerprint;
use Hypertyr\Protect\TdmRep;
use Hypertyr\Label\SizeSigner;
use Hypertyr\Label\VerifiedPills;
use Hypertyr\Rest\AnalyticsController;
use Hypertyr\Rest\BugReportController;
use Hypertyr\Rest\DeclarationProof;
use Hypertyr\Rest\FactsController;
use Hypertyr\Rest\WizardController;
use Hypertyr\Rest\AttachmentController;
use Hypertyr\Rest\SiteController;
use Hypertyr\Support\GermanTranslations;
use Hypertyr\Check\FileBinding;
use Hypertyr\Wizard\WizardSession;

final class Plugin {

	public static function boot(): void {
		FailureWatch::register();
		GermanTranslations::register();
		Lifecycle::maybe_upgrade();
		Jobs::register();
		AsideRepair::register();
		Disclosure::register();
		TransparencyStatement::register();
		TdmRep::register();
		MatchingAutoFingerprint::register();
		RenderVersion::register();
		FileBinding::register();
		Authorship::register();
		VerifiedPills::register();
		SizeSigner::register();
		WizardSession::register();
		CaptureHint::register();
		add_action( 'hypertyr_key_rejected', array( Connection::class, 'mark_revoked' ), 10, 0 );
		add_action( 'wp_initialize_site', array( Lifecycle::class, 'install_new_site' ), 20 );
		add_action( 'rest_api_init', self::register_routes( ... ) );
		if ( is_admin() ) {
			self::boot_admin();
		}
		Cli\PurgeCommand::register();
	}

	private static function register_routes(): void {
		SiteController::register();
		DeclarationProof::register();
		AttachmentController::register();
		WizardController::register();
		FactsController::register();
		AnalyticsController::register();
		BugReportController::register();
	}

	private static function boot_admin(): void {
		( new OAuth( SettingsPage::url() ) )->register();
		SettingsPage::register();
		MediaLibrary::register();
		LabelFilter::register();
		Assets::register();
		DisplayImage::register();
		WizardScreen::register();
		PdfDownload::register();
		OverviewExport::register();
		PhpSecurityNotice::register();
		SiteHealth::register();
		Privacy::register();
		add_action( 'admin_init', array( Config::class, 'refresh_if_stale' ) );
		if ( is_multisite() ) {
			NetworkOverview::register();
		}
	}
}
