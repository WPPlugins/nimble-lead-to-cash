<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\VatRegistryLookup;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Looks a company up by VAT number so the customer form can fill itself in. */
final class VatLookupController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly VatRegistryLookup $lookup
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/vat-lookup',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'canRead' ),
				'args'                => array(
					'vat_number' => array(
						'required' => true,
						'type'     => 'string',
					),
					'country'    => array(
						'required' => false,
						'type'     => 'string',
					),
				),
			)
		);
	}

	public function show( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->lookup->lookup(
				(string) $request->get_param( 'vat_number' ),
				(string) ( $request->get_param( 'country' ) ?? '' )
			),
			200
		);
	}

	/**
	 * Writing a customer is what this feeds, so it takes the write capability
	 * rather than read: a lookup reaches an external service, and only users
	 * who could enter the details by hand should be able to trigger it.
	 */
	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_manage' ) )
			? true
			: new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to look up companies.', array( 'status' => 403 ) );
	}
}
