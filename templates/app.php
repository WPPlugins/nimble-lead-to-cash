<?php
/**
 * Lead to Cash standalone frontend.
 *
 * @var string $apiBase
 * @var string $assetBase
 * @var string $documentBase
 * @var string $manifestUrl
 * @var array<string,string> $appBranding
 * @var array<string,mixed> $economic
 * @var string $uiLocale
 * @var string $uiLocaleChoice
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$nimble_ltc_is_pro      = (bool) apply_filters( 'nimble_ltc_pro_active', false );
$nimble_ltc_config_json = wp_json_encode(
	array(
		'apiBase'      => $apiBase,
		'documentBase' => $documentBase,
		'edition'      => defined( 'NIMBLE_LTC_PRO_VERSION' ) ? 'pro' : 'free',
		'branding'     => $appBranding,
		// No session: the app paints its sign-in screen and asks the server for
		// nothing until it has one.
		'locked'       => ! empty( $locked ),
		'economic'     => $economic,
		'paymentQr'    => $paymentQr,
		'uiLocale'     => $uiLocale,
		'uiLocaleChoice' => $uiLocaleChoice,
		/*
		 * Om et tillæg er installeret, og intet andet. Ikke en licenstilstand:
		 * dette plugin har ingen, og der er ikke noget her, der kan slå noget
		 * fra. Et tillæg, der vil vise sin egen besked, gør det i sin egen
		 * skabelon - den er alligevel dens.
		 */
		'addon'        => array(
			'proActive' => $nimble_ltc_is_pro,
		),
	),
	JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
$nimble_ltc_primary_color = sanitize_hex_color( (string) ( $appBranding['primaryColor'] ?? '' ) ) ?: '#14243a';
$nimble_ltc_accent_color  = sanitize_hex_color( (string) ( $appBranding['accentColor'] ?? '' ) ) ?: '#d99b45';
$nimble_ltc_is_danish     = ( $uiLocale ?? 'en_US' ) === 'da_DK';
$nimble_ltc_asset_version = NIMBLE_LTC_VERSION . ( defined( 'NIMBLE_LTC_PRO_VERSION' ) ? '-' . NIMBLE_LTC_PRO_VERSION : '' );
?>
<!doctype html>
<html data-ltc-theme="dark" lang="<?php echo esc_attr( str_starts_with( (string) ( $uiLocale ?? 'en_US' ), 'da' ) ? 'da' : 'en' ); ?>">
<head>
	<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
	<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
	<meta name="robots" content="noindex,nofollow">
	<meta name="theme-color" content="<?php echo esc_attr( $nimble_ltc_primary_color ); ?>">
	<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $assetBase . 'icon.svg?ver=' . rawurlencode( $nimble_ltc_asset_version ) ); ?>">
	<title>Lead to Cash by NimblePlugins</title>
	<?php // Standalone noindex app document outside the active theme lifecycle. ?>
	<?php
	// The app is a standalone document, so its assets are registered with WordPress and printed here rather than through wp_head().
	// Slås hjælpen fra, hentes den slet ikke - hverken stilark eller kode. En
	// skjult knap er stadig et hentet stilark og et script, der kører.
	$nimble_ltc_faq = ! (bool) get_option( 'nimble_ltc_hide_faq', false );
	wp_register_style( 'nimble-ltc-app', $assetBase . 'styles.css', array(), $nimble_ltc_asset_version );
	if ( $nimble_ltc_faq ) {
		wp_register_style( 'nimble-ltc-faq', $assetBase . 'faq.css', array( 'nimble-ltc-app' ), $nimble_ltc_asset_version );
	}
	wp_print_styles( $nimble_ltc_faq ? array( 'nimble-ltc-app', 'nimble-ltc-faq' ) : array( 'nimble-ltc-app' ) );
	?>
</head>
<body style="--brand:<?php echo esc_attr( $nimble_ltc_primary_color ); ?>;--accent:<?php echo esc_attr( $nimble_ltc_accent_color ); ?>">
	<svg class="svg-sprite" aria-hidden="true">
	<symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></symbol>
	<symbol id="i-home" viewBox="0 0 24 24"><path d="M3 10.8 12 3l9 7.8v9.7a.5.5 0 0 1-.5.5H15v-7H9v7H3.5a.5.5 0 0 1-.5-.5z"/></symbol>
	<symbol id="i-leads" viewBox="0 0 24 24"><path d="M4 5h16v14H4zM7 9h10M7 13h7"/></symbol>
	<symbol id="i-customers" viewBox="0 0 24 24"><path d="M8.5 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM2.5 20a6 6 0 0 1 12 0M17 10a3 3 0 1 0 0-6M16 14a5 5 0 0 1 5.5 5"/></symbol>
	<symbol id="i-jobs" viewBox="0 0 24 24"><path d="M4 7h16v13H4zM9 7V4h6v3M4 12h16M10 12v2h4v-2"/></symbol>
	<symbol id="i-quotes" viewBox="0 0 24 24"><path d="M6 3h9l4 4v14H6zM15 3v5h4M9 12h6M9 16h6"/></symbol>
	<symbol id="i-invoices" viewBox="0 0 24 24"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6M9 16h4"/></symbol>
	<symbol id="i-done" viewBox="0 0 24 24"><path d="M4 12.5 9 17l11-11"/></symbol>
	<symbol id="i-review" viewBox="0 0 24 24"><path d="m12 3 2.7 5.5 6.1.9-4.4 4.3 1 6.1-5.4-2.9-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/></symbol>
	<symbol id="i-report" viewBox="0 0 24 24"><path d="M5 20V10M12 20V4M19 20v-7"/></symbol>
	<symbol id="i-calendar" viewBox="0 0 24 24"><path d="M5 4h14a2 2 0 0 1 2 2v14H3V6a2 2 0 0 1 2-2ZM7 2v4M17 2v4M3 9h18"/></symbol>
	<symbol id="i-accounting" viewBox="0 0 24 24"><path d="M4 6h16v14H4zM7 3h10v3M8 10h8M8 14h3M14 14h2M8 17h3M14 17h2"/></symbol>
	<symbol id="i-log" viewBox="0 0 24 24"><path d="M5 3h14v18H5zM8 8h8M8 12h8M8 16h5"/></symbol>
	<symbol id="i-bell" viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9ZM10 21h4"/></symbol>
	<symbol id="i-moon" viewBox="0 0 24 24"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5 8.6 8.6 0 1 0 20.5 14.2Z"/></symbol>
	<symbol id="i-sun" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></symbol>
	<symbol id="i-settings" viewBox="0 0 24 24"><path d="M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-2.8 2.8-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V21h-4v-.1a1.7 1.7 0 0 0-1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1L4.2 17l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.5-1H3v-4h.1a1.7 1.7 0 0 0 1.5-1 1.7 1.7 0 0 0-.3-1.9L4.2 7 7 4.2l.1.1a1.7 1.7 0 0 0 1.9.3 1.7 1.7 0 0 0 1-1.5V3h4v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1L19.8 7l-.1.1a1.7 1.7 0 0 0-.3 1.9 1.7 1.7 0 0 0 1.5 1h.1v4h-.1a1.7 1.7 0 0 0-1.5 1Z"/></symbol>
	<symbol id="i-menu" viewBox="0 0 24 24"><path d="M4 7h16M4 12h16M4 17h16"/></symbol>
	<symbol id="i-close" viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></symbol>
	</svg>

	<main id="app">
	<section id="boot-view" class="card auth-card boot-card" aria-live="polite">
		<div class="login-mark"><img src="<?php echo esc_url( $assetBase . 'icon.svg?ver=' . rawurlencode( $nimble_ltc_asset_version ) ); ?>" alt="Lead to Cash by NimblePlugins"></div>
		<div class="boot-product">Lead to Cash</div>
		<div class="brand">by <strong>NimblePlugins</strong></div>
		<p class="muted">Loading Lead to Cash…</p>
	</section>

	<section id="login-view" class="card auth-card" hidden>
		<div class="login-mark"><img src="<?php echo esc_url( $assetBase . 'icon.svg?ver=' . rawurlencode( $nimble_ltc_asset_version ) ); ?>" alt="Lead to Cash by NimblePlugins"></div>
		<div class="brand">by <strong>NimblePlugins</strong></div>
		<h1>Lead to Cash</h1>
		<p class="muted">Your private workflow for enquiries, customers, quotes, jobs and invoices.</p>
		<form id="login-form">
		<label>Username<input name="username" autocomplete="username" required></label>
		<label>Password<input name="password" type="password" autocomplete="current-password" required></label>
		<label id="login-otp-field" hidden>Two-factor code<input name="otp" inputmode="numeric" autocomplete="one-time-code" placeholder="123456"><span class="muted small">From your authenticator app, or a recovery code.</span></label>
		<?php
		/*
		 * Only offered when Nimble Security is installed AND the site has
		 * turned remembered devices on. Without the filter answering true the
		 * choice would be a checkbox that quietly does nothing.
		 */
		if ( (bool) apply_filters( 'nimble_security_trusted_devices_available', false ) ) :
			?>
			<label id="login-remember-device-field" class="checkbox-row" hidden><input type="checkbox" name="remember_device" value="1"><span>Remember this device<span class="muted small">Skips the code next time on this device. The password is still required.</span></span></label>
		<?php endif; ?>
		<button type="submit">Sign in</button>
		<p id="login-error" class="error" hidden></p>
		</form>
	</section>

	<section id="dashboard-view" class="app-frame" hidden>
		<div id="sidebar-backdrop" class="sidebar-backdrop" hidden></div>
		<aside id="app-sidebar" class="app-sidebar" aria-label="Main menu">
		<div class="sidebar-head">
			<div class="sidebar-logo"><img src="<?php echo esc_url( $assetBase . 'icon.svg?ver=' . rawurlencode( $nimble_ltc_asset_version ) ); ?>" alt="" aria-hidden="true"></div>
			<div><div class="sidebar-brand">by <strong>NimblePlugins</strong></div><div class="sidebar-product">Lead to Cash</div></div>
			<button type="button" id="close-sidebar" class="sidebar-close" aria-label="Close menu"><svg><use href="#i-close"></use></svg></button>
		</div>
		<button type="button" id="global-search-trigger" class="sidebar-search-trigger" aria-haspopup="dialog" aria-controls="global-search-dialog"><svg><use href="#i-search"></use></svg><span>Search</span></button>
		<nav class="sidebar-nav">
			<button type="button" class="nav-item is-active" data-view="home" data-label="Overview"><svg><use href="#i-home"></use></svg><span>Overview</span></button>
			<button type="button" class="nav-item" data-view="leads" data-label="Enquiries"><svg><use href="#i-leads"></use></svg><span>Enquiries</span><span id="lead-nav-count" class="nav-count" title="New enquiries" aria-label="New enquiries" hidden></span></button>
			<button type="button" class="nav-item" data-view="quotes" data-label="Quote"><svg><use href="#i-quotes"></use></svg><span>Quote</span></button>
			<button type="button" class="nav-item" data-view="customers" data-label="Customers"><svg><use href="#i-customers"></use></svg><span>Customers</span><span id="customer-nav-count" class="nav-count" title="New customers from won enquiries" aria-label="New customers from won enquiries" hidden></span></button>
			<button type="button" class="nav-item" data-view="jobs" data-label="Jobs"><svg><use href="#i-jobs"></use></svg><span>Jobs</span><span id="job-nav-count" class="nav-count" title="Jobs past their deadline" aria-label="Jobs past their deadline" hidden></span></button>
			<button type="button" class="nav-item" data-view="invoices" data-label="Invoices"><svg><use href="#i-invoices"></use></svg><span>Invoices</span><span id="invoice-nav-count" class="nav-count" title="Invoices due" aria-label="Invoices due" hidden></span></button>
			<button type="button" class="nav-item" data-view="completed" data-label="Completed"><svg><use href="#i-done"></use></svg><span>Completed</span><span id="completed-nav-count" class="nav-count" title="Newly completed jobs" aria-label="Newly completed jobs" hidden></span></button>
			<button type="button" class="nav-item" data-view="reports" data-label="Reports"><svg><use href="#i-report"></use></svg><span>Reports</span></button>
		</nav>
		<div class="sidebar-bottom">
			<button type="button" id="audit-nav-item" class="nav-item" data-view="audit" data-label="Log" hidden><svg><use href="#i-log"></use></svg><span>Log</span></button>
			<button type="button" class="nav-item" data-view="settings" data-label="Settings"><svg><use href="#i-settings"></use></svg><span>Settings</span></button>
			<div class="sidebar-user"><div class="user-avatar">L</div><div><strong id="current-user"></strong><span id="current-user-role"></span></div><button id="logout" type="button" class="text-button">Sign out</button></div>
		</div>
		</aside>

		<section class="app-workspace">
		<div class="notification-tools">
			<button type="button" id="theme-toggle" class="theme-toggle-button" aria-label="Switch to light mode" aria-pressed="true" title="Switch to light mode"><svg class="theme-icon theme-icon-moon"><use href="#i-moon"></use></svg><svg class="theme-icon theme-icon-sun"><use href="#i-sun"></use></svg></button>
			<button type="button" id="notification-button" class="notification-button" aria-label="Notifications" aria-expanded="false"><svg><use href="#i-bell"></use></svg><span id="notification-count" hidden>0</span></button>
			<section id="notification-panel" class="notification-panel card" hidden><header><div><strong>Notifications</strong><span id="notification-summary" class="muted small"></span></div><span class="notification-header-actions"><button type="button" id="notification-read-all" class="text-button">Mark all as read</button><button type="button" id="notification-clear-all" class="text-button">Clear all</button></span></header><div id="notification-list"></div><div id="notification-empty" class="empty">No events need your attention.</div></section>
		</div>
		<header class="mobile-topbar">
			<button type="button" id="open-sidebar" class="mobile-menu-button" aria-label="Open menu"><svg><use href="#i-menu"></use></svg></button>
			<strong id="mobile-view-title">Overview</strong>
			<span class="mobile-logo"><img src="<?php echo esc_url( $assetBase . 'icon.svg?ver=' . rawurlencode( $nimble_ltc_asset_version ) ); ?>" alt="" aria-hidden="true"></span>
		</header>

		<div class="app-content">
			<section id="home-view" class="app-view">
			<div class="page-header"><div><h1>Overview</h1><p class="muted">Your complete pipeline from new enquiry to paid invoice.</p></div><div class="page-actions">
			<?php
			if ( $nimble_ltc_is_pro ) :
				?>
				<button type="button" id="toggle-kpi-order" class="secondary">Customize KPIs</button>
				<?php
