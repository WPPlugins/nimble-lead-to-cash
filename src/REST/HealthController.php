<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use WP_REST_Response;

final class HealthController {

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function health(): WP_REST_Response {
		return new WP_REST_Response( array( 'ok' => true ) );
	}
}
