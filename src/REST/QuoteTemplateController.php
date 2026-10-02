<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\QuoteTemplateSettings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class QuoteTemplateController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly QuoteTemplateSettings $template
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/quote-template',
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
		return new WP_REST_Response( array( 'template' => $this->template->get() ) );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response {
		$saved = $this->template->save( (array) $request->get_json_params() );
		return new WP_REST_Response( array( 'template' => $saved ) );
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
		if ( ! $user ) {
			return SessionService::sessionExpired();
		}
		if ( ! user_can( $user, 'nimble_ltc_manage' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change the quote template.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
