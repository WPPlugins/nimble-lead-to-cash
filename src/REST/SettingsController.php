<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\AccessRole;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class SettingsController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly CompanySettings $settings,
		private readonly ResponsibilityRepository $responsibilities
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function show(): WP_REST_Response {
		return new WP_REST_Response( $this->payload( $this->settings->get() ) );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response {
		$raw   = (array) $request->get_json_params();
		$saved = $this->settings->save( $raw );
		return new WP_REST_Response( $this->payload( $saved ) );
	}

	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' ) )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();
		/*
		 * The company's settings belong to administrators.
		 *
		 * The manage capability is not the line here: every Lead to Cash user
		 * is granted it, including the ones whose role is "user", so on its own
		 * it would let any employee change invoice numbering, the sender
		 * identity, VAT and the accounting connection from their own session.
		 * Hiding the panels in the interface is a convenience; this is the
		 * boundary.
		 */
		if ( ! $user ) {
			return SessionService::sessionExpired();
		}
		if ( ! user_can( $user, 'nimble_ltc_manage' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) || ! AccessRole::isAdmin( $user ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change settings.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	/**
	 * The keys a restricted user is allowed to receive.
	 *
	 * The application needs a little of the company record to render at all -
	 * what currency amounts are in, how dates are written, what the company is
	 * called and which colours to draw. Everything else in this object is the
	 * business: invoice numbering, the sender identity and its credentials, VAT
	 * registration, the accounting connection, the payment details. An
	 * allowlist rather than a blocklist, so a key added later is withheld until
	 * somebody decides it is safe.
	 */
	private const PUBLIC_KEYS = array(
		'company_name',
		'locale',
		'currency',
		'date_format',
		'brand_primary_color',
		'brand_accent_color',
		'brand_logo_url',
	);

	/** @param array<string,string> $settings @return array<string,mixed> */
	private function payload( array $settings ): array {
		if ( AccessScope::restrictedNow() ) {
			return array(
				'settings'                    => array_intersect_key( $settings, array_flip( self::PUBLIC_KEYS ) ),
				'missing_for_invoice'         => array(),
				'missing_for_sending'         => array(),
				'plugin_version'              => NIMBLE_LTC_VERSION,
				'database_version'            => '',
				'available_smtp_accounts'     => array(),
				'available_responsible_users' => array(),
			);
		}

		return array(
			'settings'                => $settings,
			'missing_for_invoice'     => $this->settings->missingForInvoice(),
			'missing_for_sending'     => $this->settings->missingForSending(),
			'plugin_version'          => NIMBLE_LTC_VERSION,
			'database_version'        => (string) get_option( 'nimble_ltc_db_version' ),
			'available_smtp_accounts' => apply_filters( 'nimble_ltc_available_smtp_accounts', array(), (int) get_current_user_id() ),
			'available_responsible_users' => $this->responsibilities->availableUsers(),
		);
	}
}
