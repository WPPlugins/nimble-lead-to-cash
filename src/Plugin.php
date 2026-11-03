<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash;

use NimblePlugins\LeadToCash\Admin\AdminAssets;
use NimblePlugins\LeadToCash\Admin\AdminPage;
use NimblePlugins\LeadToCash\Admin\ProNotice;
use NimblePlugins\LeadToCash\Admin\UsersPage;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Database\Installer;
use NimblePlugins\LeadToCash\Frontend\AppPage;
use NimblePlugins\LeadToCash\Export\CompleteExport;
use NimblePlugins\LeadToCash\Documents\InvoiceDocumentPage;
use NimblePlugins\LeadToCash\Documents\InvoiceArchivePage;
use NimblePlugins\LeadToCash\Documents\DocumentDownloadPage;
use NimblePlugins\LeadToCash\Documents\QuoteDocumentPage;
use NimblePlugins\LeadToCash\Privacy\PrivacyIntegration;
use NimblePlugins\LeadToCash\Repositories\ContactRepository;
use NimblePlugins\LeadToCash\Repositories\DocumentRepository;
use NimblePlugins\LeadToCash\Repositories\EventRepository;
use NimblePlugins\LeadToCash\Repositories\LeadRepository;
use NimblePlugins\LeadToCash\Repositories\AuditRepository;
use NimblePlugins\LeadToCash\Repositories\CompletedRepository;
use NimblePlugins\LeadToCash\Repositories\InvoiceRepository;
use NimblePlugins\LeadToCash\Repositories\JobRepository;
use NimblePlugins\LeadToCash\Repositories\NotificationRepository;
use NimblePlugins\LeadToCash\Repositories\PaymentRepository;
use NimblePlugins\LeadToCash\Repositories\PriceCatalogRepository;
use NimblePlugins\LeadToCash\Repositories\QuoteDocumentRepository;
use NimblePlugins\LeadToCash\Repositories\QuoteRepository;
use NimblePlugins\LeadToCash\Repositories\LeadEconomyDiagnostics;
use NimblePlugins\LeadToCash\Repositories\ReportRepository;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use NimblePlugins\LeadToCash\REST\AuthController;
use NimblePlugins\LeadToCash\REST\CustomerController;
use NimblePlugins\LeadToCash\REST\DashboardController;
use NimblePlugins\LeadToCash\REST\EmailCheckController;
use NimblePlugins\LeadToCash\REST\HealthController;
use NimblePlugins\LeadToCash\REST\LeadController;
use NimblePlugins\LeadToCash\REST\PriceCatalogController;
use NimblePlugins\LeadToCash\REST\QuoteTemplateController;
use NimblePlugins\LeadToCash\REST\AccessController;
use NimblePlugins\LeadToCash\REST\SettingsController;
use NimblePlugins\LeadToCash\REST\DocumentController;
use NimblePlugins\LeadToCash\REST\VatLookupController;
use NimblePlugins\LeadToCash\REST\AuditController;
use NimblePlugins\LeadToCash\REST\CompletedController;
use NimblePlugins\LeadToCash\REST\DeletionController;
use NimblePlugins\LeadToCash\REST\InvoiceController;
use NimblePlugins\LeadToCash\REST\JobController;
use NimblePlugins\LeadToCash\REST\NotificationController;
use NimblePlugins\LeadToCash\REST\NavigationController;
use NimblePlugins\LeadToCash\REST\OnboardingController;
use NimblePlugins\LeadToCash\REST\QuoteController;
use NimblePlugins\LeadToCash\REST\DiagnosticsController;
use NimblePlugins\LeadToCash\REST\ReportController;
use NimblePlugins\LeadToCash\Services\AuditTrail;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\VatRegistryLookup;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\InvoicePdfService;
use NimblePlugins\LeadToCash\Services\InvoiceArchiveService;
use NimblePlugins\LeadToCash\Services\Backup\BackupConnections;
use NimblePlugins\LeadToCash\Services\Backup\Destinations;
use NimblePlugins\LeadToCash\Services\PriceCatalogImportParser;
use NimblePlugins\LeadToCash\Services\QuoteTemplateSettings;
use NimblePlugins\LeadToCash\Integrations\OperationsHealthProvider;
use NimblePlugins\LeadToCash\Integrations\MileageIntegration;
use NimblePlugins\LeadToCash\REST\TermsController;
use NimblePlugins\LeadToCash\REST\BackupController;
use NimblePlugins\LeadToCash\REST\BackupScheduler;
use NimblePlugins\LeadToCash\Services\BackupSettings;
use NimblePlugins\LeadToCash\Services\BackupService;
use NimblePlugins\LeadToCash\Services\TermsAttachment;
use NimblePlugins\LeadToCash\Services\TermsDocument;

final class Plugin {