else :
	?>
				<button type="button" id="toggle-kpi-order" hidden></button><?php endif; ?><button type="button" class="quick-new-lead">New enquiry</button></div></div>
			<p id="kpi-order-help" class="kpi-order-help muted small" hidden>Drag the cards into the desired order. The order is saved only for your user.</p>
			<section id="dashboard-kpis" class="kpi-grid" aria-label="Key figures"></section>
			<div class="dashboard-grid">
				<section class="card dashboard-card"><div class="card-heading"><div><h2>Sales pipeline</h2><p class="muted small">Current enquiries by status.</p></div><button type="button" class="text-link" data-jump-view="leads">View all</button></div><div id="pipeline-stages" class="pipeline-list"></div></section>
				<section class="card dashboard-card"><div class="card-heading"><div><h2>Needs attention</h2><p class="muted small">Follow-ups and invoices with deadlines.</p></div></div><div id="dashboard-attention" class="attention-list"></div></section>
			</div>
			<div class="dashboard-grid dashboard-grid-wide">
				<section class="card table-card dashboard-table"><div class="card-heading"><div><h2>Latest enquiries</h2><p class="muted small">The five most recently created.</p></div><button type="button" class="text-link" data-jump-view="leads">View all</button></div><table><thead><tr><th>Customer</th><th>Job</th><th>Status</th></tr></thead><tbody id="recent-lead-rows"></tbody></table><div id="recent-leads-empty" class="empty" hidden>No enquiries yet.</div></section>
				<section class="card table-card dashboard-table"><div class="card-heading"><div><h2>Upcoming invoice due dates</h2><p class="muted small">Unpaid invoices sorted by due date.</p></div><button type="button" class="text-link" data-jump-view="invoices">View all</button></div><table><thead><tr><th>Customer</th><th>Due</th><th class="num">Amount</th></tr></thead><tbody id="due-invoice-rows"></tbody></table><div id="due-invoices-empty" class="empty" hidden>No upcoming invoice due dates.</div></section>
			</div>
			</section>

			<section id="leads-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Enquiries</h1><p class="muted">Current Website enquiries and Manually created leads.</p></div><button id="new-lead">New enquiry</button></div>
			<section class="stats" id="stats"></section>
			<section class="card list-toolbar" aria-label="Filter enquiries">
				<label>Search<input id="lead-search" type="search" placeholder="Customer, job, address or contact details"></label>
				<label>Status<select id="lead-status-filter"><option value="active">Active</option><option value="all">All</option><option value="new">New</option><option value="contacted">Contacted</option><option value="awaiting_customer">Awaiting customer</option><option value="followup">Follow-up</option><option value="meeting">Meeting</option><option value="phone">Phone</option><option value="email">Email</option><option value="other_action">Other action</option><option value="inspection_scheduled">Inspection scheduled</option><option value="quote_drafting">Quote drafting</option><option value="quote_sent">Quote sent</option><option value="won">Won</option><option value="lost">Lost</option><option value="not_relevant">Not relevant</option><option value="archived">Archived</option></select></label>
				<label>Source<select id="lead-source-filter"><option value="all">All sources</option><option value="contact_form">Contact form</option><option value="other_form">Other form</option><option value="manual">Manual</option><option value="phone">Phone</option><option value="website">Website</option><option value="meta">Meta</option><option value="google">Google</option><option value="bing">Bing</option><option value="other_search">Other search engine</option><option value="referral">Referral</option><option value="direct">Direct visit</option><option value="no_consent">Tracking declined</option></select></label>
				<div class="toolbar-result"><strong id="lead-result-count">0</strong><span class="muted small">enquiries shown</span></div>
			</section>
			<section class="card table-card"><table class="lead-table"><thead><tr><th>Received</th><th>Source</th><th>Enquiry</th><th>Customer</th><th>Address</th><th>Status</th><th>Responsible</th><th>Next action</th></tr></thead><tbody id="lead-rows"></tbody></table><div id="empty-state" class="empty" hidden>No enquiries match the filters.</div></section>
			</section>

			<section id="quotes-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Quote</h1><p class="muted">Create, send and track quotes from draft to customer decision.</p></div><button type="button" id="new-quote">New quote</button></div>
			<section class="stats" id="quote-stats"></section>
			<section class="card list-toolbar"><label>Search<input id="quote-search" type="search" placeholder="Quote number, customer or title"></label><label>Status<select id="quote-status-filter"><option value="all">All</option><option value="draft">Draft</option><option value="sent">Sent</option><option value="won">Won</option><option value="lost">Lost</option><option value="expired">Expired</option><option value="cancelled">Cancelled</option></select></label></section>
			<section class="card table-card"><table><thead><tr><th>Quote</th><th>Customer</th><th>Status</th><th>Created</th><th>Valid until</th><th>Owner</th><th class="num">Total</th></tr></thead><tbody id="quote-rows"></tbody></table><div id="quote-empty" class="empty" hidden>No quotes match the filters.</div></section>
			</section>

			<section id="customers-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Customers</h1><p class="muted">A contact becomes a customer when an enquiry is won. The full history is collected on one customer record.</p></div><div><button type="button" id="new-customer">New customer</button></div></div>
			<section class="stats customer-stats" id="customer-stats"></section>
			<section class="card list-toolbar customer-toolbar" aria-label="Search customer directory"><label class="toolbar-search-wide">Search customer directory<input id="customer-search" type="search" placeholder="Name, email, Phone or address"></label><label>Status<select id="customer-engagement-filter"><option value="active">Active</option><option value="completed">Completed</option><option value="all">All</option></select></label><div class="toolbar-result"><strong id="customer-result-count">0</strong><span class="muted small">customers</span></div></section>
			<section class="card table-card"><table class="customer-table"><thead><tr><th data-sort="name">Customer</th><th data-sort="address">Address</th><th data-sort="status">Status</th><th title="Enquiries linked to this customer">Enquiries</th><th>Invoices</th><th class="num" title="Invoiced excluding VAT, credit notes deducted">Invoiced net</th><th class="num" title="Value entered on jobs that have not been invoiced. A budget, not an agreed price.">Estimated not invoiced</th><th class="num" title="<?php echo $nimble_ltc_is_danish ? 'Faktureret plus det, der ligger og venter. Totallinjen nederst f&oslash;lger ikke filteret.' : 'Invoiced plus what is waiting. The total row below does not follow the filter.'; ?>"><?php echo $nimble_ltc_is_danish ? 'I alt' : 'Total'; ?></th><th data-sort="outstanding" class="num">Outstanding</th><th data-sort="last_activity">Latest activity</th></tr></thead><tbody id="customer-rows"></tbody><tfoot><tr id="customer-totals" class="customer-totals-row"></tr></tfoot></table><div id="customer-empty-state" class="empty" hidden>No customers yet. A won enquiry appears here automatically.</div></section>
			</section>
			<section id="jobs-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Jobs</h1><p class="muted">Plan owners, deadlines, time and progress for customer deliveries.</p></div><button type="button" id="new-job">New job</button></div>
			<section class="stats" id="job-stats"></section>
			<section class="card list-toolbar"><label class="toolbar-search-wide">Search<input id="job-search" type="search" placeholder="Job number, customer or title"></label><label>Status<select id="job-status-filter"><option value="active">Active</option><option value="all">All</option><option value="planned">Planned</option><option value="in_progress">In progress</option><option value="waiting">Waiting</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label><label>Responsible<select id="job-user-filter"><option value="all">All</option></select></label></section>
			<section class="card table-card"><table><thead><tr><th>Job</th><th>Customer</th><th>Status</th><th>Priority</th><th>Responsible</th><th>Deadline</th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Økonomi (ekskl. moms)' : 'Economy (excl. VAT)'; ?></th><th title="Logged time / estimated time">Time <span class="column-help" aria-hidden="true">?</span><span class="screen-reader-text">Logged time divided by estimated time</span></th></tr></thead><tbody id="job-rows"></tbody></table><div id="job-empty" class="empty" hidden>No jobs match the filters.</div></section>
			</section>

			<section id="invoices-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Invoices</h1><p class="muted">Track each invoice from draft to finalised, sent and paid.</p></div><div class="page-header-actions"><label class="archive-year-inline"><span><?php echo $nimble_ltc_is_danish ? 'Arkivår' : 'Archive year'; ?></span><select id="invoice-archive-year" aria-label="<?php echo $nimble_ltc_is_danish ? 'Arkivår' : 'Archive year'; ?>"></select></label><button type="button" id="download-invoice-archive" class="secondary"><?php echo $nimble_ltc_is_danish ? 'Download ZIP' : 'Download ZIP'; ?></button><button type="button" id="new-invoice">New invoice</button></div></div>
			<section class="stats invoice-stats" id="invoice-stats"></section>
			<section class="card list-toolbar invoice-list-toolbar"><label>Status<select id="invoice-status-filter"><option value="active"><?php echo $nimble_ltc_is_danish ? 'Aktive' : 'Active'; ?></option><option value="draft"><?php echo $nimble_ltc_is_danish ? 'Kladder' : 'Drafts'; ?></option><option value="finalized"><?php echo $nimble_ltc_is_danish ? 'Færdiggjort' : 'Finalised'; ?></option><option value="sent"><?php echo $nimble_ltc_is_danish ? 'Sendt' : 'Sent'; ?></option><option value="overdue"><?php echo $nimble_ltc_is_danish ? 'Over forfald' : 'Overdue'; ?></option><option value="paid"><?php echo $nimble_ltc_is_danish ? 'Betalt' : 'Paid'; ?></option><option value="credit_notes"><?php echo $nimble_ltc_is_danish ? 'Kreditnotaer' : 'Credit notes'; ?></option><option value="credited"><?php echo $nimble_ltc_is_danish ? 'Krediterede' : 'Credited'; ?></option><option value="reminders"><?php echo $nimble_ltc_is_danish ? 'Påmindelser' : 'Reminders'; ?></option></select></label></section>
			<section class="card table-card"><table class="invoice-list-table"><thead><tr><th>Customer</th><th>Invoice no.</th><th>Reference</th><th>Status</th><th>Due</th><th class="num">Total</th></tr></thead><tbody id="invoice-rows"></tbody></table><div id="invoice-empty-state" class="empty" hidden>No invoices yet. Select “New invoice” to create a draft.</div></section>
			</section>

			<section id="completed-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Completed</h1><p class="muted">Completed jobs, with the newest completion first.</p></div></div>
			<section class="stats" id="completed-stats"></section>
			<section class="card list-toolbar completed-toolbar completed-jobs-toolbar" aria-label="Filter completed jobs">
				<label class="toolbar-search-wide">Search<input id="completed-search" type="search" placeholder="Job number, title or customer"></label>
				<label>From date<input id="completed-from" type="date"></label><label>To date<input id="completed-to" type="date"></label>
				<div class="toolbar-result"><strong id="completed-result-count">0</strong><span class="muted small">completed jobs</span></div>
			</section>
			<section class="card table-card"><table class="completed-table"><thead><tr><th>Completed</th><th>Job</th><th>Customer</th><th>Status</th><th class="num">Invoices</th></tr></thead><tbody id="completed-rows"></tbody></table><div id="completed-empty" class="empty" hidden>No completed jobs match the filters.</div></section>
			</section>
		  
			<section id="reports-view" class="app-view" hidden>
			<div class="page-header"><div><h1><?php echo $nimble_ltc_is_danish ? 'Rapporter' : 'Reports'; ?></h1><p class="muted"><?php echo $nimble_ltc_is_danish ? 'Henvendelser, tilbud, fakturaer, betalinger og betalingsadfærd baseret på data i Lead to Cash.' : 'Revenue, conversion, pipeline and payment time based on Lead to Cash data.'; ?></p></div><button type="button" id="export-report" class="secondary"><?php echo $nimble_ltc_is_danish ? 'Eksportér CSV' : 'Export CSV'; ?></button></div>
			<section class="card report-toolbar"><label><?php echo $nimble_ltc_is_danish ? 'Fra dato' : 'From date'; ?><input id="report-from" type="date"></label><label><?php echo $nimble_ltc_is_danish ? 'Til dato' : 'To date'; ?><input id="report-to" type="date"></label><button type="button" id="refresh-report"><?php echo $nimble_ltc_is_danish ? 'Opdatér' : 'Update'; ?></button></section>
			<p id="report-error" class="error" hidden></p><section class="stats report-kpis" id="report-kpis"></section>
			<div class="report-grid"><section class="card report-card report-insight-card" data-report-section="enquiry-rate"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Henvendelser' : 'Enquiries'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Regnet som en rate over perioden frem til i dag, så måneder uden henvendelser tæller med - men ikke måneder, der ikke er sket endnu.' : 'Calculated as a rate across the period up to today, so months without enquiries count too - but not months that have not happened yet.'; ?></p></div></div><div id="report-enquiry-rate" class="report-mini-kpis"></div><p id="report-enquiry-note" class="muted small report-note" hidden></p><p class="report-legend"><span><i class="bar-won"></i><?php echo $nimble_ltc_is_danish ? 'Vundet' : 'Won'; ?></span><span><i class="bar-lost"></i><?php echo $nimble_ltc_is_danish ? 'Tabt' : 'Lost'; ?></span><span><i></i><?php echo $nimble_ltc_is_danish ? 'Åben' : 'Open'; ?></span></p><div id="report-enquiry-months" class="report-bars"></div><div class="report-subsection" id="report-weeks-section"><h3><?php echo $nimble_ltc_is_danish ? 'Uge for uge' : 'Week by week'; ?></h3><div id="report-weeks" class="report-bars"></div><button type="button" id="report-weeks-toggle" class="text-button" aria-expanded="false" hidden></button></div></section><section class="card report-card report-insight-card" data-report-section="won-value"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Værdi pr. vundet henvendelse' : 'Value per won enquiry'; ?></h2></div></div><div id="report-won-value" class="report-mini-kpis"></div><div class="report-subsection"><h3><?php echo $nimble_ltc_is_danish ? 'Henvendelser fordelt på kilde' : 'Enquiries by source'; ?></h3><p class="report-legend"><span><i class="bar-won"></i><?php echo $nimble_ltc_is_danish ? 'Vundet' : 'Won'; ?></span><span><i class="bar-lost"></i><?php echo $nimble_ltc_is_danish ? 'Tabt' : 'Lost'; ?></span><span><i></i><?php echo $nimble_ltc_is_danish ? 'Åben' : 'Open'; ?></span></p><div id="report-sources" class="report-bars"></div></div></section></div>
            <div class="report-grid report-payment-grid"><section class="card report-card" data-report-section="payments"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Betalinger' : 'Payments'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Registrerede betalinger, betalingsmåde, hvor betalingen er registreret, gebyrer og betalingstid i den valgte periode.' : 'Payment method, integration source and recorded fees for payments in the period.'; ?></p></div></div><div id="report-payment-summary" class="report-mini-kpis"></div><div class="report-table-wrap"><table><thead><tr><th><?php echo $nimble_ltc_is_danish ? 'Betalingsmåde / registreret via' : 'Method / source'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Antal betalinger' : 'Count'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Betalt ekskl. moms' : 'Paid excl. VAT'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Registreret gebyr' : 'Fee'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Gns. betalingstid' : 'Payment time'; ?></th></tr></thead><tbody id="report-payment-methods"></tbody></table></div></section><section class="card report-card" data-report-section="payment-terms"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Betalingsbetingelser' : 'Payment terms'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Betalingsfristen på fakturaer færdiggjort i perioden — med fordeling, mest anvendte betalingsfrist og gennemsnitlig betalingsfrist.' : 'Terms on invoices finalised in the period, including the most used term and average number of days.'; ?></p></div></div><div id="report-payment-terms-summary" class="report-mini-kpis"></div><div id="report-payment-terms" class="report-bars"></div></section></div>
			
			<div class="report-grid"><section class="card report-card report-insight-card" data-report-section="over-time"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Udvikling' : 'Over time'; ?></h2></div></div><div id="report-over-time" class="report-mini-kpis"></div><div class="report-subsection"><h3><?php echo $nimble_ltc_is_danish ? 'Henvendelser pr. måned' : 'Enquiries per month'; ?></h3><div id="report-chart-enquiries" class="report-chart"></div><h3><?php echo $nimble_ltc_is_danish ? 'Omsætning pr. måned' : 'Revenue per month'; ?></h3><div id="report-chart-revenue" class="report-chart"></div></div></section><section class="card report-card" data-report-section="payment-days"><div class="report-subsection"><h3><?php echo $nimble_ltc_is_danish ? 'Vundet pr. måned' : 'Won per month'; ?></h3><div id="report-chart-won" class="report-chart"></div><h3><?php echo $nimble_ltc_is_danish ? 'Betalingstid pr. måned' : 'Time to pay, by month'; ?></h3><div id="report-payment-days" class="report-chart"></div></div></section></div>
			<div class="report-grid report-grid--wide"><section class="card table-card report-card" data-report-section="channel-value"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Hvad kanalerne er værd' : 'What the channels are worth'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Søjlerne ovenfor siger hvor mange. Her står hvad de blev til: omsætning ekskl. moms på de henvendelser, der blev vundet i perioden, og hvor lang tid der gik fra henvendelsen kom ind, til den var vundet. Sorteret efter omsætning.' : 'The bars above say how many. This says what they became: revenue excluding VAT on the enquiries won in the period, and how long it took from the enquiry arriving to it being won. Sorted by revenue.'; ?></p></div></div><table><thead><tr><th><?php echo $nimble_ltc_is_danish ? 'Kanal' : 'Channel'; ?></th><th><?php echo $nimble_ltc_is_danish ? 'Vundet' : 'Won'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Vinderate' : 'Win rate'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Omsætning' : 'Revenue'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Gns. pr. vundet' : 'Average per win'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Salgstid' : 'Time to win'; ?></th></tr></thead><tbody id="report-channel-value"></tbody></table><p id="report-channel-value-note" class="muted small report-note" hidden></p></section></div>
			<div class="report-grid report-grid--trio"><section class="card report-card" data-report-section="months"><h2><?php echo $nimble_ltc_is_danish ? 'Faktureret og betalt pr. måned (ekskl. moms)' : 'Invoiced and paid (excl. VAT)'; ?></h2><div id="report-months" class="report-bars"></div></section><section class="card report-card report-insight-card" data-report-section="response"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Svartid' : 'Response time'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Hvor længe en ny henvendelse lå, før nogen rørte den - en status, en handling, en rettelse. Målt på det, der kom ind i perioden.' : 'How long a new enquiry sat before somebody touched it - a status, an action, an edit. Measured on what came in during the period.'; ?></p></div></div><div id="report-response" class="report-mini-kpis"></div><p id="report-response-note" class="muted small report-note" hidden></p></section><section class="card report-card report-insight-card" data-report-section="repeat"><div class="card-heading"><div><h2><?php echo $nimble_ltc_is_danish ? 'Kunder der kommer igen' : 'Customers who come back'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Hvor meget af det vundne der kommer fra en kunde, der har købt før - også hvis det var sidste år.' : 'How much of what was won comes from a customer who has bought before - including last year.'; ?></p></div></div><div id="report-repeat" class="report-mini-kpis"></div><p id="report-repeat-note" class="muted small report-note" hidden></p></section></div>
			<div class="report-grid"><section class="card table-card report-card" data-report-section="quotes"><h2><?php echo $nimble_ltc_is_danish ? 'Tilbud' : 'Quote'; ?></h2><table><thead><tr><th>Status</th><th><?php echo $nimble_ltc_is_danish ? 'Antal' : 'Quantity'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Værdi (ekskl. moms)' : 'Value (excl. VAT)'; ?></th></tr></thead><tbody id="report-quotes"></tbody></table></section><section class="card table-card report-card" data-report-section="invoices"><h2><?php echo $nimble_ltc_is_danish ? 'Fakturaer' : 'Invoices'; ?></h2><table><thead><tr><th>Status</th><th><?php echo $nimble_ltc_is_danish ? 'Antal' : 'Quantity'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Værdi (ekskl. moms)' : 'Value (excl. VAT)'; ?></th></tr></thead><tbody id="report-invoices"></tbody></table></section><section class="card table-card report-card" data-report-section="granted-jobs" hidden><h2><?php echo $nimble_ltc_is_danish ? 'Mine opgaver med registreret tid' : 'My jobs with logged time'; ?></h2><table><thead><tr><th><?php echo $nimble_ltc_is_danish ? 'Opgave' : 'Job'; ?></th><th>Status</th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Registreret tid' : 'Logged time'; ?></th><th class="num"><?php echo $nimble_ltc_is_danish ? 'Værdi (ekskl. moms)' : 'Value (excl. VAT)'; ?></th></tr></thead><tbody id="report-granted-jobs"></tbody></table></section></div>
			</section>

		  

			<section id="audit-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Audit log</h1><p class="muted">Read-only audit log of changes and important actions in Lead to Cash.</p></div><button type="button" id="audit-refresh" class="secondary">Update</button></div>
			<section class="card list-toolbar audit-toolbar" aria-label="Filter audit log">
				<label>User<select id="audit-user"><option value="">All users</option></select></label>
				<label>Area<select id="audit-entity"><option value="">All areas</option><option value="lead">Enquiries</option><option value="customer">Customers</option><option value="quote">Quote</option><option value="job">Jobs</option><option value="invoice">Invoices</option><option value="calendar">Calendar</option><option value="review">Reviews</option><option value="accounting">Accounting</option><option value="settings">Settings</option></select></label>
				<label>Action<select id="audit-action"><option value="">All actions</option></select></label>
				<label>Result<select id="audit-result"><option value="">All</option><option value="success">Completed</option><option value="failed">Failed</option></select></label>
				<label>From<input id="audit-from" type="date"></label>
				<label>To<input id="audit-to" type="date"></label>
			</section>
			<section class="card table-card audit-card"><table class="audit-table"><thead><tr><th>Time</th><th>User</th><th>Area</th><th>Action</th><th>Affected item</th><th>Changed fields</th><th>Result</th></tr></thead><tbody id="audit-rows"></tbody></table><div id="audit-empty" class="empty" hidden>No audit entries match the filters.</div></section>
			<div class="audit-pagination"><button type="button" id="audit-prev" class="secondary compact">Previous</button><span id="audit-page-info" class="muted small"></span><button type="button" id="audit-next" class="secondary compact">Next</button></div>
			<p id="audit-error" class="error" hidden></p>
			</section>

			<section id="settings-view" class="app-view" hidden>
			<div class="page-header"><div><h1>Settings</h1><p class="muted"><?php echo $nimble_ltc_is_danish ? 'Virksomhed, dokumenter, integrationer og systemindstillinger.' : 'Company, documents, integrations and system settings.'; ?></p></div></div>
			<nav class="settings-section-nav" aria-label="<?php echo $nimble_ltc_is_danish ? 'Indstillingssektioner' : 'Settings sections'; ?>"><button type="button" class="active" data-settings-target="general"><?php echo $nimble_ltc_is_danish ? 'Generelt' : 'General'; ?></button><button type="button" data-settings-target="documents"><?php echo $nimble_ltc_is_danish ? 'Dokumenter og fakturaer' : 'Documents &amp; invoices'; ?></button><button type="button" data-settings-target="backup"><?php echo $nimble_ltc_is_danish ? 'Backup &amp; gendan' : 'Backup &amp; restore'; ?></button><button type="button" data-settings-target="system">System</button><button type="button" data-settings-target="access" hidden><?php echo $nimble_ltc_is_danish ? 'Brugere og adgang' : 'Users &amp; access'; ?></button></nav>
			<section class="card settings-card personal-locale-card" data-settings-panel="general" aria-labelledby="personal-locale-heading">
				<div class="settings-heading"><div><span class="settings-kicker"><?php echo $nimble_ltc_is_danish ? 'Dig' : 'You'; ?></span><h2 id="personal-locale-heading"><?php echo $nimble_ltc_is_danish ? 'Dit sprog' : 'Your language'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Vælg sproget for din egen visning af appen. Det gælder kun for dig og påvirker ikke andre brugere eller de dokumenter, kunderne modtager.' : 'Choose the language for your own view of the app. This applies only to you and does not affect other users or the documents your customers receive.'; ?></p></div></div>
				<div class="grid personal-locale-controls">
					<label><?php echo $nimble_ltc_is_danish ? 'Sprog' : 'Language'; ?>
						<select id="personal-locale">
							<option value="auto" <?php selected( $uiLocaleChoice, 'auto' ); ?>><?php echo $nimble_ltc_is_danish ? 'Automatisk (arbejdsområdets sprog)' : 'Automatic (workspace language)'; ?></option>
							<option value="en_US" <?php selected( $uiLocaleChoice, 'en_US' ); ?>>English</option>
							<option value="da_DK" <?php selected( $uiLocaleChoice, 'da_DK' ); ?>>Dansk</option>
						</select>
					</label>
					<div class="personal-locale-actions"><button type="button" id="save-personal-locale" class="secondary"><?php echo $nimble_ltc_is_danish ? 'Gem sprog' : 'Save language'; ?></button><span id="personal-locale-status" class="muted small" aria-live="polite"></span></div>
				</div>
			</section>
			<section class="card settings-card" data-settings-panel="access" hidden><div class="settings-heading"><div><span class="settings-kicker"><?php echo $nimble_ltc_is_danish ? 'Adgang' : 'Access'; ?></span><h2><?php echo $nimble_ltc_is_danish ? 'Brugere og adgang' : 'Users and access'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'En konsulent ser kun det, du tildeler ham. Tildel en hel kunde, en enkelt henvendelse eller én opgave. Uden tildelinger ser han ingenting.' : 'A consultant sees only what you assign. Assign a whole customer, a single enquiry or one job. With nothing assigned they see nothing.'; ?></p></div></div><div id="access-users" class="access-users"><p class="muted small" id="access-loading"><?php echo $nimble_ltc_is_danish ? 'Henter brugere…' : 'Loading users…'; ?></p></div><p id="access-status" class="muted small" aria-live="polite"></p></section><form id="settings-form" class="settings-layout" autocomplete="off">
				<div class="settings-main">
				<section class="card settings-card" data-settings-panel="general"><div class="settings-heading"><div><span class="settings-kicker"><?php echo $nimble_ltc_is_danish ? 'Region' : 'Region'; ?></span><h2><?php echo $nimble_ltc_is_danish ? 'Sprog og økonomiprofil' : 'Language and economic profile'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Dansk anvender DKK, danske momssatser, CVR og dokumentpræfikser.' : 'English is the default. Danish switches currency, VAT, tax ID labels and document prefixes to Danish defaults.'; ?></p></div></div><div class="grid"><label><?php echo $nimble_ltc_is_danish ? 'Sprog' : 'Language'; ?><select name="locale"><option value="en_US">English (International)</option><option value="da_DK">Dansk (Danmark)</option></select></label><label>Default responsible<select name="default_responsible_user_id" id="default-responsible-user"><option value="0">Automatic fallback</option></select><small class="muted">Used when an enquiry arrives from a form without a logged-in user.</small></label></div></section>
				<section class="card settings-card" data-settings-panel="documents"><div class="settings-heading"><div><span class="settings-kicker">Invoice</span><h2>Invoice branding</h2><p class="muted small">Display name, logo and colours are used on new invoices, quotes and PDF previews.</p></div></div><div class="grid"><label>Display name<input name="display_name" required autocomplete="off"></label><label>Logo URL<input name="logo_url" type="url" placeholder="https://…"></label><label>Primary colour<input name="primary_color" type="color"></label><label>Accent colour<input name="accent_color" type="color"></label></div><label class="brand-color-link"><input type="checkbox" id="brand-colors-linked" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug samme farve til begge' : 'Use the same colour for both'; ?></span></label><p class="settings-note">Finalised invoices retain their historical branding. The logo is fetched from its URL and printed in the top-left corner of new invoice and quote PDFs; leave it empty to keep the text-only header.</p></section>
				<section class="card settings-card" data-settings-panel="general"><div class="settings-heading"><div><span class="settings-kicker">Company</span><h2>Sender details</h2></div></div><div class="grid"><label>Legal company name<input name="legal_name" required autocomplete="off"></label><label><span data-tax-id-label>Tax ID</span><input name="cvr" inputmode="numeric" required autocomplete="off"></label><label class="full">Company address<textarea name="address" rows="3" required autocomplete="off"></textarea></label><label>Default country<select name="country" data-country-select autocomplete="off"></select><small class="muted">Preselected on new addresses. Each address can still be changed.</small></label><label>Email<input name="email" type="email" required autocomplete="off"></label><label>Phone<input name="phone" autocomplete="off"></label></div></section>
				<section class="card settings-card" data-settings-panel="documents"><div class="settings-heading"><div><span class="settings-kicker">Payment</span><h2>Invoice details</h2></div></div><div class="grid"><label class="full">Payment details<textarea name="payment_text" rows="4" required></textarea><small class="muted">Printed on every invoice exactly as written. Bank registration and account number, MobilePay number, IBAN — whatever the customer needs in order to pay you.</small></label><label>Default payment terms<select name="payment_terms"><option value="cash">Net cash</option><option value="3">Net 3 days</option><option value="8">Net 8 days</option><option value="14">Net 14 days</option><option value="21">Net 21 days</option><option value="30">Net 30 days</option></select><small class="muted">Used for new invoices. Each invoice can be changed individually.</small></label><label>First invoice number<input name="invoice_start_number" type="number" min="1" step="1" inputmode="numeric" autocomplete="off"><small class="muted">The number invoices start from. Use it to carry on from another system — set 1002 if that system reached 1001. Once a higher number exists, numbering simply continues.</small></label></div></section>
				<section class="card settings-card" data-settings-panel="documents"><div class="settings-heading"><div><span class="settings-kicker">Quotes</span><h2>Price list</h2><p class="muted small">The prices used when adding lines to a quote from the price list. Prices are fixed until changed here.</p></div><button type="button" id="open-price-catalog" class="secondary compact">Open price list</button></div></section>

				<section class="card settings-card" data-settings-panel="documents"><div class="settings-heading"><div><span class="settings-kicker">Quotes</span><h2>Quote letter template</h2><p class="muted small">Default text, phases and checklist a new quote starts from. Each quote can still be edited individually.</p></div><button type="button" id="open-quote-template-defaults" class="secondary compact">Open template</button></div></section>

				<section class="card settings-card" data-settings-panel="documents"><div class="settings-heading"><div><span class="settings-kicker">Sending</span><h2>Terms of trade</h2><p class="muted small">Attached to the quotes and invoices you email to customers. An uploaded PDF is used when there is one; otherwise the text below is turned into a PDF.</p></div><button type="button" id="preview-terms" class="secondary compact" hidden>Preview</button></div><div class="grid"><label class="full">Terms of trade<textarea name="terms_text" rows="8" maxlength="20000" placeholder="Write your terms of trade here, or upload a PDF below."></textarea></label><div class="full terms-document"><input id="terms-file" type="file" accept=".pdf" hidden><button type="button" id="terms-upload" class="secondary compact" aria-describedby="terms-file-name">Upload PDF</button><span id="terms-file-name" class="muted small" aria-live="polite"></span><button type="button" id="terms-remove" class="text-button" hidden>Remove the PDF</button></div></div></section>

				<section class="card settings-card" data-settings-panel="general"><div class="settings-heading"><div><span class="settings-kicker"><?php echo $nimble_ltc_is_danish ? 'Betaling' : 'Payment'; ?></span><h2><?php echo $nimble_ltc_is_danish ? 'Gebyr ved manuel registrering' : 'Fee when a payment is entered by hand'; ?></h2><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Når du selv markerer en faktura betalt, foreslås gebyret ud fra din aftales sats. Beløbet kan altid rettes i dialogen.' : 'When you mark an invoice paid yourself, the fee is suggested from your agreement rate. The amount can always be corrected in the dialog.'; ?></p></div></div><div class="grid"><label><?php echo $nimble_ltc_is_danish ? 'MobilePay-gebyr (%)' : 'MobilePay fee (%)'; ?><input name="manual_mobilepay_fee_percent" type="number" min="0" max="100" step="0.01"><small class="muted"><?php echo $nimble_ltc_is_danish ? 'Sæt til 0 for ikke at foreslå et gebyr.' : 'Set to 0 to suggest no fee at all.'; ?></small></label></div></section>
				<section class="card settings-card" data-settings-panel="general"><div class="settings-heading"><div><span class="settings-kicker">Dashboard</span><h2>KPI order</h2><p class="muted small">KPI cards can be moved by drag and drop. The order is saved per user.</p></div><button type="button" id="reset-kpi-order" class="secondary compact">Reset order</button></div><p id="kpi-reset-status" class="muted small" aria-live="polite"></p></section>

				

