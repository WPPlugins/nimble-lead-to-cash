<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\AuditRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AuditController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly AuditRepository $repository
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/audit-log',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->repository->list( $request->get_params() ) );
	}

	public function canRead(): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();
		return $user && user_can( $user, 'nimble_ltc_manage' ) && user_can( $user, 'nimble_ltc_decrypt' )
			? true
			: new WP_Error( 'nimble_ltc_audit_forbidden', 'Only Lead to Cash managers can access the log.', array( 'status' => 403 ) );
	}
}
