<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\CompletedRepository;
use WP_Error;
use WP_REST_Response;

final class CompletedController {

	public function __construct( private readonly SessionService $sessions, private readonly CompletedRepository $completed ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/completed',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
	}
	public function index(): WP_REST_Response {
		return new WP_REST_Response( $this->completed->list() ); }
	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' )
			? true : new WP_Error( 'unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}
}