<?php $nimble_ltc_t = static fn( string $en, string $da ): string => $nimble_ltc_is_danish ? $da : $en; ?>
            <div class="settings-backup-intro" data-settings-panel="backup" hidden><div><span class="eyebrow">SYSTEM</span><h2><?php echo esc_html( $nimble_ltc_t( 'Backup & restore', 'Backup & gendan' ) ); ?></h2><p class="muted"><?php echo esc_html( $nimble_ltc_t( 'Automatic backups of Lead to Cash, sent where you choose, and a controlled restore.', 'Automatiske sikkerhedskopier af Lead to Cash, sendt hvorhen du vil, og kontrolleret gendannelse.' ) ); ?></p></div><span id="backup-active-indicator" class="integration-status-indicator" hidden><?php echo esc_html( $nimble_ltc_t( 'Active', 'Aktiv' ) ); ?></span></div>

            <section class="card backup-card settings-card" data-settings-panel="backup" hidden><div class="settings-heading"><div><span class="settings-kicker">BACKUP</span><h2><?php echo esc_html( $nimble_ltc_t( 'Backup plan', 'Backupplan' ) ); ?></h2><p class="muted small"><?php echo esc_html( $nimble_ltc_t( 'Choose where backups go, how often they run and how many are kept on the server.', 'Vælg hvor backups sendes hen, hvor ofte de tages, og hvor mange der gemmes på serveren.' ) ); ?></p></div></div><div class="grid">
              <label class="checkbox-row full"><input id="backup-enabled" type="checkbox"> <?php echo esc_html( $nimble_ltc_t( 'Take backups automatically', 'Tag backup automatisk' ) ); ?></label>
              <label><?php echo esc_html( $nimble_ltc_t( 'Destination', 'Destination' ) ); ?><select id="backup-provider"><option value="local"><?php echo esc_html( $nimble_ltc_t( 'Server only', 'Kun server' ) ); ?></option><option value="dropbox">Dropbox</option><option value="google_drive">Google Drive</option><option value="onedrive">OneDrive / SharePoint</option><option value="sftp">SFTP</option><option value="webhook">Webhook</option></select></label>
              <label><?php echo esc_html( $nimble_ltc_t( 'Interval', 'Interval' ) ); ?><select id="backup-interval"><option value="manual"><?php echo esc_html( $nimble_ltc_t( 'Manual only', 'Kun manuelt' ) ); ?></option><option value="daily"><?php echo esc_html( $nimble_ltc_t( 'Daily', 'Dagligt' ) ); ?></option><option value="weekly"><?php echo esc_html( $nimble_ltc_t( 'Weekly', 'Ugentligt' ) ); ?></option><option value="monthly"><?php echo esc_html( $nimble_ltc_t( 'Monthly', 'Månedligt' ) ); ?></option></select></label>
              <label><?php echo esc_html( $nimble_ltc_t( 'Time', 'Tidspunkt' ) ); ?><input id="backup-time" type="time" value="03:00"></label><label><?php echo esc_html( $nimble_ltc_t( 'Backups kept on the server', 'Backups der gemmes på serveren' ) ); ?><input id="backup-retention" type="number" min="1" max="100" value="30"></label>
              <label class="full" data-backup-folder="dropbox" hidden><?php echo esc_html( $nimble_ltc_t( 'Dropbox folder', 'Dropbox-mappe' ) ); ?><input id="backup-dropbox-path" value="/Backup" autocomplete="off"></label>
              <label class="full" data-backup-folder="onedrive" hidden><?php echo esc_html( $nimble_ltc_t( 'OneDrive / SharePoint folder', 'OneDrive / SharePoint-mappe' ) ); ?><input id="backup-onedrive-path" value="Backup" autocomplete="off"></label>
              <label class="full" data-backup-folder="sftp" hidden><?php echo esc_html( $nimble_ltc_t( 'Folder on the SFTP server', 'Mappe på SFTP-serveren' ) ); ?><input id="backup-sftp-path" value="/backup" autocomplete="off"></label>
              <p class="full muted small" data-backup-folder="google_drive" hidden><?php echo esc_html( $nimble_ltc_t( 'Google Drive uses the folder set under Destinations.', 'Google Drive bruger mappen, der er valgt under Destinationer.' ) ); ?></p>
              <p id="backup-destination-note" class="full muted small" aria-live="polite"></p>
              <div class="full backup-actions"><button type="button" id="backup-save" class="secondary"><?php echo esc_html( $nimble_ltc_t( 'Save backup plan', 'Gem backupplan' ) ); ?></button><button type="button" id="backup-run" class="secondary action-success"><?php echo esc_html( $nimble_ltc_t( 'Back up now', 'Tag backup nu' ) ); ?></button><span id="backup-status" class="muted small" aria-live="polite"></span></div>
            </div></section>

            <section class="card backup-card settings-card" data-settings-panel="backup" hidden><div class="settings-heading"><div><span class="settings-kicker"><?php echo esc_html( $nimble_ltc_t( 'Destinations', 'Destinationer' ) ); ?></span><h2><?php echo esc_html( $nimble_ltc_t( 'Where backups can go', 'Hvor backups kan sendes hen' ) ); ?></h2><p class="muted small"><?php echo esc_html( $nimble_ltc_t( 'Set up a destination and test it before choosing it above. Credentials are stored encrypted and never shown again. A backup contains all Lead to Cash data, including the encryption key a restore needs - treat the destination as you would the database.', 'Sæt en destination op og test den, før du vælger den ovenfor. Adgangsoplysninger gemmes krypteret og vises aldrig igen. En backup indeholder alle Lead to Cash-data, også den krypteringsnøgle en gendannelse kræver – behandl destinationen som selve databasen.' ) ); ?></p></div></div>
              <div class="integration-roadmap backup-destinations">
                <?php foreach ( array( 'dropbox' => 'Dropbox', 'google_drive' => 'Google Drive', 'onedrive' => 'OneDrive / SharePoint', 'sftp' => 'SFTP', 'webhook' => 'Webhook' ) as $nimble_ltc_id => $nimble_ltc_label ) : ?><button type="button" class="integration-provider-button" data-backup-provider="<?php echo esc_attr( $nimble_ltc_id ); ?>"><strong><?php echo esc_html( $nimble_ltc_label ); ?></strong><span data-backup-provider-status><?php echo esc_html( $nimble_ltc_t( 'Set up', 'Opsæt' ) ); ?></span></button><?php endforeach; ?>
              </div>
            </section>

            <section class="card backup-card settings-card" data-settings-panel="backup" hidden><div class="settings-heading"><div><span class="settings-kicker"><?php echo esc_html( $nimble_ltc_t( 'History', 'Historik' ) ); ?></span><h2>Backups</h2><p class="muted small"><?php echo esc_html( $nimble_ltc_t( 'A restore takes a safety backup of the current state first.', 'Gendannelse laver automatisk en sikkerhedsbackup af den nuværende tilstand først.' ) ); ?></p></div></div><div class="backup-import"><div><strong><?php echo esc_html( $nimble_ltc_t( 'Load a backup file', 'Indlæs backupfil' ) ); ?></strong><p class="muted small"><?php echo esc_html( $nimble_ltc_t( 'Use a saved Lead to Cash backup, for example on a fresh installation.', 'Brug en gemt Lead to Cash-backup, fx på en frisk installation.' ) ); ?></p></div><div class="backup-import-actions"><input id="backup-import-file" type="file" accept=".zip,application/zip" hidden><button type="button" id="backup-import-select" class="secondary"><?php echo esc_html( $nimble_ltc_t( 'Choose backup file', 'Vælg backupfil' ) ); ?></button><span id="backup-import-status" class="muted small"></span></div></div><div id="backup-list" class="backup-list"></div></section>

                <div id="settings-save-actions" class="settings-actions"><span id="settings-save-status" class="muted small" aria-live="polite"></span><button type="submit">Save settings</button><p id="settings-error" class="error" hidden></p></div>
				</div>
				<aside class="settings-side">
				<section class="card invoice-brand-preview" data-settings-panel="documents"><div id="settings-preview-paper" class="preview-paper doc-preview"></div><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Eksempel på en faktura med din branding. Indholdet er opdigtet.' : 'Example invoice with your branding. The content is made up.'; ?></p></section>
				<section class="card settings-card easy-setup-card" data-settings-panel="system"><div class="settings-heading"><div><span class="settings-kicker"><?php echo $nimble_ltc_is_danish ? 'Kom godt i gang' : 'Getting started'; ?></span><h3>Easy Setup</h3><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Kør den korte opsætning igen når som helst. Kun de grundlæggende valg, du bekræfter, ændres.' : 'Run the short setup again whenever you want. It changes only the basic choices you confirm.'; ?></p></div></div><div class="easy-setup-settings-row"><span id="easy-setup-state" class="muted small"><?php echo $nimble_ltc_is_danish ? 'Ikke kørt endnu' : 'Not run yet'; ?></span><button type="button" id="run-easy-setup" class="secondary compact" hidden><?php echo $nimble_ltc_is_danish ? 'Kør Easy Setup' : 'Run Easy Setup'; ?></button></div></section><section class="card settings-status" data-settings-panel="system"><h3>System status</h3><dl><div><dt>Plugin</dt><dd id="settings-plugin-version">—</dd></div><div><dt>Database</dt><dd id="settings-db-version">—</dd></div><div><dt>Invoice basis</dt><dd id="settings-invoice-readiness">Loading…</dd></div><div><dt>Email delivery</dt><dd id="settings-send-readiness">Loading…</dd></div></dl></section>
				</aside>
			</form>
			</section>
		</div>
		</section>
	</section>
	</main>

	<dialog id="customer-create-dialog" class="detail-dialog">
	<form id="customer-create-form" autocomplete="off">
		<header><h2>New customer</h2><button type="button" id="close-customer-create" class="icon" aria-label="Close">×</button></header>
		<div class="grid">
		<label class="full customer-type-field">Customer type<span class="segmented-control"><label class="segmented-option"><input type="radio" name="customer_type" value="private" checked><span>Private</span></label><label class="segmented-option"><input type="radio" name="customer_type" value="company"><span>Business</span></label></span></label><label class="identity-private">Name<input name="name" required autocomplete="off"></label><label class="identity-company">Company name<input name="company_name" autocomplete="off"></label><label class="identity-company vat-field">VAT number<span class="input-with-action"><input name="cvr" autocomplete="off" spellcheck="false"><button type="button" class="secondary compact vat-lookup">Look up</button></span><small class="muted vat-lookup-status" aria-live="polite"></small></label><label class="identity-company">Contact person<input name="contact_person" autocomplete="off"></label><fieldset class="full address-group" data-address="work"><legend>Work address</legend><div class="address-grid"><label class="full">Street and number<input name="work_street" required autocomplete="off"></label><label>Postcode<input name="work_postcode" required autocomplete="off"></label><label>City<input name="work_city" required autocomplete="off"></label><label>Country<select name="work_country" data-country-select autocomplete="off"></select></label></div></fieldset>
		<label>Phone<input name="phone" autocomplete="off"></label><label>Email<input name="email" type="email" autocomplete="off"></label><fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset>
		</div>
		<p id="customer-create-error" class="error" hidden></p>
		<footer><span></span><button type="button" id="cancel-customer-create" class="secondary">Cancel</button><button type="submit">Create customer</button></footer>
	</form>
	</dialog>
	<dialog id="duplicate-customer-dialog" class="detail-dialog duplicate-customer-dialog"><header class="dialog-header"><div><div class="eyebrow">Customer</div><h2>This customer may already exist</h2></div><button type="button" id="close-duplicate-customer" class="icon" aria-label="Close">×</button></header><div class="dialog-body"><p id="duplicate-customer-message"></p><p class="muted small">Check that detail before you continue. If it does not belong to the person you are entering, the match is wrong and a separate customer is the right answer.</p></div><footer><button type="button" id="duplicate-open-existing" class="secondary">Open the existing customer</button><span></span><button type="button" id="duplicate-cancel" class="secondary">Back to the form</button><button type="button" id="duplicate-create-separate">Create a separate customer</button></footer></dialog>
	<dialog id="customer-enquiry-dialog" class="detail-dialog duplicate-customer-dialog"><header class="dialog-header"><div><div class="eyebrow">Customer</div><h2>Create an enquiry for this customer?</h2></div><button type="button" id="close-customer-enquiry" class="icon" aria-label="Close">×</button></header><div class="dialog-body"><p>The customer is created. Without an enquiry there is nothing to hang a price, a job or an invoice on, and the customer stays outside the enquiry figures.</p><p class="muted small">Say no for a customer you are only moving in from somewhere else. The customer list marks it, so it can be done later from the customer record.</p></div><footer><span></span><button type="button" id="customer-enquiry-skip" class="secondary">Not now</button><button type="button" id="customer-enquiry-create">Create an enquiry</button></footer></dialog>
	<dialog id="text-expand-dialog" class="detail-dialog text-expand-dialog">
	<form id="text-expand-form" method="dialog" autocomplete="off">
		<header><h2 id="text-expand-title">Description</h2><button type="button" id="close-text-expand" class="icon" aria-label="Close">×</button></header>
		<textarea id="text-expand-value" rows="22" autocomplete="off"></textarea>
		<footer><span></span><button type="button" id="cancel-text-expand" class="secondary">Cancel</button><button type="button" id="save-text-expand">Save</button></footer>
	</form>
	</dialog>
	<dialog id="lead-dialog">
	<form id="lead-form" autocomplete="off">
		<header><h2>New customer enquiry</h2><button type="button" id="close-dialog" class="icon" aria-label="Close">×</button></header>
		<div class="grid">
		<label class="full customer-type-field">Customer type<span class="segmented-control"><label class="segmented-option"><input type="radio" name="customer_type" value="private" checked><span>Private</span></label><label class="segmented-option"><input type="radio" name="customer_type" value="company"><span>Business</span></label></span></label><label class="identity-private">Name<input name="name" required autocomplete="off"></label><label class="identity-company">Company name<input name="company_name" autocomplete="off"></label><label class="identity-company vat-field">VAT number<span class="input-with-action"><input name="cvr" autocomplete="off" spellcheck="false"><button type="button" class="secondary compact vat-lookup">Look up</button></span><small class="muted vat-lookup-status" aria-live="polite"></small></label><label class="identity-company">Contact person<input name="contact_person" autocomplete="off"></label>
		<label>Phone<input name="phone" autocomplete="off"></label>
		<label>Email<input name="email" type="email" autocomplete="off"></label>
		<label>Source<select name="source" required><option value="">Choose a source</option><option value="Phone">Phone</option><option value="Website">Website</option><option value="meta">Meta</option><option value="google">Google</option><option value="bing">Bing</option><option value="other_search">Other search engine</option><option value="Referral">Referral</option><option value="direct">Direct visit</option><option value="no_consent">Tracking declined</option></select></label><label>Received<input name="received_at" type="datetime-local"><small class="muted">Only if it arrived before today. Reports count the enquiry on this date.</small></label>
		<label class="full responsible-field">Responsible<select name="responsible_user_ids" multiple size="3" required aria-describedby="create-responsible-help"></select><small id="create-responsible-help" class="muted">At least one responsible user. Hold Ctrl/Cmd to select more.</small></label><fieldset class="full address-group" data-address="work"><legend>Work address</legend><div class="address-grid"><label class="full">Street and number<input name="work_street" autocomplete="off"></label><label>Postcode<input name="work_postcode" autocomplete="off"></label><label>City<input name="work_city" autocomplete="off"></label><label>Country<select name="work_country" data-country-select autocomplete="off"></select></label></div></fieldset><fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset>
		<label class="full">Job<input name="subject" required></label>
		<label class="full expandable-field"><span class="field-head">Description<button type="button" class="text-button expand-text" data-expand-for="description">Open in a larger window</button></span><textarea name="description" rows="5"></textarea></label>
		<section class="full create-lead-actions">
			<div class="section-heading"><div><h3>Actions</h3><p class="muted small">Add meetings, Phone calls or other follow-ups.</p></div><button type="button" id="add-create-lead-action" class="secondary compact">+ Add action</button></div>
			<div id="create-lead-action-rows"></div>
		</section>
		</div>
		<footer><button type="button" id="cancel-dialog" class="secondary">Cancel</button><button type="submit">Save enquiry</button></footer>
		<p id="lead-error" class="error" hidden></p>
	</form>
	</dialog>

	<dialog id="job-dialog" class="job-dialog record-dialog"><form id="job-form" autocomplete="off"><header class="dialog-header"><div><div class="eyebrow">Job</div><h2 id="job-dialog-title">New job</h2></div><button type="button" id="close-job" class="icon" aria-label="Close">×</button></header><div class="detail-layout"><section><div class="dialog-body grid"><input type="hidden" name="public_id"><label class="full">Title<input name="title" required></label><label>Customer<select name="customer_id" required></select></label><label>Status<select name="status"><option value="planned">Planned</option><option value="in_progress">In progress</option><option value="waiting">Waiting</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label><label>Priority<select name="priority"><option value="low">Low</option><option value="normal">Normal</option><option value="high">High</option><option value="urgent">Urgent</option></select></label><label class="full responsible-field">Responsible<select name="responsible_user_ids" multiple size="3"></select><small class="muted">Linked enquiry responsibility is inherited automatically when no users are selected.</small></label><label>Deadline<input name="due_at" type="datetime-local"></label><label>Estimated time (min.)<input name="estimated_minutes" type="number" min="0"></label><label>Logged time (min.)<input name="actual_minutes" type="number" min="0"></label><section class="full customer-invoices-panel job-projected-economy" aria-labelledby="job-projected-economy-heading"><div class="section-heading"><div><h3 id="job-projected-economy-heading">Projected economy</h3><p class="muted small">Expected revenue for this job.</p></div></div><label>Expected revenue (excl. VAT)<input name="budget" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" aria-describedby="job-budget-vat"><small id="job-budget-vat" class="muted budget-vat-mirror" aria-live="polite"></small><small id="job-budget-vat-hint" class="budget-vat-hint" hidden></small></label><label>Hourly rate (excl. VAT)<input name="hourly_rate" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" aria-describedby="job-hourly-rate-note"><small id="job-hourly-rate-note" class="muted">Used when there is no expected revenue. The registered time is then what the job is worth.</small><small class="muted job-time-value" aria-live="polite"></small></label></section><label class="full">Work address<input name="work_address" autocomplete="off"></label><label class="full expandable-field"><span class="field-head">Description<button type="button" class="text-button expand-text" data-expand-for="description">Open in a larger window</button></span><textarea name="description" rows="5"></textarea></label><label>Linked enquiry<select name="lead_id"><option value="">None</option></select></label><label>Linked quote<select name="quote_id"><option value="">None</option></select></label><section class="full customer-invoices-panel job-visits-panel"><div class="section-heading"><div><h3>Visits</h3><p class="muted small">Inspections and other visits carried out under this job. Logged time is their total.</p></div><button type="button" id="job-add-visit" class="secondary compact">Add visit</button></div><div id="job-visit-list" class="customer-invoice-list"></div></section><section class="full customer-invoices-panel job-invoices-panel"><div class="section-heading"><div><h3>Invoices on this job</h3><p class="muted small">All invoices linked to the job are shown here.</p></div><button type="button" id="job-create-invoice" class="secondary compact">Create invoice</button></div><div id="job-invoice-list" class="customer-invoice-list"></div></section><p id="job-error" class="error full" hidden></p><p id="job-save-status" class="muted small full" aria-live="polite"></p></div></section><aside class="timeline-panel"><div class="section-heading"><h3>Activity and notes</h3></div><div class="note-form"><label>Internal note<textarea id="job-note" rows="3" placeholder="Write an internal note"></textarea></label><button type="button" id="add-job-note" class="secondary">Add note</button></div><div id="job-timeline" class="timeline"></div></aside></div><footer><button type="button" id="delete-job" class="danger" hidden>Delete job</button><span></span><button type="button" id="cancel-job" class="secondary">Cancel</button><button type="submit" class="secondary" data-close="0">Save</button><button type="submit" data-close="1">Save and close</button></footer></form></dialog>
	<dialog id="job-visit-dialog" class="record-dialog"><form id="job-visit-form" autocomplete="off"><header class="dialog-header"><div><div class="eyebrow">Visit</div><h2 id="job-visit-dialog-title">New visit</h2></div><button type="button" id="close-job-visit" class="icon" aria-label="Close">&times;</button></header><div class="dialog-body grid"><input type="hidden" name="public_id"><label class="full">Title<input name="title" required></label><label>Status<select name="status"><option value="planned">Planned</option><option value="performed">Carried out</option><option value="cancelled">Cancelled</option></select></label><label>Duration (min.)<input name="duration_minutes" type="number" min="0"></label><label>Planned<input name="scheduled_at" type="datetime-local"></label><label>Carried out<input name="performed_at" type="datetime-local"></label><label class="full">Carried out by<select name="performed_by"><option value="">Not stated</option></select></label><label class="full expandable-field"><span class="field-head">Findings</span><textarea name="findings" rows="4"></textarea></label><p id="job-visit-error" class="error full" hidden></p></div><footer><button type="button" id="delete-job-visit" class="danger" hidden>Delete visit</button><span></span><button type="button" id="cancel-job-visit" class="secondary">Cancel</button><button type="submit">Save</button></footer></form></dialog>

	<datalist id="line-units"><option value="timer"><option value="km"><option value="stk."><option value="m²"><option value="dag"><option value="fast pris"></datalist>

	<dialog id="quote-dialog" class="invoice-dialog">
	<form id="quote-form" autocomplete="off">
		<header class="dialog-header"><div><div class="eyebrow">Quote</div><h2 id="quote-dialog-title">New quote</h2></div><button type="button" id="close-quote" class="icon" aria-label="Close">×</button></header>
		<div class="invoice-dialog-body">
		<input type="hidden" name="public_id">
		<div class="grid"><label>Customer<select name="customer_id" required></select></label><label hidden data-quote-lead><select name="lead_id"><option value="">None</option></select></label><label>Title<input name="title"></label><label>Quote number<input name="quote_number" autocomplete="off" maxlength="60" placeholder="<?php echo $nimble_ltc_is_danish ? 'Tildeles ved afsendelse' : 'Assigned when sent'; ?>"></label><label>Quote date<input name="quote_date" type="date" required></label><label>Valid until<input name="valid_until" type="date"></label><fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset><fieldset class="full address-group" data-address="work"><legend>Work address</legend><div class="address-grid"><label class="full">Street and number<input name="work_street" autocomplete="off"></label><label>Postcode<input name="work_postcode" autocomplete="off"></label><label>City<input name="work_city" autocomplete="off"></label><label>Country<select name="work_country" data-country-select autocomplete="off"></select></label></div></fieldset><label class="full">Introduction<textarea name="introduction" rows="3"></textarea></label></div>
		<section><div class="section-heading"><h3>Quote lines</h3><div class="section-heading-actions"><button type="button" id="add-quote-line-from-catalog" class="secondary compact">Add from price list</button><button type="button" id="add-quote-line" class="secondary compact">Add line</button></div></div><div id="quote-lines"></div><div class="invoice-total"><span>Total</span><strong id="quote-total">0.00</strong></div></section>
		<div class="grid"><label class="full">Payment terms<textarea name="payment_terms" rows="2"></textarea></label><label class="full">Notes and terms<textarea name="terms" rows="4"></textarea></label><label>Owner<select name="responsible"><option value="">Unassigned</option></select></label></div>
		<section class="quote-template-section"><div class="section-heading"><h3>Quote letter template</h3><button type="button" id="open-quote-template" class="secondary compact">Edit letter details</button></div><p class="muted small">History, phases and the "included in this offer" checklist for the quote PDF.</p></section>
		<section id="quote-documents-section"><div class="section-heading"><h3>Documents</h3><button id="quote-document-select" type="button" class="quote-upload">Upload document</button><input id="quote-document-upload" type="file" hidden></div><p id="quote-document-status" class="muted small" role="status" aria-live="polite" hidden></p><div id="quote-documents"></div></section>
		<section id="quote-jobs-section" class="quote-jobs-section" hidden><div class="section-heading"><div><h3>Jobs from this quote</h3><p class="muted small">Create one or more jobs when the quote is won.</p></div><button type="button" id="quote-create-job" class="secondary compact">Create job</button></div><div id="quote-job-list" class="quote-job-list"></div></section>
		<p id="quote-error" class="error" hidden></p><p id="quote-status" class="muted small" aria-live="polite"></p>
		</div>
		<footer class="dialog-footer"><div><button type="button" id="delete-quote" class="danger" hidden>Delete quote</button><span id="quote-lifecycle-actions"></span></div><div><button type="button" id="quote-preview" class="secondary">Preview quote</button><button type="submit" class="secondary" data-close="0">Save</button><button type="submit" data-close="1">Save and close</button></div></footer>
	</form>
	</dialog>

	<dialog id="doc-preview-dialog" class="pdf-preview-dialog doc-preview-dialog"><header class="dialog-header"><div><div class="eyebrow"><?php echo $nimble_ltc_is_danish ? 'Faktura' : 'Invoice'; ?></div><h2><?php echo $nimble_ltc_is_danish ? 'Forhåndsvisning' : 'Preview'; ?></h2></div><button type="button" id="close-doc-preview" class="icon" aria-label="Close">×</button></header><div class="pdf-preview-body doc-preview-dialog-body"><div id="doc-preview-dialog-paper" class="preview-paper doc-preview doc-preview-wide"></div></div></dialog>

  <dialog id="quote-preview-dialog" class="pdf-preview-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Quote</div><h2>Preview</h2></div><button type="button" id="close-quote-preview" class="icon" aria-label="Close">×</button></header>
		<div class="pdf-preview-body"><iframe id="quote-preview-frame" title="Quote preview"></iframe></div>
	</dialog>

	<dialog id="invoice-paid-dialog" class="confirm-dialog">
		<header class="dialog-header"><div><div class="eyebrow"><?php echo $nimble_ltc_is_danish ? 'Faktura' : 'Invoice'; ?></div><h2><?php echo $nimble_ltc_is_danish ? 'Registrér betaling' : 'Record payment'; ?></h2></div><button type="button" id="close-invoice-paid" class="icon" aria-label="Close">&times;</button></header>
		<div class="confirm-dialog-body">
			<p><?php echo $nimble_ltc_is_danish ? 'Hvor meget blev betalt, og hvordan? Et mindre beløb registreres som delbetaling, og fakturaen forbliver åben for resten.' : 'How much was paid, and how? A smaller amount is recorded as a part payment and the invoice stays open for the rest.'; ?></p>
			<div class="grid">
				<label class="full"><?php echo $nimble_ltc_is_danish ? 'Indbetalt beløb' : 'Amount paid'; ?><input id="invoice-paid-amount" type="text" inputmode="decimal" autocomplete="off"><small class="muted" id="invoice-paid-amount-help"></small></label>
				<label><?php echo $nimble_ltc_is_danish ? 'Betalingsmåde' : 'Payment method'; ?><select id="invoice-paid-method">
					<option value="bank_transfer"><?php echo $nimble_ltc_is_danish ? 'Bankoverførsel' : 'Bank transfer'; ?></option>
					<option value="mobilepay">MobilePay</option>
					<option value="card"><?php echo $nimble_ltc_is_danish ? 'Kortbetaling' : 'Card'; ?></option>
					<option value="cash"><?php echo $nimble_ltc_is_danish ? 'Kontant' : 'Cash'; ?></option>
					<option value="other"><?php echo $nimble_ltc_is_danish ? 'Anden betalingsmåde' : 'Other'; ?></option>
					<option value="unknown"><?php echo $nimble_ltc_is_danish ? 'Ved ikke' : 'Not known'; ?></option>
				</select></label>
				<label><?php echo $nimble_ltc_is_danish ? 'Gebyr' : 'Fee'; ?><input id="invoice-paid-fee" type="text" inputmode="decimal" autocomplete="off" placeholder="0,00"><small class="muted" id="invoice-paid-fee-help"></small></label>
			</div>
			<p id="invoice-paid-error" class="error" hidden></p>
		</div>
		<footer class="dialog-footer"><div></div><div><button type="button" class="secondary" id="cancel-invoice-paid"><?php echo $nimble_ltc_is_danish ? 'Annullér' : 'Cancel'; ?></button><button type="button" id="confirm-invoice-paid"><?php echo $nimble_ltc_is_danish ? 'Markér som betalt' : 'Mark as paid'; ?></button></div></footer>
	</dialog>
	<dialog id="confirm-send-quote-dialog" class="confirm-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Quote</div><h2>Confirm sending</h2></div><button type="button" id="close-confirm-send-quote" class="icon" aria-label="Close">×</button></header>
		<div class="confirm-dialog-body">
			<p>Mark this quote as sent? The customer will see it as sent from now on.</p>
		</div>
		<footer class="dialog-footer"><div></div><div><button type="button" class="secondary" id="cancel-send-quote">Cancel</button><button type="button" id="confirm-send-quote">Confirm sending</button></div></footer>
	</dialog>

	<dialog id="quote-template-dialog" class="quote-template-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Quote</div><h2>Quote letter template</h2></div><button type="button" id="close-quote-template" class="icon" aria-label="Close">×</button></header>
		<div class="quote-template-dialog-body">
			<div class="grid">
				<label class="full">Historik (background)<textarea name="history_text" form="quote-form" rows="3"></textarea></label>
				<label>Architect<input name="architect" form="quote-form"></label>
				<label>Contractor<input name="contractor" form="quote-form"></label>
			</div>
			<div class="section-heading"><h4>Phases</h4><button type="button" id="add-quote-phase" class="secondary compact">Add phase</button></div>
			<div id="quote-phases" class="quote-template-repeater"></div>
			<div class="section-heading"><h4>Included in this offer</h4><button type="button" id="add-quote-include" class="secondary compact">Add item</button></div>
			<div id="quote-includes" class="quote-template-repeater"></div>
		</div>
	</dialog>

	<dialog id="price-catalog-dialog" class="detail-dialog price-catalog-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Quotes</div><h2>Price list</h2></div><button type="button" id="close-price-catalog" class="icon" aria-label="Close">×</button></header>
		<div class="price-catalog-dialog-body">
			<p class="muted small">The prices used when adding lines to a quote from the price list. Prices are fixed until changed here.</p>
			<div class="price-catalog-toolbar">
				<button type="button" id="add-price-catalog-item" class="secondary compact">Add price</button>
				<button type="button" id="import-price-catalog" class="secondary compact">Import</button>
				<button type="button" id="clear-price-catalog" class="danger compact">Delete price list</button>
			</div>
			<div class="price-catalog-table-wrap"><table class="price-catalog-table"><thead><tr><th>Category</th><th>Name</th><th>Unit</th><th class="num">Price</th><th>Flags</th><th></th></tr></thead><tbody id="price-catalog-rows"></tbody></table></div>
			<p id="price-catalog-status" class="muted small" aria-live="polite"></p>
		</div>
	</dialog>

	<dialog id="quote-template-defaults-dialog" class="quote-template-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Quotes</div><h2>Quote letter template</h2></div><button type="button" id="close-quote-template-defaults" class="icon" aria-label="Close">×</button></header>
		<div class="quote-template-dialog-body">
			<p class="muted small">Default text, phases and checklist a new quote starts from. Each quote can still be edited individually.</p>
			<div class="grid">
				<label class="full">Historik (background) default<textarea id="template-history-intro" rows="3"></textarea></label>
				<label class="full">Quote introduction, default<textarea id="template-offer-intro" rows="3"></textarea><small class="muted">Use {company_name} to insert your company name automatically.</small></label>
			</div>
			<div class="section-heading"><h4>Default phases</h4><button type="button" id="add-template-phase" class="secondary compact">Add phase</button></div>
			<div id="template-phases" class="quote-template-repeater"></div>
			<div class="section-heading"><h4>Default included items</h4><button type="button" id="add-template-include" class="secondary compact">Add item</button></div>
			<div id="template-includes" class="quote-template-repeater"></div>
			<div class="settings-actions"><span id="quote-template-status" class="muted small" aria-live="polite"></span><button type="button" id="save-quote-template">Save template</button></div>
		</div>
	</dialog>

	<dialog id="price-picker-dialog" class="price-picker-dialog">
		<header class="dialog-header"><div><div class="eyebrow">Price list</div><h2>Add from price list</h2></div><button type="button" id="close-price-picker" class="icon" aria-label="Close">×</button></header>
		<div class="price-picker-body">
			<input type="search" id="price-picker-search" class="price-picker-search" placeholder="Search the price list">
			<div id="price-picker-results"></div>
		</div>
	</dialog>

	<dialog id="global-search-dialog" class="detail-dialog global-search-dialog">
	<header class="dialog-header">
		<div><div class="eyebrow">Search</div><h2>Search everything</h2></div>
		<button type="button" id="close-global-search" class="icon" aria-label="Close">×</button>
	</header>
	<div class="global-search-body">
		<input type="search" id="global-search-input" class="global-search-input" placeholder="Search enquiries, quotes, customers, jobs, invoices, completed…" autocomplete="off">
		<p id="global-search-loading" class="muted small" hidden>Loading…</p>
		<div id="global-search-results" class="global-search-results"></div>
		<p id="global-search-empty" class="muted small" hidden>No matches.</p>
	</div>
	</dialog>

	<dialog id="detail-dialog" class="detail-dialog record-dialog">
	<header class="dialog-header">
		<div><div class="eyebrow">Customer enquiry</div><h2 id="detail-title">Loading…</h2></div>
		<div class="dialog-header-actions"><button type="button" id="detail-new-quote" class="secondary compact">Create quote</button><button type="button" id="close-detail" class="icon" aria-label="Close">×</button></div>
	</header>
	<div id="detail-loading" class="detail-loading muted">Loading customer record…</div>
	<div id="detail-content" class="detail-body" hidden><div class="detail-layout">
		<section>
		<form id="detail-form" class="detail-form" autocomplete="off">
			<input type="hidden" name="public_id">
			<div class="section-heading"><h3>Customer and job</h3><span id="detail-meta" class="muted small"></span></div>
			<p id="detail-attribution" class="detail-attribution muted small" hidden></p>
			<p id="detail-duplicate-notice" class="detail-duplicate-notice" hidden></p>
			<p id="lead-existing-customer-warning" class="lead-form-notice" hidden>This contact already exists in your customer register. Check before treating this as a new relationship.</p>
			<p id="lead-missing-responsible-warning" class="lead-form-notice" hidden>This enquiry has no responsible user yet. Choose one to be able to save.</p>
			<p id="lead-archived-notice" class="lead-form-notice" hidden>This enquiry is archived and hidden from the main enquiries list.</p>
			<div class="grid">
			<label class="full customer-type-field">Customer type<span class="segmented-control"><label class="segmented-option"><input type="radio" name="customer_type" value="private" checked><span>Private</span></label><label class="segmented-option"><input type="radio" name="customer_type" value="company"><span>Business</span></label></span></label><label class="identity-private">Name<input name="name" required autocomplete="off"></label><label class="identity-company">Company name<input name="company_name" autocomplete="off"></label><label class="identity-company vat-field">VAT number<span class="input-with-action"><input name="cvr" autocomplete="off" spellcheck="false"><button type="button" class="secondary compact vat-lookup">Look up</button></span><small class="muted vat-lookup-status" aria-live="polite"></small></label><label class="identity-company">Contact person<input name="contact_person" autocomplete="off"></label>
			<label>Phone<input name="phone" autocomplete="off"></label>
			<label>Email<input name="email" type="email" autocomplete="off"></label>
			<label>Status
				<select name="status" required>
				<option value="new">New</option>
				<option value="contacted">Contacted</option>
				<option value="awaiting_customer">Awaiting customer</option>
				<option value="followup">Follow-up</option>
				<option value="meeting">Meeting</option>
				<option value="phone">Phone</option>
				<option value="email">Email</option>
				<option value="other_action">Other action</option>
				<option value="inspection_scheduled">Inspection scheduled</option>
				<option value="quote_drafting">Quote drafting</option>
				<option value="quote_sent">Quote sent</option>
				<option value="won">Won</option>
				<option value="lost">Lost</option>
				<option value="not_relevant">Not relevant</option>
				</select>
			</label>
			<label>Source<select name="source"><option value="manual">Manual</option><option value="phone">Phone</option><option value="website">Website</option><option value="meta">Meta</option><option value="google">Google</option><option value="bing">Bing</option><option value="other_search">Other search engine</option><option value="referral">Referral</option><option value="direct">Direct visit</option><option value="no_consent">Tracking declined</option><option value="contact_form">Contact form</option><option value="other_form">Other form</option></select></label><label>Received<input name="received_at" type="datetime-local"><small class="muted">Only if it arrived before today. Reports count the enquiry on this date.</small></label>
			<label class="full responsible-field">Responsible<select name="responsible_user_ids" multiple size="3" required></select><small class="muted">All selected users remain responsible for this enquiry.</small></label><fieldset class="full address-group" data-address="work"><legend>Work address</legend><div class="address-grid"><label class="full">Street and number<input name="work_street" autocomplete="off"></label><label>Postcode<input name="work_postcode" autocomplete="off"></label><label>City<input name="work_city" autocomplete="off"></label><label>Country<select name="work_country" data-country-select autocomplete="off"></select></label></div></fieldset>
			<fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset>
			<label class="full">Job<input name="subject" required></label>
			<label class="full expandable-field"><span class="field-head">Description<button type="button" class="text-button expand-text" data-expand-for="description">Open in a larger window</button></span><textarea name="description" rows="6"></textarea></label>
			</div>
			<section class="lead-actions-panel" aria-labelledby="lead-actions-heading">
			<div class="section-heading"><div><h3 id="lead-actions-heading">Actions</h3><p class="muted small">Add multiple upcoming actions. The newest action also becomes the enquiry status.</p></div><button type="button" id="lead-add-action" class="secondary compact">+ Add action</button></div>
			<div id="lead-action-editor" class="lead-action-editor" hidden>
				<div class="grid"><label>Action<select id="lead-action-type"><option value="followup">Follow-up</option><option value="meeting">Meeting</option><option value="inspection">Inspection</option><option value="phone">Phone</option><option value="email">Email</option><option value="other">Other</option></select></label><label>Date and time<input id="lead-action-date" type="datetime-local"></label><label class="full checkbox-row"><input id="lead-action-done" type="checkbox"> Already done - register it as completed</label><label class="full">Text / note<textarea id="lead-action-note" rows="3"></textarea></label></div>
				<div class="lead-action-editor-actions"><span id="lead-action-error" class="error" hidden></span><button type="button" id="lead-action-cancel" class="secondary compact">Cancel</button><button type="button" id="lead-action-create" class="compact">Save action</button></div>
			</div>
			<div id="lead-actions-list" class="lead-actions-list"></div><p id="lead-actions-empty" class="muted small">No actions yet.</p>
			</section>
			<section class="documents-section" data-documents="lead"><div class="section-heading"><div><h3>Documents</h3><p class="muted small">Your own quotes and other files. They are stored privately and only reachable when signed in.</p></div><span class="document-upload"><input type="file" class="document-file" data-documents-scope="lead" hidden accept=".pdf,.png,.jpg,.jpeg,.doc,.docx,.xls,.xlsx,.txt"><button type="button" class="secondary compact document-upload-button">Upload document</button></span></div><div class="document-list" data-document-list="lead"></div><p class="muted small document-empty" hidden>No documents yet.</p></section>
			<section class="customer-invoices-panel" id="lead-economy-panel" aria-labelledby="lead-economy-heading" hidden>
			<div class="section-heading">
				<div>
				<h3 id="lead-economy-heading">Estimated value</h3>
				<p class="muted small">Projected economy for this enquiry. Shown until the enquiry becomes a customer, where actual invoices take over.</p>
				</div>
			</div>
			<div class="grid">
			<label>Estimated value<input name="estimated_value" type="text" inputmode="decimal" placeholder="0.00"></label>
			<label class="full">Note<textarea name="estimated_value_note" rows="2" placeholder="Basis for the estimate, probability, etc."></textarea></label>
			</div>
			</section>
			<section class="customer-invoices-panel" id="lead-invoices-panel" aria-labelledby="customer-invoices-heading">
			<div class="section-heading">
				<div>
				<h3 id="customer-invoices-heading">Customer invoices</h3>
				<p class="muted small">Invoices belong to the customer. An enquiry cannot be invoiced: win it first, then invoice the customer or the job.</p>
				</div>
			</div>
			<div id="customer-invoice-list" class="customer-invoice-list"></div>
			</section>
			
			<p id="detail-error" class="error" hidden></p>
		</form>
		</section>
		<aside class="timeline-panel">
		<div class="section-heading"><h3>Actions and activity</h3></div>
		<form id="note-form" class="note-form" autocomplete="off">
			<label>Internal note<textarea name="note" rows="3" placeholder="Write an internal note…" required></textarea></label>
			<button type="submit">Add note</button>
			<p id="note-error" class="error" hidden></p>
		</form>
		<div id="timeline" class="timeline"></div>
		</aside>
	</div><div class="form-actions split-actions record-actions">
			<button type="button" id="archive-lead" class="danger">Archive enquiry</button><button type="button" id="delete-lead" class="danger outline">Delete enquiry</button>
			<div class="right-actions">
				<span id="detail-save-status" class="muted small" aria-live="polite"></span>
				<button type="submit" form="detail-form" class="secondary" data-close="0">Save</button>
				<button type="submit" form="detail-form" data-close="1">Save and close</button>
			</div>
			</div></div>
	</dialog>

	<dialog id="stat-dialog" class="detail-dialog stat-dialog record-dialog">
	  <header class="dialog-header">
	    <div><div class="eyebrow" id="stat-dialog-eyebrow"></div><h2 id="stat-dialog-title"></h2></div>
	    <button type="button" id="close-stat" class="icon" aria-label="Close">&times;</button>
	  </header>
	  <div class="stat-dialog-body">
	    <div class="stat-dialog-headline"><strong id="stat-dialog-value"></strong><span class="muted small" id="stat-dialog-note"></span></div>
	    <div id="stat-dialog-parts" class="stat-dialog-parts" hidden></div>
	    <div id="stat-dialog-rows" class="stat-dialog-rows"></div>
	    <p id="stat-dialog-empty" class="muted small" hidden></p>
	  </div>
	</dialog>
	<dialog id="customer-dialog" class="detail-dialog customer-dialog record-dialog">
	<header class="dialog-header">
		<div><div class="eyebrow">Customer directory</div><h2 id="customer-detail-title">Loading…</h2></div>
		<div id="customer-related-customers" class="customer-related-customers" hidden></div>
		<button type="button" id="close-customer" class="icon" aria-label="Close">×</button>
	</header>
	<div id="customer-detail-loading" class="detail-loading muted">Loading customer record…</div>
	<form id="customer-detail-form" class="customer-detail-form" hidden autocomplete="off">
		<input type="hidden" name="public_id">
		<div class="detail-layout"><section class="customer-detail-main">
		<div class="section-heading"><div><h3>Contact details</h3><p id="customer-detail-meta" class="muted small"></p></div><div><button type="button" id="customer-new-quote" class="secondary compact">Create quote</button> <button type="button" id="customer-new-job" class="secondary compact">Create job</button> <button type="button" id="customer-new-invoice" class="secondary compact">New invoice draft</button></div></div>
		<div class="grid">
			<label class="full checkbox-row customer-figures-field"><input name="excluded_from_figures" type="checkbox"><span>Leave this customer out of the figures</span></label><small class="muted customer-figures-help">The records stay, and the accounting is untouched. They are just not counted in revenue, conversion or the number of payments. For a test customer, or your own company.</small><label class="full customer-type-field">Customer type<span class="segmented-control"><label class="segmented-option"><input type="radio" name="customer_type" value="private" checked><span>Private</span></label><label class="segmented-option"><input type="radio" name="customer_type" value="company"><span>Business</span></label></span></label><label class="identity-private">Name<input name="name" required autocomplete="off"></label><label class="identity-company">Company name<input name="company_name" autocomplete="off"></label><label class="identity-company vat-field">VAT number<span class="input-with-action"><input name="cvr" autocomplete="off" spellcheck="false"><button type="button" class="secondary compact vat-lookup">Look up</button></span><small class="muted vat-lookup-status" aria-live="polite"></small></label><label class="identity-company">Contact person<input name="contact_person" autocomplete="off"></label><fieldset class="full address-group" data-address="work"><legend>Work address</legend><div class="address-grid"><label class="full">Street and number<input name="work_street" required autocomplete="off"></label><label>Postcode<input name="work_postcode" required autocomplete="off"></label><label>City<input name="work_city" required autocomplete="off"></label><label>Country<select name="work_country" data-country-select autocomplete="off"></select></label></div></fieldset>
			<label>Phone<input name="phone" autocomplete="off"></label><label>Email<input name="email" type="email" autocomplete="off"></label><fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset>
		</div>
		<section id="customer-summary" class="stats customer-detail-stats"></section>
		<section class="customer-related-section customer-responsibility-section"><div class="section-heading"><div><h3>Responsible</h3><p class="muted small">Read from the customer’s enquiries and jobs. Change it on the enquiry or the job.</p></div></div><div id="customer-responsible-users" class="responsible-chips"></div></section><section class="customer-related-section"><div class="section-heading"><div><h3>Enquiries</h3></div><button type="button" id="customer-new-lead" class="secondary compact">New enquiry</button></div><div class="table-card embedded-table"><table><thead><tr><th>Job</th><th>Status</th><th>Source</th><th>Created</th><th class="num">Value</th></tr></thead><tbody id="customer-lead-rows"></tbody></table><div id="customer-leads-empty" class="empty small" hidden>No enquiries.</div></div></section>
		<section class="customer-related-section"><section class="documents-section" data-documents="customer"><div class="section-heading"><div><h3>Documents</h3><p class="muted small">Your own quotes and other files. They are stored privately and only reachable when signed in.</p></div><span class="document-upload"><input type="file" class="document-file" data-documents-scope="customer" hidden accept=".pdf,.png,.jpg,.jpeg,.doc,.docx,.xls,.xlsx,.txt"><button type="button" class="secondary compact document-upload-button">Upload document</button></span></div><div class="document-list" data-document-list="customer"></div><p class="muted small document-empty" hidden>No documents yet.</p></section></section><section class="customer-related-section"><div class="section-heading"><div><h3>Actions</h3><p class="muted small">All actions from the customer's enquiries.</p></div><button type="button" id="customer-add-action" class="secondary compact">+ Add action</button></div><div id="customer-action-editor" class="lead-action-editor" hidden><div class="grid"><label id="customer-action-lead-field">Enquiry<select id="customer-action-lead"></select></label><label>Action<select id="customer-action-type"><option value="phone">Phone</option><option value="meeting">Meeting</option><option value="inspection">Inspection</option><option value="email">Email</option><option value="followup">Follow-up</option><option value="other">Other</option></select></label><label>Date and time<input id="customer-action-date" type="datetime-local"></label><label class="full checkbox-row"><input id="customer-action-done" type="checkbox" checked> Already done - register it as completed</label><label class="full">Text / note<textarea id="customer-action-note" rows="3"></textarea></label></div><div class="lead-action-editor-actions"><span id="customer-action-error" class="error" hidden></span><button type="button" id="customer-action-cancel" class="secondary compact">Cancel</button><button type="button" id="customer-action-create" class="compact">Save action</button></div></div><div id="customer-actions-list" class="customer-actions-list"></div><p id="customer-actions-empty" class="muted small" hidden>No actions.</p></section>
		
		<section class="customer-related-section"><div class="section-heading"><h3>Invoices</h3></div><div id="customer-detail-invoices" class="customer-invoice-list"></div></section>
		</section><aside class="timeline-panel"><div class="section-heading"><h3>Activity history</h3></div><p class="muted small">Enquiry and customer activity is kept as one traceable history.</p><div id="customer-note-box" class="note-form"><label>Internal note<textarea id="customer-note" rows="3" placeholder="Write an internal note…"></textarea></label><button type="button" id="customer-note-add">Add note</button><p id="customer-note-error" class="error" hidden></p></div><div id="customer-timeline" class="timeline customer-timeline"></div></aside></div>
		<div class="form-actions customer-detail-actions"><div class="left-actions"><button type="button" id="delete-customer" class="danger">Delete customer</button><button type="button" id="undo-customer-conversion" class="secondary" hidden><?php echo $nimble_ltc_is_danish ? 'Fortryd kundeoprettelse' : 'Undo customer conversion'; ?></button></div><span id="customer-save-status" class="muted small" aria-live="polite"></span><button type="submit" class="secondary" data-close="0">Save</button><button type="submit" data-close="1">Save and close</button></div>
		<p id="customer-detail-error" class="error" hidden></p>
	</form>
	</dialog>

	<dialog id="easy-setup-dialog" class="easy-setup-dialog">
		<div class="easy-setup-shell">
			<header class="easy-setup-header">
				<div><span class="easy-setup-brand">Nimble Lead to Cash</span><h2 id="easy-setup-title">Easy Setup</h2></div>
				<button type="button" id="easy-setup-skip" class="text-button">Skip setup</button>
			</header>
			<div class="easy-setup-progress" aria-label="Setup progress"><span data-setup-dot="1"></span><span data-setup-dot="2"></span><span data-setup-dot="3"></span><span data-setup-dot="4"></span></div>
			<section id="easy-setup-content" class="easy-setup-content" aria-live="polite"></section>
			<p id="easy-setup-error" class="error" hidden></p>
			<footer class="easy-setup-footer"><button type="button" id="easy-setup-back" class="secondary">Back</button><span class="easy-setup-step-label" id="easy-setup-step-label">1 / 4</span><button type="button" id="easy-setup-next">Next</button></footer>
		</div>
	</dialog>

	<dialog id="new-invoice-dialog" class="job-dialog new-invoice-dialog">
		<form id="new-invoice-form" autocomplete="off">
			<header class="dialog-header"><div><div class="eyebrow">Invoice</div><h2>New invoice draft</h2></div><button type="button" id="close-new-invoice" class="icon" aria-label="Close">×</button></header>
			<div class="dialog-body grid">
				<label class="full">Customer<select name="customer_id" required></select></label>
				<label>Linked enquiry<select name="lead_id"><option value="">No enquiry</option></select></label>
				<label>Linked quote<select name="quote_id"><option value="">No quote</option></select></label>
				<label class="full">Linked job<select name="job_id"><option value="">No job</option></select></label>
				<p id="new-invoice-error" class="error full" hidden></p>
			</div>
			<footer><span></span><button type="button" id="cancel-new-invoice" class="secondary">Cancel</button><button type="submit">Create invoice draft</button></footer>
		</form>
	</dialog>
	<dialog id="invoice-dialog" class="invoice-dialog">
	<header class="dialog-header">
		<div><div id="invoice-eyebrow" class="eyebrow">Invoice</div><h2 id="invoice-title">Loading…</h2></div>
		<button type="button" id="close-invoice" class="icon" aria-label="Close">×</button>
	</header>
	<div id="invoice-loading" class="detail-loading muted">Loading invoice draft…</div>
	<form id="invoice-form" class="invoice-form" hidden autocomplete="off">
		<input type="hidden" name="public_id">
		<section class="invoice-lifecycle-section" aria-labelledby="invoice-lifecycle-heading">
		<div class="section-heading lifecycle-heading">
			<div><h3 id="invoice-lifecycle-heading">Invoice lifecycle</h3><p class="muted small">Status can only move forward in the order shown.</p></div>
		</div>
		<ol id="invoice-lifecycle" class="invoice-lifecycle"></ol>
		</section>
		<section class="invoice-section">
		<div class="section-heading"><div><h3>Customer and dates</h3><p id="invoice-owner" class="muted small"></p></div><span id="invoice-meta" class="muted small"></span></div>
		<div class="grid">
			<label>Customer name<input name="customer_name" required autocomplete="off"></label>
			<label>Email<input name="customer_email" type="email" autocomplete="off"></label>
			<label class="invoice-att-field">Contact person<input name="contact_person" autocomplete="off"><small class="muted">Printed as the Att. line on this document only.</small></label>
			<fieldset class="full address-group" data-address="billing"><legend>Billing address</legend><label class="address-same-as"><input type="checkbox" name="billing_separate_from_work" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Brug separat fakturaadresse' : 'Use separate billing address'; ?></span></label><p class="address-mirrored-note muted small">Same as work address</p><div class="address-grid"><label class="full">Street and number<input name="billing_street" autocomplete="off"></label><label>Postcode<input name="billing_postcode" autocomplete="off"></label><label>City<input name="billing_city" autocomplete="off"></label><label>Country<select name="billing_country" data-country-select autocomplete="off"></select></label></div></fieldset>
			<label>Invoice date<input name="invoice_date" type="date" required></label>
			<label>Payment terms<select name="payment_terms"><option value="cash">Net cash</option><option value="3">Net 3 days</option><option value="8">Net 8 days</option><option value="14">Net 14 days</option><option value="21">Net 21 days</option><option value="30">Net 30 days</option><option value="custom">Custom due date</option></select></label><label>Due date<input name="due_date" type="date" required></label>
			<label class="full">Linked job<select name="job_id"><option value="">No job</option></select></label>
			<label class="full">Invoice note<textarea name="note" rows="3"></textarea></label>
		</div>
		</section>

		<section class="invoice-section invoice-einvoice-section">
		<div class="section-heading"><div><h3><?php echo $nimble_ltc_is_danish ? 'Elektronisk faktura (EAN)' : 'Electronic invoice (EAN)'; ?></h3><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Bruges når modtageren kræver E-faktura via EAN/GLN. På en færdiggjort eller allerede sendt faktura kan EAN-oplysninger tilføjes efterfølgende og fakturaen eftersendes elektronisk.' : 'Use when the recipient requires an electronic invoice via EAN/GLN. On a finalised or previously sent invoice, delivery details can be added later and the invoice forwarded electronically.'; ?></p></div></div>
		<div class="grid">
			<label class="full address-same-as"><input type="checkbox" name="e_invoice_enabled" autocomplete="off"><span><?php echo $nimble_ltc_is_danish ? 'Send denne faktura som E-faktura' : 'Send this invoice as an E-invoice'; ?></span></label>
			<label><?php echo $nimble_ltc_is_danish ? 'Modtagers EAN/GLN' : 'Recipient EAN/GLN'; ?><input name="e_invoice_ean" inputmode="numeric" maxlength="13" pattern="[0-9]{13}" autocomplete="off" placeholder="5790002190902"></label>
			<label><?php echo $nimble_ltc_is_danish ? 'Kundereference' : 'Customer reference'; ?><input name="e_invoice_att_person" value="" readonly aria-readonly="true"></label>
			<label class="full"><?php echo $nimble_ltc_is_danish ? 'Købers ordrenr. / reference' : 'Buyer order no. / reference'; ?><input name="e_invoice_order_reference" autocomplete="off" placeholder="<?php echo $nimble_ltc_is_danish ? 'Fx F42001' : 'E.g. F42001'; ?>"></label>
			<p class="muted small full"><?php echo $nimble_ltc_is_danish ? 'EAN/GLN er modtagerens nummer – ikke jeres eget. Kundereference udfyldes automatisk med kundens navn på fakturaen. Købers ordrenr. bruges når modtageren kræver en bestemt reference.' : 'EAN/GLN belongs to the recipient, not your own company. Customer reference is filled automatically with the customer name on the invoice. Buyer order number is used when the recipient requires a specific reference.'; ?></p>
		</div>
		</section>

		<section class="invoice-section">
		<div class="section-heading"><h3>Invoice lines</h3><div class="section-actions"><button type="button" id="add-invoice-line" class="secondary compact">Add line</button><button type="button" id="add-invoice-text-line" class="secondary compact"><?php echo $nimble_ltc_is_danish ? 'Tilføj tekst' : 'Add text'; ?></button></div></div>
		<div class="invoice-lines-wrap">
			<table class="invoice-lines-table">
			<thead><tr><th>Description</th><th>Quantity</th><th>Unit</th><th>Price excl. VAT</th><th>VAT</th><th class="num">Amount incl. VAT</th><th></th></tr></thead>
			<tbody id="invoice-lines"></tbody>
			</table>
		</div>
		<div class="invoice-totals" aria-live="polite">
			<div><span>Excl. VAT</span><strong id="invoice-subtotal">0.00</strong></div>
			<div><span>VAT</span><strong id="invoice-vat">0.00</strong></div>
			<div class="invoice-grand-total"><span>Total</span><strong id="invoice-total">0.00</strong></div>
		</div>
		</section>

		<section class="invoice-section invoice-preview-section">
