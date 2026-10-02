<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Frontend;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Localization\Locale;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\PaymentQr;

final class AppPage {

	public function register(): void {
		add_action( 'init', array( $this, 'registerRewrite' ) );
		add_action( 'template_redirect', array( $this, 'maybeRender' ), 0 );
	}

	public function registerRewrite(): void {
		add_rewrite_rule( '^' . preg_quote( NIMBLE_LTC_APP_SLUG, '/' ) . '/?$', 'index.php?nimble_ltc_app=1', 'top' );
		add_rewrite_tag( '%nimble_ltc_app%', '1' );
	}

	public function maybeRender(): void {
		if ( ! $this->isFrontendRequest() ) {
			return;
		}

		/*
		 * Lead to Cash has a sign-in of its own - name, password, two-factor, an
		 * eight-hour session cookie and its own rate limit - and the application
		 * already falls back to that screen when there is no session. The door to
		 * the page, however, used to ask WordPress instead: no WordPress cookie
		 * meant a detour to wp-login.php, and a perfectly valid Lead to Cash
		 * session did not open it. So a phone was made to sign in twice, and the
		 * first of the two was the one nobody needed.
		 *
		 * A Lead to Cash session is now accepted on its own. When there is
		 * neither that nor a WordPress sign-in with access, the page is still
		 * served - but stripped: branding and the sign-in screen, and none of the
		 * company's figures. Signing in there reloads the page, which is served
		 * again in full.
		 */
		$sessionUser = ( new SessionService() )->currentUser();
		$locked      = ! ( $sessionUser instanceof \WP_User
			|| ( is_user_logged_in() && current_user_can( 'nimble_ltc_access' ) ) );

		/*
		 * 200, not 401. The locked page is a sign-in screen, which is a perfectly
		 * successful answer to "show me the sign-in screen"; a 401 would make the
		 * browser treat the application's own start address as a failure and can
		 * stop the phone installing it at all. Nothing private is in the page, and
		 * the noindex header below keeps it out of search results.
		 */
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'X-Robots-Tag: noindex, nofollow', true );

		$apiBase            = untrailingslashit( rest_url( 'nimble-ltc/v1' ) );
		$assetBase          = (string) apply_filters( 'nimble_ltc_frontend_asset_base', trailingslashit( NIMBLE_LTC_URL . 'frontend' ) );
		$documentBase       = untrailingslashit( home_url( '/nimble-ltc/invoices' ) );
		$appUrl             = home_url( '/' . NIMBLE_LTC_APP_SLUG . '/' );
		$manifestUrl        = add_query_arg( 'nimble_ltc_pwa', 'manifest', $appUrl );
		$serviceWorkerUrl   = add_query_arg(
			array(
				'nimble_ltc_pwa' => 'worker',
				'ver'           => NIMBLE_LTC_VERSION,
			),
			$appUrl
		);
		$serviceWorkerScope = $this->appPath();
		$companySettings    = $locked ? array() : ( new CompanySettings() )->get();
		$economic           = array(
			'locale'         => (string) ( $companySettings['locale'] ?? 'en_US' ),
			'dateLocale'     => (string) ( $companySettings['date_locale'] ?? 'en-GB' ),
			'currency'       => (string) ( $companySettings['currency'] ?? 'EUR' ),
			'vatRates'       => array_values( array_map( 'intval', (array) ( $companySettings['vat_rates'] ?? array( 0 ) ) ) ),
			'defaultVatRate' => (int) ( $companySettings['default_vat_rate'] ?? 0 ),
			'taxIdLabel'     => (string) ( $companySettings['tax_id_label'] ?? 'Tax ID' ),
		);
		// Interface language for the app is the signed-in user's personal choice
		// (falling back to the backend language), independent of the economic
		// locale above which only drives currency, VAT and document defaults.
		$currentUserId = get_current_user_id();
		$uiLocale      = Locale::frontend( $currentUserId );
		$uiLocaleChoice = Locale::sanitizeChoice( get_user_meta( $currentUserId, Locale::USER_META, true ) );
		$sendDefaults  = $locked ? array() : (array) apply_filters( 'nimble_ltc_send_defaults', array(), $companySettings );
		// Filled by a payment add-on; empty in Lead to Cash on its own.
		// Bank and MobilePay details are the company's, not a visitor's.
		$paymentQr          = $locked ? array() : PaymentQr::get();
		// Branding stays even when locked: a sign-in screen with no name on it
		// looks like the wrong website, and the name is on every document the
		// company sends anyway.
		$brandingSource     = $locked ? ( new CompanySettings() )->get() : $companySettings;
		$appBranding        = array(
			'displayName'  => (string) ( $brandingSource['display_name'] ?? 'Lead to Cash' ),
			'primaryColor' => (string) ( $brandingSource['primary_color'] ?? '#14243a' ),
			'accentColor'  => (string) ( $brandingSource['accent_color'] ?? '#d99b45' ),
		);
		$template           = (string) apply_filters( 'nimble_ltc_frontend_template', NIMBLE_LTC_DIR . 'templates/app.php' );

		if ( ! is_readable( $template ) ) {
			wp_die( esc_html__( 'The Lead to Cash frontend could not be loaded.', 'nimble-lead-to-cash' ), 'Lead to Cash', array( 'response' => 500 ) );
		}

		require $template;
		exit;
	}

	private function isFrontendRequest(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return false;
		}

		$requestUri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '/';
		$requestPath = (string) ( wp_parse_url( $requestUri, PHP_URL_PATH ) ?: '/' );
		return $this->normalizePath( $requestPath ) === $this->normalizePath( $this->appPath() );
	}

	private function normalizePath( string $path ): string {
		$path = '/' . ltrim( $path, '/' );
		return trailingslashit( $path );
	}

	private function appPath(): string {
		return (string) ( wp_parse_url( home_url( '/' . NIMBLE_LTC_APP_SLUG . '/' ), PHP_URL_PATH ) ?: '/lead-to-cash/' );
	}
}
