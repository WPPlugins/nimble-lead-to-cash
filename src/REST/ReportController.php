<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\ReportRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ReportController {

	public function __construct( private readonly SessionService $sessions, private readonly ReportRepository $reports ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/reports',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		); }
	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->reports->get( sanitize_text_field( (string) $request->get_param( 'from' ) ), sanitize_text_field( (string) $request->get_param( 'to' ) ) ) ); }
	public function canRead(): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$u = $this->sessions->currentUser();
		return $u && user_can( $u, 'nimble_ltc_access' ) && user_can( $u, 'nimble_ltc_decrypt' ) ? true : new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) ); }
}
