<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\TermsDocument;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Upload and removal of the company's terms of trade PDF.
 *
 * The written terms live in the ordinary settings payload; only the file needs
 * its own route, because a multipart upload cannot ride along in the settings
 * JSON body.
 */
final class TermsController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly TermsDocument $document
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/settings/terms-document',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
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

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$files = $request->get_file_params();
		$file  = is_array( $files['file'] ?? null ) ? $files['file'] : array();
		if ( $file === array() ) {
			return new WP_Error( 'nimble_ltc_no_file', 'No file was received.', array( 'status' => 400 ) );
		}

		try {
			$stored = $this->document->store( $file );
			return new WP_REST_Response( array( 'terms_document' => $stored ), 201 );
		} catch ( Throwable $exception ) {
			// These messages describe what the user did and are safe to show.
			$safe = array(
				'The upload was not received correctly.',
				'The terms of trade may not exceed 5 MB.',
				'The terms of trade must be a PDF.',
			);
			if ( in_array( $exception->getMessage(), $safe, true ) ) {
				return new WP_Error( 'nimble_ltc_upload_invalid', $exception->getMessage(), array( 'status' => 400 ) );
			}

			return new WP_Error( 'nimble_ltc_upload_failed', 'The terms of trade could not be saved.', array( 'status' => 500 ) );
		}
	}

	public function delete(): WP_REST_Response|WP_Error {
		try {
			$this->document->remove();
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_delete_failed', 'The terms of trade could not be removed.', array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'deleted' => true ) );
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
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change data.', array( 'status' => 403 ) );
		}

		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'The request could not be verified.', array( 'status' => 403 ) );
	}
}
