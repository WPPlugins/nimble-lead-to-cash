<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\PriceCatalogRepository;
use NimblePlugins\LeadToCash\Services\PriceCatalogImportParser;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The price catalog holds no personal or encrypted data, so reading it only
 * requires nimble_ltc_access (unlike most Lead to Cash data, which also
 * requires nimble_ltc_decrypt).
 */
final class PriceCatalogController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly PriceCatalogRepository $catalog,
		private readonly PriceCatalogImportParser $importParser
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/price-catalog',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/price-catalog/reorder',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reorder' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/price-catalog/import',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'import' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/price-catalog/clear',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'clear' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/price-catalog/(?P<id>[a-f0-9\-]{36})',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		$includeInactive = (bool) $request->get_param( 'include_inactive' );
		return new WP_REST_Response( array( 'items' => $this->catalog->list( $includeInactive ) ) );
	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$item = $this->catalog->create( (array) $request->get_json_params() );
			return new WP_REST_Response( array( 'item' => $item ), 201 );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_price_catalog_create_failed', $exception->getMessage(), array( 'status' => 400 ) );
		}
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$item = $this->catalog->update( (string) $request['id'], (array) $request->get_json_params() );
			if ( $item === array() ) {
				return new WP_Error( 'nimble_ltc_price_catalog_not_found', 'The price catalog item was not found.', array( 'status' => 404 ) );
			}
			return new WP_REST_Response( array( 'item' => $item ) );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_price_catalog_update_failed', $exception->getMessage(), array( 'status' => 400 ) );
		}
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$ok = $this->catalog->delete( (string) $request['id'] );
		if ( ! $ok ) {
			return new WP_Error( 'nimble_ltc_price_catalog_not_found', 'The price catalog item was not found.', array( 'status' => 404 ) );
		}
		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public function reorder( WP_REST_Request $request ): WP_REST_Response {
		$ids = (array) ( $request->get_json_params()['ids'] ?? array() );
		$this->catalog->reorder( array_map( 'strval', $ids ) );
		return new WP_REST_Response( array( 'items' => $this->catalog->list( true ) ) );
	}

	/**
	 * Replaces the whole price catalog with the rows parsed from the
	 * uploaded file (CSV, TXT, JSON, XML or XLSX).
	 */
	public function import( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$files = $request->get_file_params();
			$rows  = $this->importParser->parse( (array) ( $files['file'] ?? array() ) );
			$items = $this->catalog->replaceAll( $rows );
			return new WP_REST_Response( array( 'items' => $items, 'imported' => count( $rows ) ) );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_price_catalog_import_failed', $exception->getMessage(), array( 'status' => 400 ) );
		}
	}

	/** Empties the price catalog entirely (soft delete, same as a single-item delete). */
	public function clear(): WP_REST_Response {
		$removed = $this->catalog->clear();
		return new WP_REST_Response( array( 'items' => array(), 'removed' => $removed ) );
	}

	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_access' ) )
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
		if ( ! user_can( $user, 'nimble_ltc_manage' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change the price catalog.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