	public function boot(): void {
		Installer::maybeUpgrade();
		( new AdminAssets() )->register();
		add_action( 'admin_menu', array( new AdminPage(), 'register' ) );

		/*
		 * Det eneste salgsfremstoed i den gratis pakke. Kun paa Lead to Cashs
		 * egne skaerme, kan lukkes, og lukket betyder lukket. Den tier helt,
		 * naar Pro-tillaegget er aktivt.
		 */
		( new ProNotice() )->register();
		add_action( 'admin_menu', array( new UsersPage(), 'register' ) );

		$crypto    = new Crypto();

		( new AppPage() )->register();

		// In-process payment contract for gateways/accounting add-ons. Integrations
		// can enrich the invoice-scoped payment record without touching LTC tables.
		add_action( 'nimble_ltc_record_payment', static function( string $invoicePublicId, array $payload = array() ): void {
			try { ( new PaymentRepository() )->recordForInvoice( $invoicePublicId, $payload ); } catch ( \Throwable ) {}
		}, 10, 2 );

		OperationsHealthProvider::register();
		add_filter( 'cron_schedules', static function(array $s): array { $s['monthly']=array('interval'=>30*DAY_IN_SECONDS,'display'=>'Monthly'); return $s; } );
		add_action(
			BackupScheduler::HOOK,
			static function (): void {
				$backupSettings = new BackupSettings();
				try {
					( new BackupService( $backupSettings, new Destinations( new BackupConnections( new Crypto() ) ) ) )->create( true );
				} catch ( \Throwable $e ) {
					// create() records a failed send itself; this catches anything before it.
					if ( 'ok' === $backupSettings->get()['last_status'] ) {
						$backupSettings->mark( 'error: ' . $e->getMessage() );
					}
				}
			}
		);

		( new CompleteExport( $crypto ) )->register();
		( new PrivacyIntegration( $crypto ) )->register();
		$sessions        = new SessionService();
		$settings        = new CompanySettings();
		$auditRepository = new AuditRepository( $crypto );
		( new AuditTrail( $auditRepository, $sessions, $settings, $crypto ) )->register();

		$events           = new EventRepository( $crypto );
		$responsibilities = new ResponsibilityRepository();
		$contactsProvider = new ContactRepository( $crypto );
		$leadsProvider    = new LeadRepository( $crypto, $contactsProvider, $events, null, $responsibilities );
		( new MileageIntegration( new JobRepository( $crypto, $events, $responsibilities ), $leadsProvider ) )->register();
		$invoices = new InvoiceRepository( $crypto, $events, $settings );
		$pdf      = new InvoicePdfService( $settings );
		( new InvoiceDocumentPage( $sessions, $invoices, $pdf ) )->register();
		( new InvoiceArchivePage( $sessions, new InvoiceArchiveService( $invoices, $pdf ) ) )->register();
		$quotes = new QuoteRepository( $crypto, $events, $settings );
		( new QuoteDocumentPage( $sessions, $quotes, new QuoteDocumentRepository( $quotes ), $pdf ) )->register();
		$termsDocument = new TermsDocument( $settings );
		( new DocumentDownloadPage(
			$sessions,
			new DocumentRepository( $leadsProvider, $contactsProvider ),
			new TermsAttachment( $settings, $termsDocument )
		) )->register();

		add_action( 'rest_api_init', array( $this, 'registerRoutes' ), 10 );

		do_action( 'nimble_ltc_core_ready' );
	}


	public function registerRoutes(): void {
		$crypto           = new Crypto();
		$sessions         = new SessionService();
		$contacts         = new ContactRepository( $crypto );
		$events           = new EventRepository( $crypto );
		$responsibilities = new ResponsibilityRepository();
		$leads            = new LeadRepository( $crypto, $contacts, $events, null, $responsibilities );
		$settings         = new CompanySettings();

		( new HealthController() )->registerRoutes();
		( new AuthController( $sessions ) )->registerRoutes();
		$invoices = new InvoiceRepository( $crypto, $events, $settings );
		$jobs     = new JobRepository( $crypto, $events, $responsibilities );

		( new LeadController( $sessions, $leads, $events ) )->registerRoutes();
		( new CustomerController( $sessions, $contacts, $leads, $events, $invoices, $jobs, $responsibilities ) )->registerRoutes();
		( new VatLookupController( $sessions, new VatRegistryLookup() ) )->registerRoutes();
		( new DocumentController( $sessions, new DocumentRepository( $leads, $contacts ) ) )->registerRoutes();
		$backupSettings = new BackupSettings();
		$backupConnections = new BackupConnections( $crypto );
		$destinations      = new Destinations( $backupConnections );
		( new BackupController( $sessions, $backupSettings, new BackupService( $backupSettings, $destinations ), $backupConnections, $destinations ) )->registerRoutes();
		( new DashboardController( $sessions ) )->registerRoutes();
		( new EmailCheckController( $sessions ) )->registerRoutes();
		( new SettingsController( $sessions, $settings, $responsibilities ) )->registerRoutes();
		( new AccessController( $sessions ) )->registerRoutes();
		( new TermsController( $sessions, new TermsDocument( $settings ) ) )->registerRoutes();
		( new PriceCatalogController( $sessions, new PriceCatalogRepository(), new PriceCatalogImportParser() ) )->registerRoutes();
		( new QuoteTemplateController( $sessions, new QuoteTemplateSettings( $settings ) ) )->registerRoutes();
		( new OnboardingController( $sessions, $settings, $responsibilities ) )->registerRoutes();
		$quotes        = new QuoteRepository( $crypto, $events, $settings );
		$documents     = new QuoteDocumentRepository( $quotes );
		( new InvoiceController( $sessions, $invoices ) )->registerRoutes();
		( new QuoteController( $sessions, $quotes, $documents ) )->registerRoutes();
		( new JobController( $sessions, $jobs ) )->registerRoutes();
		( new CompletedController( $sessions, new CompletedRepository( $crypto ) ) )->registerRoutes();
		( new ReportController( $sessions, new ReportRepository( $crypto ) ) )->registerRoutes();
		( new DiagnosticsController( $sessions, new LeadEconomyDiagnostics( $crypto ) ) )->registerRoutes();
		( new NotificationController( $sessions, new NotificationRepository() ) )->registerRoutes();
		( new NavigationController( $sessions ) )->registerRoutes();
		( new AuditController( $sessions, new AuditRepository( $crypto ) ) )->registerRoutes();
		( new DeletionController( $sessions ) )->registerRoutes();
	}
}
