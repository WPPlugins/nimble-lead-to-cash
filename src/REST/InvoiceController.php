<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\InvoiceRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class InvoiceController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly InvoiceRepository $invoices
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/invoices',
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
			'/invoices/(?P<id>[a-f0-9\-]{36})',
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
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'discard' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/transition',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'transition' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/payments',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'registerPayment' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/electronic-delivery',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'updateElectronicDelivery' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		// Where a finalised invoice is delivered, as distinct from what it says.
		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/recipient-email',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'updateRecipientEmail' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		// Which job the invoice belongs to, as distinct from what it says.
		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/job',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'updateLinkedJob' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/reopen',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'reopen' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/credit-note',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'createCreditNote' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/invoices/(?P<id>[a-f0-9\-]{36})/duplicate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'duplicate' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);


		register_rest_route(
			'nimble-ltc/v1',
			'/jobs/(?P<id>[a-f0-9\-]{36})/invoices',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'createFromJob' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/contacts/(?P<id>[a-f0-9\-]{36})/invoices',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'indexForContact' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'createFromContact' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->invoices->list(
				$request->get_param( 'contact_id' ) ? (string) $request->get_param( 'contact_id' ) : null,
				$request->get_param( 'lead_id' ) ? (string) $request->get_param( 'lead_id' ) : null
			)
		);
	}


	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$invoice = $this->invoices->create( (array) $request->get_json_params(), (int) $user?->ID );
			return new WP_REST_Response( $invoice, 201 );
		} catch ( Throwable $exception ) {
			$message      = $exception->getMessage();
			$safeMessages = array(
				'The customer was not found.',
				'The selected enquiry does not belong to this customer.',
				'The selected quote does not belong to this customer.',
				'The selected job does not belong to this customer.',
				'EAN/GLN must contain exactly 13 digits.',
				'A customer reference / att. person is required for E-invoices.',
				'The customer could not be found.',
				'The invoice draft could not be created.',
				'An invoice cannot be created from an enquiry. Win the enquiry first, then invoice the customer or the job.',
				'The job is closed. Reopen it before invoicing.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_create_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The invoice draft could not be created.',
				array( 'status' => 409 )
			);
		}
	}

	public function indexForContact( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->invoices->list( (string) $request['id'], null ) );
	}

	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$invoice = $this->invoices->getByPublicId( (string) $request['id'] );
		return $invoice === array()
			? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
			: new WP_REST_Response( $invoice );
	}

	public function createFromJob( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$invoice = $this->invoices->createFromJob( (string) $request['id'], (int) $user?->ID );
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_job_not_found', 'The job was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice, 201 );
		} catch ( Throwable $exception ) {
			/*
			 * En lukket opgave er en regel, ikke en serverfejl. Den skal kunne
			 * laeses af den, der trykkede, saa hun ved at opgaven skal aabnes
			 * igen - "fakturakladden kunne ikke oprettes" sender hende ud at
			 * lede efter noget, der ikke er i stykker.
			 */
			return 'The job is closed. Reopen it before invoicing.' === $exception->getMessage()
				? new WP_Error( 'nimble_ltc_job_closed', $exception->getMessage(), array( 'status' => 409 ) )
				: new WP_Error( 'nimble_ltc_invoice_create_failed', 'The invoice draft could not be created.', array( 'status' => 500 ) );
		}
	}

	public function createFromContact( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$invoice = $this->invoices->createFromContact( (string) $request['id'], (int) $user?->ID );
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_contact_not_found', 'The customer was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice, 201 );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_invoice_create_failed', 'The invoice draft could not be created.', array( 'status' => 500 ) );
		}
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$invoice = $this->invoices->update(
				(string) $request['id'],
				(array) $request->get_json_params(),
				(int) $user?->ID
			);
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message      = $exception->getMessage();
			$safeMessages = array(
				'Only invoice drafts can be edited.',
				'The customer name is required.',
				'The invoice date is invalid.',
				'The due date is invalid.',
				'The invoice must have between 1 and 50 lines.',
				'An invoice line is invalid.',
				'All invoice lines must have a description.',
				'The unit price is invalid.',
				'The VAT rate is invalid.',
				'The quantity is invalid.',
				'The quantity must be greater than zero.',
				'The quantity is too large.',
				'The selected job does not belong to this customer.',
				'EAN/GLN must contain exactly 13 digits.',
				'A customer reference / att. person is required for E-invoices.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_update_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The invoice draft could not be updated.',
				array( 'status' => 400 )
			);
		}
	}

	public function updateElectronicDelivery( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$params = (array) $request->get_json_params();
			$metadata = isset( $params['e_invoice'] ) && is_array( $params['e_invoice'] ) ? (array) $params['e_invoice'] : $params;
			$invoice = $this->invoices->updateElectronicDeliveryMetadata( (string) $request['id'], $metadata, (int) $user?->ID );
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message = $exception->getMessage();
			$safeMessages = array(
				'Electronic delivery details can only be updated on finalised or sent invoices.',
				'Electronic delivery of credit notes is not available yet.',
				'EAN/GLN must contain exactly 13 digits.',
				'The customer name is required.',
				'The E-invoice delivery details could not be updated.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_delivery_update_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The E-invoice delivery details could not be updated.',
				array( 'status' => 400 )
			);
		}
	}

	public function updateRecipientEmail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$params  = (array) $request->get_json_params();
			$invoice = $this->invoices->updateRecipientEmail(
				(string) $request['id'],
				(string) ( $params['customer_email'] ?? $params['email'] ?? '' ),
				(int) $user?->ID
			);
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message = $exception->getMessage();
			$safeMessages = array(
				'A draft invoice is edited through its own form.',
				'The recipient email address is invalid.',
				'The recipient email address could not be updated.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_recipient_email_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The recipient email address could not be updated.',
				array( 'status' => 400 )
			);
		}
	}

	public function updateLinkedJob( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$params  = (array) $request->get_json_params();
			$invoice = $this->invoices->updateLinkedJob(
				(string) $request['id'],
				(string) ( $params['job_id'] ?? '' ),
				(int) $user?->ID
			);
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message      = $exception->getMessage();
			$safeMessages = array(
				'A draft invoice is edited through its own form.',
				'The selected job does not belong to this customer.',
				'The job link could not be updated.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_job_link_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The job link could not be updated.',
				array( 'status' => 400 )
			);
		}
	}

	public function reopen( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$invoice = $this->invoices->reopenForEditing( (string) $request['id'], (int) $user?->ID );
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message = $exception->getMessage();
			$safeMessages = array(
				'Only a finalised, unsent invoice can be reopened.',
				'The invoice has already been sent and cannot be reopened.',
				'The invoice has already been transferred to accounting and cannot be reopened.',
				'Credit notes cannot be reopened.',
				'The invoice could not be reopened.',
			);
			return new WP_Error(
				'nimble_ltc_invoice_reopen_failed',
				in_array( $message, $safeMessages, true ) ? $message : 'The invoice could not be reopened.',
				array( 'status' => 409 )
			);
		}
	}

	/**
	 * A payment of part (or the rest) of an invoice. Unlike the paid
	 * transition, the amount comes from the person: it is what the customer
	 * actually paid, and the repository refuses anything above what is owed.
	 */
	public function registerPayment( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$params  = (array) $request->get_json_params();
		$payment = array(
			'gross_minor' => isset( $params['amount_minor'] ) && is_numeric( $params['amount_minor'] ) ? (int) $params['amount_minor'] : 0,
			'method'      => isset( $params['method'] ) && is_scalar( $params['method'] ) ? sanitize_key( (string) $params['method'] ) : 'unknown',
		);
		if ( isset( $params['fee_minor'] ) && is_numeric( $params['fee_minor'] ) ) {
			$payment['fee_minor'] = max( 0, (int) $params['fee_minor'] );
		}
		$date = isset( $params['paid_on'] ) && is_string( $params['paid_on'] ) ? sanitize_text_field( $params['paid_on'] ) : '';
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) === 1 && $date <= current_time( 'Y-m-d' ) ) {
			$payment['paid_at'] = $date;
		}
		try {
			$invoice = $this->invoices->registerPartialPayment( (string) $request['id'], $payment, (int) $this->sessions->currentUser()?->ID );
		} catch ( Throwable $exception ) {
			$safe = array(
				'A credit note cannot receive a payment.',
				'Only a finalised or sent invoice can receive a payment.',
				'Enter the amount that was paid.',
				'The amount is larger than what is still owed on the invoice.',
			);
			$message = $exception->getMessage();
			return new WP_Error( 'nimble_ltc_invoice_payment_failed', in_array( $message, $safe, true ) ? $message : 'The payment could not be recorded.', array( 'status' => 422 ) );
		}
		return $invoice === array()
			? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
			: new WP_REST_Response( $invoice );
	}

	public function transition( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user         = $this->sessions->currentUser();
			$params       = (array) $request->get_json_params();
			$userId       = (int) $user?->ID;
			$targetStatus = (string) ( $params['status'] ?? '' );

			if ( $targetStatus === 'finalized' && isset( $params['draft'] ) && is_array( $params['draft'] ) ) {
				$saved = $this->invoices->update( (string) $request['id'], (array) $params['draft'], $userId );
				if ( $saved === array() ) {
					return new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) );
				}
			}

			/*
			 * A browser may answer how the invoice was paid and what it cost.
			 * It may not say how much was paid, in what currency, on what date,
			 * through which provider or under which idempotency key - those are
			 * the invoice's own facts, and a caller that could set them could
			 * put a payment in the books for an amount nobody paid. Gateways
			 * legitimately supply all of that, but they call the repository
			 * directly and never pass through here.
			 */
			$payment = array();
			if ( isset( $params['payment'] ) && is_array( $params['payment'] ) ) {
				$supplied = (array) $params['payment'];
				if ( isset( $supplied['method'] ) && is_scalar( $supplied['method'] ) ) {
					$payment['method'] = sanitize_key( (string) $supplied['method'] );
				}
				if ( isset( $supplied['fee_minor'] ) && is_numeric( $supplied['fee_minor'] ) ) {
					$payment['fee_minor'] = max( 0, (int) $supplied['fee_minor'] );
				}
			}
			$invoice = $this->invoices->transition(
				(string) $request['id'],
				$targetStatus,
				$userId,
				$payment
			);
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice );
		} catch ( Throwable $exception ) {
			$message      = $exception->getMessage();
			$safeMessages = array(
				'The selected invoice status is invalid.',
				'The invoice must follow the draft, finalised, sent and paid sequence.',
				'The customer name is required.',
				'The billing address is required before finalising.',
				'The invoice date is invalid.',
				'The due date is invalid.',
				'The due date cannot be earlier than the invoice date.',
				'The invoice must have between 1 and 50 lines.',
				'All invoice lines must have a description.',
				'The invoice total must be greater than zero.',
				'The original invoice is missing from the credit note.',
				'The credit note exceeds the remaining invoice amount.',
				'The invoice is missing an invoice number.',
				'The invoice number could not be reserved. Try again.',
				'The invoice changed while it was being finalised. Reload it and try again.',
				'Only invoice drafts can be edited.',
				'An invoice line is invalid.',
				'The unit is invalid.',
				'The unit price is invalid.',
				'The VAT rate is invalid.',
				'The quantity is invalid.',
				'The quantity must be greater than zero.',
				'The quantity is too large.',
				'The selected job does not belong to this customer.',
				'EAN/GLN must contain exactly 13 digits.',
				'A customer reference / att. person is required for E-invoices.',
			);
			$isSafe       = in_array( $message, $safeMessages, true )
				|| str_starts_with( $message, 'Company settings are incomplete.' );
			return new WP_Error(
				'nimble_ltc_invoice_transition_failed',
				$isSafe ? $message : 'The invoice status could not be updated.',
				array( 'status' => 409 )
			);
		}
	}

	public function createCreditNote( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user = $this->sessions->currentUser();
			$creditNote = $this->invoices->createCreditNote( (string) $request['id'], (int) $user?->ID );
			return $creditNote === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $creditNote, 201 );
		} catch ( Throwable $exception ) {
			$message = $exception->getMessage();
			$safe = array( 'Only sent invoices can be credited.', 'A credit note cannot be credited again.' );
			return new WP_Error(
				'nimble_ltc_credit_note_create_failed',
				in_array( $message, $safe, true ) ? $message : 'The credit note could not be created.',
				array( 'status' => 409 )
			);
		}
	}

	public function duplicate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$invoice = $this->invoices->duplicate( (string) $request['id'], (int) $user?->ID );
			return $invoice === array()
				? new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) )
				: new WP_REST_Response( $invoice, 201 );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_invoice_duplicate_failed', 'The invoice could not be duplicated.', array( 'status' => 500 ) );
		}
	}


	public function discard( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user    = $this->sessions->currentUser();
			$deleted = $this->invoices->discardPristineDraft( (string) $request['id'], (int) $user?->ID );
			return $deleted
				? new WP_REST_Response( null, 204 )
				: new WP_Error( 'nimble_ltc_invoice_not_found', 'The invoice was not found.', array( 'status' => 404 ) );
		} catch ( Throwable $exception ) {
			return new WP_Error(
				'nimble_ltc_invoice_discard_failed',
				$exception->getMessage() === 'Only an untouched invoice draft can be removed automatically.'
					? $exception->getMessage()
					: 'The invoice draft could not be removed.',
				array( 'status' => 409 )
			);
		}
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
		return ( $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' ) )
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
		if ( ! user_can( $user, 'nimble_ltc_manage' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change data.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
