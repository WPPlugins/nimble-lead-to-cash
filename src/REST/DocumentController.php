<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessPolicy;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\DocumentRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Documents the user brings themselves, filed on an enquiry or a customer. */
final class DocumentController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly DocumentRepository $documents
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/documents',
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
			'/documents/(?P<id>[a-f0-9\-]{36})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => array( $this, 'canDelete' ),
			)
		);
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		$leadId     = sanitize_text_field( (string) ( $request->get_param( 'lead_id' ) ?? '' ) );
		$customerId = sanitize_text_field( (string) ( $request->get_param( 'customer_id' ) ?? '' ) );

		$items = $leadId !== ''
			? $this->documents->listForLead( $leadId )
			: ( $customerId !== '' ? $this->documents->listForCustomer( $customerId ) : array() );

		return new WP_REST_Response( array( 'items' => $items ) );
	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$files = $request->get_file_params();
		$file  = is_array( $files['file'] ?? null ) ? $files['file'] : array();
		if ( $file === array() ) {
			return new WP_Error( 'nimble_ltc_no_file', 'No file was received.', array( 'status' => 400 ) );
		}

		try {
			$user     = $this->sessions->currentUser();
			$document = $this->documents->upload(
				$file,
				sanitize_text_field( (string) ( $request->get_param( 'lead_id' ) ?? '' ) ),
				sanitize_text_field( (string) ( $request->get_param( 'customer_id' ) ?? '' ) ),
				sanitize_key( (string) ( $request->get_param( 'kind' ) ?? 'other' ) ),
				(int) $user?->ID
			);

			return new WP_REST_Response( array( 'document' => $document ), 201 );
		} catch ( Throwable $exception ) {
			// These messages describe what the user did and are safe to show.
			$safe = array(
				'The upload was not received correctly.',
				'The document may not exceed 10 MB.',
				'The file type is not allowed.',
				'The file type and extension do not match.',
				'The enquiry was not found.',
				'The customer was not found.',
				'The document needs an enquiry or a customer.',
			);
			if ( in_array( $exception->getMessage(), $safe, true ) ) {
				return new WP_Error( 'nimble_ltc_upload_invalid', $exception->getMessage(), array( 'status' => 400 ) );
			}

			return new WP_Error( 'nimble_ltc_upload_failed', 'The document could not be saved.', array( 'status' => 500 ) );
		}
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->documents->remove( (string) $request['id'] )
			? new WP_REST_Response( array( 'deleted' => true ) )
			: new WP_Error( 'nimble_ltc_not_found', 'The document was not found.', array( 'status' => 404 ) );
	}

	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' ) )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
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

	/**
	 * Sletning er sit eget spoergsmaal.
	 *
	 * At maatte rette en post er ikke det samme som at maatte fjerne den. Tims
	 * regel 27-11-2026: administratorens overblik er altid sandheden, saa en
	 * tildelt bruger kan arbejde paa sine sager uden at kunne fjerne det, som
	 * overblikket er regnet paa.
	 *
	 * Spoerges foer haandteringen, og det er med vilje: DocumentRepository::remove() sletter paa et offentligt id alene og efterproever ikke tildelingen.
	 */
	public function canDelete( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->canWrite( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		return AccessPolicy::deletesRecords( $this->sessions->currentUser() )
			? true
			: new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to delete data.', array( 'status' => 403 ) );
	}

}
