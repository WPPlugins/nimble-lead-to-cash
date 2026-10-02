<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\EmailCheck;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * GET /email-check?email=... - whether an address looks deliverable, asked by
 * the app when an email field is left and again before anything is sent.
 * It only reads DNS; nothing is stored about the address.
 */
final class EmailCheckController {

	public function __construct( private readonly SessionService $sessions ) {}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/email-check',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'check' ),
				'permission_callback' => array( $this, 'canUse' ),
				'args'                => array(
					'email' => array( 'type' => 'string', 'required' => true ),
				),
			)
		);
	}

	public function check( WP_REST_Request $request ): WP_REST_Response {
		$email = mb_substr( trim( (string) $request->get_param( 'email' ) ), 0, 254 );
		return new WP_REST_Response( ( new EmailCheck() )->check( $email ) );
	}

	public function canUse(): bool|WP_Error {
		// Anyone who may use the app enters addresses - consultants included.
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_access' ) )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}
}
