<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lead workflow uses plugin-owned custom tables and requires current transactional state.
use NimblePlugins\LeadToCash\Auth\AccessPolicy;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\DuplicateCustomerException;
use NimblePlugins\LeadToCash\Repositories\EventRepository;
use NimblePlugins\LeadToCash\Repositories\LeadRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class LeadController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly LeadRepository $leads,
		private readonly EventRepository $events
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/lead-actions/overdue',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'overdueActions' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/leads',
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
			'/leads/(?P<id>[a-f0-9\-]{36})',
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

		register_rest_route(
			'nimble-ltc/v1',
			'/leads/(?P<id>[a-f0-9\-]{36})/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'addEvent' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/leads/(?P<id>[a-f0-9\-]{36})/actions',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'createAction' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/leads/(?P<id>[a-f0-9\-]{36})/actions/(?P<action_id>[a-f0-9\-]{36})',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'updateAction' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'deleteAction' ),
					'permission_callback' => array( $this, 'canDelete' ),
				),
			)
		);
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->leads->list(
				(int) ( $request->get_param( 'page' ) ?: 1 ),
				(int) ( $request->get_param( 'per_page' ) ?: 25 ),
				$request->get_param( 'status' ) ? (string) $request->get_param( 'status' ) : null,
				filter_var( $request->get_param( 'archived' ), FILTER_VALIDATE_BOOLEAN )
			)
		);
	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$lead = $this->leads->create( (array) $request->get_json_params(), (int) $user?->ID );
			return new WP_REST_Response( $lead, 201 );
		} catch ( DuplicateCustomerException $exception ) {
			return new WP_Error(
				'nimble_ltc_duplicate_customer',
				'A customer with this contact information already exists.',
				array(
					'status'              => 409,
					'customer_public_id'  => $exception->customerPublicId,
					'customer_name'       => $exception->customerName,
					'matched_field'       => $exception->matchedField,
					'matched_value'       => $exception->matchedValue,
					'match_kind'          => $exception->kind,
				)
			);
		} catch ( Throwable $exception ) {
			/*
			 * A date the user typed is the user's mistake to see, not a 500
			 * that tells them nothing. Both messages are constants on the
			 * repository, so this list cannot drift from what it throws.
			 */
			$safe = array(
				'At least one responsible user is required.',
				'The responsible users could not be saved.',
				LeadRepository::RECEIVED_AT_INVALID,
				LeadRepository::RECEIVED_AT_FUTURE,
			);
			if ( in_array( $exception->getMessage(), $safe, true ) ) {
				return new WP_Error( 'nimble_ltc_responsibility_invalid', $exception->getMessage(), array( 'status' => 400 ) );
			}
			return new WP_Error( 'nimble_ltc_create_failed', 'The enquiry could not be saved.', array( 'status' => 500 ) );
		}
	}

	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$lead = $this->leads->getByPublicId( (string) $request['id'] );
		return $lead === array()
			? new WP_Error( 'nimble_ltc_not_found', 'The enquiry was not found.', array( 'status' => 404 ) )
			: new WP_REST_Response( $lead );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$lead = $this->leads->update( (string) $request['id'], (array) $request->get_json_params(), (int) $user?->ID );
			return $lead === array()
				? new WP_Error( 'nimble_ltc_not_found', 'The enquiry was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $lead );
		} catch ( Throwable $exception ) {
			/*
			 * A date the user typed is the user's mistake to see, not a 500
			 * that tells them nothing. Both messages are constants on the
			 * repository, so this list cannot drift from what it throws.
			 */
			$safe = array(
				'At least one responsible user is required.',
				'The responsible users could not be saved.',
				LeadRepository::RECEIVED_AT_INVALID,
				LeadRepository::RECEIVED_AT_FUTURE,
			);
			if ( in_array( $exception->getMessage(), $safe, true ) ) {
				return new WP_Error( 'nimble_ltc_responsibility_invalid', $exception->getMessage(), array( 'status' => 400 ) );
			}
			return new WP_Error( 'nimble_ltc_update_failed', 'The enquiry could not be updated.', array( 'status' => 500 ) );
		}
	}

	public function addEvent( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$publicId = (string) $request['id'];
		$lead     = $this->leads->getByPublicId( $publicId );
		if ( $lead === array() ) {
			return new WP_Error( 'nimble_ltc_not_found', 'The enquiry was not found.', array( 'status' => 404 ) );
		}

		$payload = (array) $request->get_json_params();
		if ( ! empty( $payload['is_action'] ) ) {
			return $this->createAction( $request );
		}

		$note = sanitize_textarea_field( (string) ( $payload['note'] ?? '' ) );
		if ( trim( $note ) === '' ) {
			return new WP_Error( 'nimble_ltc_empty_note', 'The note must not be empty.', array( 'status' => 400 ) );
		}

		try {
			$user = $this->sessions->currentUser();
			$this->events->add( 'lead', $this->resolveInternalalLeadId( $publicId ), 'note_added', array( 'note' => $note ), (int) $user?->ID );
			return new WP_REST_Response( $this->leads->getByPublicId( $publicId ), 201 );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_note_failed', 'The note could not be saved.', array( 'status' => 500 ) );
		}
	}

	public function createAction( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$lead = $this->leads->createAction( (string) $request['id'], (array) $request->get_json_params(), (int) $user?->ID );
			return $lead === array()
				? new WP_Error( 'nimble_ltc_not_found', 'The enquiry was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $lead, 201 );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_action_create_failed', $exception->getMessage() ?: 'The action could not be saved.', array( 'status' => 400 ) );
		}
	}

	public function updateAction( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$lead = $this->leads->updateAction( (string) $request['id'], (string) $request['action_id'], (array) $request->get_json_params(), (int) $user?->ID );
			return $lead === array()
				? new WP_Error( 'nimble_ltc_action_not_found', 'The action was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $lead );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_action_update_failed', $exception->getMessage() ?: 'The action could not be updated.', array( 'status' => 400 ) );
		}
	}

	/** The signed-in user's overdue next actions - the ones nobody has said anything about. */
	public function overdueActions(): WP_REST_Response {
		$user = $this->sessions->currentUser();
		return new WP_REST_Response( array( 'items' => $this->leads->overdueActionsForUser( (int) $user?->ID ) ) );
	}

	public function deleteAction( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$lead = $this->leads->deleteAction( (string) $request['id'], (string) $request['action_id'], (int) $user?->ID );
			return $lead === array()
				? new WP_Error( 'nimble_ltc_action_not_found', 'The action was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $lead );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_action_delete_failed', $exception->getMessage() ?: 'The action could not be deleted.', array( 'status' => 400 ) );
		}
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
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	private function resolveInternalalLeadId( string $publicId ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}nimble_ltc_leads WHERE public_id = %s AND company_id = 1",
				$publicId
			)
		);
	}

	/**
	 * Sletning er sit eget spoergsmaal.
	 *
	 * At maatte rette en post er ikke det samme som at maatte fjerne den. Tims
	 * regel 27-11-2026: administratorens overblik er altid sandheden, saa en
	 * tildelt bruger kan arbejde paa sine sager uden at kunne fjerne det, som
	 * overblikket er regnet paa.
	 *
	 * Spoerges foer haandteringen, og det er med vilje: en fjernet naeste handling faar henvendelsen til at forsvinde fra "forfaldne opfoelgninger" paa alles hovedside.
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
