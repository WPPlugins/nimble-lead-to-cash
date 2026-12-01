<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\ContactRepository;
use NimblePlugins\LeadToCash\Repositories\DuplicateCustomerException;
use NimblePlugins\LeadToCash\Repositories\EventRepository;
use NimblePlugins\LeadToCash\Repositories\LeadRepository;
use NimblePlugins\LeadToCash\Repositories\InvoiceRepository;
use NimblePlugins\LeadToCash\Repositories\JobRepository;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

final class CustomerController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly ContactRepository $contacts,
		private readonly LeadRepository $leads,
		private readonly EventRepository $events,
		private readonly InvoiceRepository $invoices,
		private readonly JobRepository $jobs,
		private readonly ResponsibilityRepository $responsibilities
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/customers',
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
			'/customers/(?P<id>[a-f0-9\-]{36})',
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

		/*
		 * En note paa kunden selv. Henvendelsen har haft sit notefelt hele
		 * tiden, men den forsvinder ud af synsfeltet, naar den er vundet - og
		 * saa var der ingen steder at skrive, hvad der blev aftalt bagefter.
		 * Noten hoerer til kontakten, ikke til en af dens henvendelser, og den
		 * staar i den samme aktivitetshistorik som alt det oevrige.
		 */
		register_rest_route(
			'nimble-ltc/v1',
			'/customers/(?P<id>[a-f0-9\-]{36})/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'addEvent' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/customers/(?P<id>[a-f0-9\-]{36})/undo-conversion',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'undoConversion' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

	}

	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$user     = $this->sessions->currentUser();
			$customer = $this->contacts->createCustomer( (array) $request->get_json_params(), (int) $user?->ID );
			$this->events->add(
				'contact',
				$this->contacts->internalIdByPublicId( (string) ( $customer['public_id'] ?? '' ) ),
				'customer_created',
				array(),
				(int) $user?->ID
			);

			return new WP_REST_Response( array( 'customer' => $customer ), 201 );
		} catch ( DuplicateCustomerException $exception ) {
			return new WP_Error(
				'nimble_ltc_duplicate_customer',
				'A customer with this contact information already exists.',
				array(
					'status'             => 409,
					'customer_public_id' => $exception->customerPublicId,
					'customer_name'      => $exception->customerName,
					'matched_field'      => $exception->matchedField,
					'matched_value'      => $exception->matchedValue,
				)
			);
		} catch ( Throwable $exception ) {
			if ( $exception->getMessage() === 'The customer name is required.' ) {
				return new WP_Error( 'nimble_ltc_customer_invalid', $exception->getMessage(), array( 'status' => 400 ) );
			}
			return new WP_Error( 'nimble_ltc_create_failed', 'The customer could not be saved.', array( 'status' => 500 ) );
		}
	}

	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			$this->contacts->listCustomers(
				(int) ( $request->get_param( 'page' ) ?: 1 ),
				(int) ( $request->get_param( 'per_page' ) ?: 100 ),
				sanitize_text_field( (string) ( $request->get_param( 'search' ) ?: '' ) ),
				sanitize_key( (string) ( $request->get_param( 'sort_by' ) ?: 'last_activity' ) ),
				sanitize_key( (string) ( $request->get_param( 'sort_dir' ) ?: 'desc' ) )
			)
		);
	}

	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$contact = $this->contacts->getByPublicId( (string) $request['id'] );
		if ( $contact === array() || (string) ( $contact['status'] ?? '' ) !== 'customer' ) {
			return new WP_Error( 'nimble_ltc_customer_not_found', 'The customer was not found.', array( 'status' => 404 ) );
		}

		$customerId    = (string) $request['id'];
		$leads         = $this->leads->listByContactPublicId( $customerId );
		$actions       = $this->leads->listActionsByContactPublicId( $customerId );
		$jobs          = $this->jobs->listByContactPublicId( $customerId );
		$relatedIds    = $this->contacts->relatedInternalIdsByPublicId( $customerId );
		$timeline      = $this->events->timelineForContact( $this->contacts->internalIdByPublicId( $customerId ) );
		/*
		 * The customer record is reachable by a consultant - they need the
		 * address and the telephone number to do the work - but the invoice
		 * history is not, and neither are the totals derived from it. The
		 * invoice repository is company-wide by design, so the list is simply
		 * never fetched rather than fetched and then filtered.
		 */
		$invoiceItems = array();
		if ( ! AccessScope::restrictedNow() ) {
			/*
			 * This customer's own invoices. The same people are often a customer
			 * twice on purpose - privately and through their company - and those
			 * are two sets of books. Mixing them would put the company's
			 * outstanding balance on the private card. The related customers are
			 * listed separately so the card can point at them instead.
			 */
			$invoiceResult = $this->invoices->list( $customerId, null );
			$invoiceItems  = is_array( $invoiceResult['items'] ?? null ) ? $invoiceResult['items'] : array();
			$invoiceItems  = apply_filters( 'nimble_ltc_customer_invoices', $invoiceItems, $customerId );
		}
		return new WP_REST_Response( $this->payload( $contact, $leads, $jobs, is_array( $invoiceItems ) ? $invoiceItems : array(), $actions, $timeline, $this->responsibilities->usersForContacts( $relatedIds ), $this->relatedCustomers( $relatedIds, $customerId ) ) );
	}

	public function addEvent( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$contact = $this->contacts->getByPublicId( (string) $request['id'] );
		if ( $contact === array() || (string) ( $contact['status'] ?? '' ) !== 'customer' ) {
			return new WP_Error( 'nimble_ltc_customer_not_found', 'The customer was not found.', array( 'status' => 404 ) );
		}

		$note = sanitize_textarea_field( (string) ( ( (array) $request->get_json_params() )['note'] ?? '' ) );
		if ( trim( $note ) === '' ) {
			return new WP_Error( 'nimble_ltc_empty_note', 'The note must not be empty.', array( 'status' => 400 ) );
		}

		try {
			$user = $this->sessions->currentUser();
			$this->events->add(
				'contact',
				$this->contacts->internalIdByPublicId( (string) $request['id'] ),
				'note_added',
				array( 'note' => $note ),
				(int) $user?->ID
			);
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_note_failed', 'The note could not be saved.', array( 'status' => 500 ) );
		}

		// Hele kortet tilbage, saa noten staar i historikken med det samme.
		return $this->show( $request );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$before = $this->contacts->getByPublicId( (string) $request['id'] );
			if ( $before === array() || (string) ( $before['status'] ?? '' ) !== 'customer' ) {
				return new WP_Error( 'nimble_ltc_customer_not_found', 'The customer was not found.', array( 'status' => 404 ) );
			}

			$changes = (array) $request->get_json_params();

			/*
			 * En kunde kan ikke lukkes med aabne opgaver.
			 *
			 * Det var en bekraeftelse foer, med den begrundelse at en opgave
			 * kunne afvente oprydning. Det holdt ikke: tallene regner nu med,
			 * at en lukket kunde ikke har levende arbejde - budgetter og
			 * estimater paa hende taeller ingen steder - saa en aaben opgave
			 * bag en lukket kunde er arbejde, ingen kan se vaerdien af.
			 *
			 * Sammen med spaerringen i JobRepository::create() holder det
			 * invarianten hele vejen rundt: intet aabent arbejde kan lukkes
			 * inde, og intet nyt kan laegges derind bagefter.
			 *
			 * De aabne opgaver gives stadig med tilbage, saa beskeden kan
			 * naevne dem i stedet for at sende nogen ud at lede.
			 */
			if ( ( (string) ( $changes['engagement_status'] ?? '' ) === 'completed' )
				&& ( (string) ( $before['engagement_status'] ?? 'active' ) !== 'completed' ) ) {
				$openJobs = $this->jobs->openJobsForContact( $this->contacts->internalIdByPublicId( (string) $request['id'] ) );
				if ( $openJobs !== array() ) {
					return new WP_Error(
						'customer_open_jobs',
						'The customer has open jobs. Close them before completing the customer.',
						array( 'status' => 409, 'open_jobs' => $openJobs )
					);
				}
			}

			/*
			 * Den ansvarlige saettes paa kundens arbejde, ikke paa kunden.
			 * Kundens eget felt er aflaest af sagerne og ville blive regnet
			 * væk igen; skaermen har spurgt, foer den sender listen med.
			 */
			$responsibleWork = null;
			if ( array_key_exists( 'responsible_user_ids', $changes ) ) {
				$userIds = $this->responsibilities->normalizeUserIds( $changes['responsible_user_ids'], 0, true );
				$responsibleWork = $this->responsibilities->applyToContactWork(
					$this->contacts->internalIdByPublicId( (string) $request['id'] ),
					$userIds
				);
				unset( $changes['responsible_user_ids'] );
			}

			$after         = $this->contacts->updateByPublicId( (string) $request['id'], $changes );
			$changedFields = array();
			foreach ( array_merge( ContactPii::fields(), array( 'engagement_status', 'excluded_from_figures' ) ) as $field ) {
				if ( ( $before[ $field ] ?? '' ) !== ( $after[ $field ] ?? '' ) ) {
					$changedFields[] = $field;
				}
			}
			if ( $changedFields !== array() ) {
				$user = $this->sessions->currentUser();
				$this->events->add(
					'contact',
					$this->contacts->internalIdByPublicId( (string) $request['id'] ),
					'customer_updated',
					array(
						'fields' => $changedFields,
					),
					(int) $user?->ID
				);
			}

			/*
			 * Hvor mange sager, der skiftede haender, staar i historikken. Et
			 * ansvarsskift flytter ogsaa, hvem der kan se dem, og saa skal det
			 * kunne laeses bagefter, hvad der blev flyttet.
			 */
			if ( is_array( $responsibleWork ) && ( $responsibleWork['leads'] > 0 || $responsibleWork['jobs'] > 0 ) ) {
				$user = $this->sessions->currentUser();
				$this->events->add(
					'contact',
					$this->contacts->internalIdByPublicId( (string) $request['id'] ),
					'responsible_changed',
					$responsibleWork,
					(int) $user?->ID
				);
			}

			if ( (bool) $request->get_param( 'compact' ) ) {
				return new WP_REST_Response( array( 'customer' => $after ) );
			}

			$customerId    = (string) $request['id'];
			$leads         = $this->leads->listByContactPublicId( $customerId );
			$actions       = $this->leads->listActionsByContactPublicId( $customerId );
			$jobs          = $this->jobs->listByContactPublicId( $customerId );
			$relatedIds    = $this->contacts->relatedInternalIdsByPublicId( $customerId );
			$timeline      = $this->events->timelineForContact( $this->contacts->internalIdByPublicId( $customerId ) );
			// Same reasoning as show(): the invoice history is not a consultant's.
			$invoiceItems = array();
			if ( ! AccessScope::restrictedNow() ) {
				$invoiceResult = $this->invoices->list( $customerId, null );
				$invoiceItems  = is_array( $invoiceResult['items'] ?? null ) ? $invoiceResult['items'] : array();
				$invoiceItems  = apply_filters( 'nimble_ltc_customer_invoices', $invoiceItems, $customerId );
			}
			return new WP_REST_Response( $this->payload( $after, $leads, $jobs, is_array( $invoiceItems ) ? $invoiceItems : array(), $actions, $timeline, $this->responsibilities->usersForContacts( $relatedIds ), $this->relatedCustomers( $relatedIds, $customerId ) ) );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_customer_update_failed', 'The customer could not be updated.', array( 'status' => 500 ) );
		}
	}

	public function undoConversion( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$customerId = (string) $request['id'];
			$contact = $this->contacts->getByPublicId( $customerId );
			if ( $contact === array() || (string) ( $contact['status'] ?? '' ) !== 'customer' ) {
				return new WP_Error( 'nimble_ltc_customer_not_found', 'The customer was not found.', array( 'status' => 404 ) );
			}
			$leads = $this->leads->listByContactPublicId( $customerId );
			$jobs = $this->jobs->listByContactPublicId( $customerId );
			$invoiceResult = $this->invoices->list( $customerId, null );
			$invoices = is_array( $invoiceResult['items'] ?? null ) ? $invoiceResult['items'] : array();
			$lockedInvoice = array_filter( $invoices, static fn ( array $invoice ): bool => in_array( (string) ( $invoice['status'] ?? '' ), array( 'sent', 'paid' ), true ) );
			if ( count( $leads ) !== 1 || (string) ( $leads[0]['status'] ?? '' ) !== 'won' || $jobs !== array() || $lockedInvoice !== array() ) {
				return new WP_Error( 'nimble_ltc_conversion_locked', 'The customer conversion can no longer be reverted because related work or invoicing exists.', array( 'status' => 409 ) );
			}
			$leadPublicId = (string) ( $leads[0]['public_id'] ?? '' );
			$leadId = $this->leads->internalIdByPublicId( $leadPublicId );
			$previousStatus = 'followup';
			foreach ( $this->events->timeline( 'lead', $leadId ) as $event ) {
				$payload = is_array( $event['payload'] ?? null ) ? $event['payload'] : array();
				if ( (string) ( $event['event_type'] ?? '' ) === 'status_changed' && (string) ( $payload['to'] ?? '' ) === 'won' ) {
					$candidate = sanitize_key( (string) ( $payload['from'] ?? '' ) );
					if ( $candidate !== '' && ! in_array( $candidate, LeadRepository::CLOSED_STATUSES, true ) ) {
						$previousStatus = $candidate;
					}
					break;
				}
			}
			$user = $this->sessions->currentUser();
			global $wpdb;
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The lead/contact/event changes must be atomic.
			try {
				$lead = $this->leads->update( $leadPublicId, array( 'status' => $previousStatus, 'archived' => false ), (int) $user?->ID );
				$contactInternalId = $this->contacts->internalIdByPublicId( $customerId );
				$this->contacts->demoteFromCustomer( $contactInternalId );
				$this->events->add( 'contact', $contactInternalId, 'customer_conversion_reverted', array( 'lead_public_id' => $leadPublicId ), (int) $user?->ID );
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			} catch ( Throwable $exception ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				throw $exception;
			}
			return new WP_REST_Response( array( 'lead' => $lead, 'customer_removed' => true ) );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'nimble_ltc_conversion_revert_failed', 'The customer conversion could not be reverted.', array( 'status' => 500 ) );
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
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change the customer.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	/** @param array<string,mixed> $contact @param list<array<string,mixed>> $leads @param list<array<string,mixed>> $jobs @param list<array<string,mixed>> $invoices @param list<array<string,mixed>> $actions @param list<array<string,mixed>> $timeline @param list<array{id:int,name:string}> $responsibleUsers @return array<string,mixed> */
	/**
	 * The other customer records that are the same people.
	 *
	 * A person is often a customer twice on purpose - privately and through
	 * their company - matched here on the same e-mail or telephone number. The
	 * two are kept apart everywhere else on the card, because they are two sets
	 * of enquiries and two sets of books; this is the one place they are
	 * acknowledged, so a user who is looking for an invoice on the wrong card
	 * can see where it lives and click straight over.
	 *
	 * @param list<int> $relatedIds
	 * @return list<array{public_id:string,name:string,is_company:bool}>
	 */
	private function relatedCustomers( array $relatedIds, string $selfPublicId ): array {
		$others = array();
		foreach ( $relatedIds as $id ) {
			$other = $this->contacts->get( (int) $id );
			if ( $other === array() ) {
				continue;
			}
			$publicId = (string) ( $other['public_id'] ?? '' );
			if ( $publicId === '' || $publicId === $selfPublicId ) {
				continue;
			}
			if ( (string) ( $other['status'] ?? '' ) !== 'customer' ) {
				continue;
			}
			$isCompany = (string) ( $other['customer_type'] ?? '' ) === 'company';
			$name      = trim( (string) ( $other['company_name'] ?? '' ) );
			if ( $name === '' ) {
				$name = trim( (string) ( $other['name'] ?? '' ) );
			}
			$others[] = array(
				'public_id'  => $publicId,
				'name'       => $name,
				'is_company' => $isCompany,
			);
		}
		return $others;
	}

	private function payload( array $contact, array $leads, array $jobs, array $invoices, array $actions, array $timeline, array $responsibleUsers, array $relatedCustomers = array() ): array {
		$outstanding       = 0;
		$outstandingExVat  = 0;
		$paid              = 0;
		$paidExVat         = 0;
		foreach ( $invoices as $invoice ) {
			$status = (string) ( $invoice['status'] ?? 'draft' );
			/*
			 * What is still owed: part payments and credit notes are already
			 * off outstanding_minor, so a credit note adds nothing of its own,
			 * and a fully credited invoice owes nothing.
			 */
			if ( in_array( $status, array( 'finalized', 'sent' ), true ) && empty( $invoice['is_credit_note'] ) ) {
				$total = (int) ( $invoice['total_minor'] ?? 0 );
				$owed  = array_key_exists( 'outstanding_minor', $invoice ) ? (int) $invoice['outstanding_minor'] : $total;
				if ( ! empty( $invoice['credited'] ) ) {
					$owed = 0;
				}
				$outstanding      += $owed;
				if ( $total > 0 ) {
					$outstandingExVat += $owed === $total
						? (int) ( $invoice['subtotal_minor'] ?? 0 )
						: (int) round( $owed * (int) ( $invoice['subtotal_minor'] ?? 0 ) / $total );
				}
			}
			if ( $status === 'paid' ) {
				$paid      += (int) ( $invoice['total_minor'] ?? 0 );
				$paidExVat += (int) ( $invoice['subtotal_minor'] ?? 0 );
			}
		}

		$contact['responsible_users'] = $responsibleUsers;
		$contact['responsible_user_ids'] = array_map( static fn ( array $user ): int => (int) $user['id'], $responsibleUsers );
		$contact['responsible_user_names'] = array_map( static fn ( array $user ): string => (string) $user['name'], $responsibleUsers );

		$lockedInvoices = array_filter( $invoices, static fn ( array $invoice ): bool => in_array( (string) ( $invoice['status'] ?? '' ), array( 'sent', 'paid' ), true ) );
		$undoLead = count( $leads ) === 1 && (string) ( $leads[0]['status'] ?? '' ) === 'won' ? (string) ( $leads[0]['public_id'] ?? '' ) : '';
		$contact['can_undo_conversion'] = $undoLead !== '' && $jobs === array() && $lockedInvoices === array();
		$contact['undo_conversion_lead_id'] = $contact['can_undo_conversion'] ? $undoLead : '';

		return array(
			'customer' => $contact,
			'related_customers' => $relatedCustomers,
			'leads'    => $leads,
			'jobs'     => $jobs,
			'actions'  => $actions,
			'timeline' => $timeline,
			'invoices' => $invoices,
			'summary'  => array(
				'lead_count'        => count( $leads ),
				'job_count'         => count( $jobs ),
				'open_lead_count'   => count( array_filter( $leads, static fn ( array $lead ): bool => ! in_array( (string) ( $lead['status'] ?? '' ), LeadRepository::CLOSED_STATUSES, true ) ) ),
				'won_lead_count'    => count( array_filter( $leads, static fn ( array $lead ): bool => (string) ( $lead['status'] ?? '' ) === 'won' ) ),
				'invoice_count'     => count( $invoices ),
				'outstanding_minor'        => $outstanding,
				'outstanding_ex_vat_minor' => $outstandingExVat,
				'paid_total_minor'         => $paid,
				'paid_ex_vat_minor'        => $paidExVat,
			),
		);
	}
}