<div class="section-heading"><div><h3><?php echo $nimble_ltc_is_danish ? 'Forhåndsvisning' : 'Preview'; ?></h3><p class="muted small"><?php echo $nimble_ltc_is_danish ? 'Sådan ser fakturaen ud som PDF. Opdateres, mens du skriver.' : 'How the invoice will look as a PDF. Updates as you type.'; ?></p></div><button type="button" id="toggle-invoice-preview" class="secondary compact" aria-expanded="true" aria-controls="invoice-preview-frame"><?php echo $nimble_ltc_is_danish ? 'Skjul forhåndsvisning' : 'Hide preview'; ?></button></div>
<div id="invoice-preview-frame" class="preview-frame" role="button" tabindex="0" aria-label="<?php echo $nimble_ltc_is_danish ? 'Vis fakturaen i fuld størrelse' : 'View the invoice full size'; ?>"><div id="invoice-preview-paper" class="preview-paper doc-preview doc-preview-wide"></div><span class="preview-zoom-hint"><?php echo $nimble_ltc_is_danish ? 'Klik for at se i fuld størrelse' : 'Click to view full size'; ?></span></div>
</section>
<section class="invoice-section invoice-history-section">
		<div class="section-heading"><div><h3>Invoice history</h3><p class="muted small">Status changes, sends and resends.</p></div></div>
		<div id="invoice-timeline" class="timeline invoice-timeline"></div>
		</section>

		<div class="form-actions invoice-form-actions">
		<span id="invoice-save-status" class="muted small" aria-live="polite"></span>
		<div class="invoice-footer-buttons">
			<button type="button" id="delete-invoice" class="danger">Delete invoice</button>
			<button type="button" id="invoice-preview" class="secondary">View PDF</button>
			<button type="button" id="invoice-download" class="secondary" hidden>Download PDF</button>
			<button type="button" id="invoice-reopen" class="secondary" hidden><?php echo $nimble_ltc_is_danish ? 'Genåbn faktura' : 'Reopen invoice'; ?></button>
			<button type="button" id="create-credit-note" class="secondary" hidden>Create credit note</button>
			<button type="button" id="duplicate-invoice" class="secondary">Copy to new draft</button>
			<div id="invoice-draft-actions" class="invoice-draft-actions">
			<button type="submit" class="secondary" data-close="0">Save</button>
			<button type="submit" data-close="1">Save and close</button>
			</div>
			<button type="button" id="invoice-next-status" hidden></button>
		</div>
		</div>
		<p id="invoice-error" class="error" hidden></p>
	</form>
	</dialog>

	<?php
	wp_register_script( 'nimble-ltc-i18n', $assetBase . 'i18n.js', array( 'wp-i18n' ), $nimble_ltc_asset_version, array( 'strategy' => 'defer' ) );
	/*
	 * Without this, wp.i18n.__() hands the original string straight back and
	 * every frontend translation on translate.wordpress.org is decorative. No
	 * path is passed, so WordPress reads the JSON catalog it installs in
	 * WP_LANG_DIR itself - nothing is bundled, which is what the directory
	 * asks of us, and an approved translation arrives without a release.
	 */
	wp_set_script_translations( 'nimble-ltc-i18n', 'nimble-lead-to-cash' );
	if ( $nimble_ltc_faq ) {
		wp_register_script( 'nimble-ltc-faq', $assetBase . 'faq.js', array( 'nimble-ltc-i18n' ), $nimble_ltc_asset_version, array( 'strategy' => 'defer' ) );
	}
	wp_register_script( 'nimble-ltc-app', $assetBase . 'app.js', $nimble_ltc_faq ? array( 'nimble-ltc-i18n', 'nimble-ltc-faq' ) : array( 'nimble-ltc-i18n' ), $nimble_ltc_asset_version, array( 'strategy' => 'defer' ) );
	// JSON encoded with every HTML-sensitive JSON_HEX flag, so it cannot close the script element.
	wp_add_inline_script( 'nimble-ltc-i18n', 'window.NIMBLE_LTC_CONFIG = ' . $nimble_ltc_config_json . ';', 'before' );
	wp_print_scripts( array( 'nimble-ltc-app' ) );
	/**
	 * Add-ons put their own markup, styles and scripts into the app here, after
	 * the app's own script. Nothing else in the document is a supported place
	 * to hook: an add-on that matched the template path stopped working the
	 * moment another add-on wrapped it.
	 *
	 * @param string $assetBase                Where the app's own assets live.
	 * @param string $nimble_ltc_asset_version Version string for cache busting.
	 */
	do_action( 'nimble_ltc_app_footer', $assetBase, $nimble_ltc_asset_version );
	?>
</body>
</html>
