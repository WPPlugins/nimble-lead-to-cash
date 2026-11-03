<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit enrichment reads plugin-owned tables and requires current state for an accurate immutable audit event.
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\AuditRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AuditTrail {

	/** @var array<int,array<string,mixed>> */
	private array $beforeSnapshots = array();

	/** @var array<int,string> */
	private array $beforeLabels = array();

	/**
	 * Interface housekeeping, not something a person did to the data. Marking a
	 * badge as seen, opening the briefing or reading a notification used to be
	 * logged like a change to a customer, and together they were more than half
	 * of every page of the log.
	 *
	 * @var list<string>
	 */
	private const SKIPPED_AREAS = array(
		'auth',
		'me',
		'navigation-counts',
		'briefing',
		'notifications',
	);

	private const SENSITIVE_FIELDS = array(
		'password',
		'api_token',
		'token',
		'secret',
		'key',
		'intake_key',
		'csrf',
		'email',
		'phone',
		'name',
		'address',
		'work_address',
		'billing_address',
		'company_name',
		'contact_person',
		'cvr',
		'work_street',
		'work_postcode',
		'work_city',
		'billing_street',
		'billing_postcode',
		'billing_city',
		'description',
		'message',
		'recipient',
		'username',
		'host',
	);

	private readonly Crypto $crypto;

	/*
	 * Crypto is optional because this class is constructed from more than one
	 * plugin: Pro boots its own copy. A required fourth argument took the whole
	 * site down the moment Free shipped ahead of Pro.
	 */
	public function __construct(
		private readonly AuditRepository $repository,
		private readonly SessionService $sessions,
		private readonly CompanySettings $settings,
		?Crypto $crypto = null
	) {
		$this->crypto = $crypto ?? new Crypto();
	}

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'captureBefore' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'captureRestMutation' ), 10, 3 );
	}

	public function captureBefore( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		$method = strtoupper( $request->get_method() );
		if ( str_starts_with( $request->get_route(), '/nimble-ltc/v1/' )
			&& in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true )
			&& ! in_array( $this->areaOf( $request->get_route() ), self::SKIPPED_AREAS, true ) ) {
			$this->beforeSnapshots[ spl_object_id( $request ) ] = $this->snapshot( $request->get_route(), (string) $request->get_param( 'id' ) );
			// A deletion is the one event where the name matters most, and the only
			// moment it can still be read is before the handler runs.
			$this->beforeLabels[ spl_object_id( $request ) ] = $this->entityLabel( $request->get_route(), (string) $request->get_param( 'id' ) );
		}
		return $response;
	}

	public function captureRestMutation( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		$method = strtoupper( $request->get_method() );
		$route  = $request->get_route();
		if ( ! str_starts_with( $route, '/nimble-ltc/v1/' ) || ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			return $response;
		}
		if ( in_array( $this->areaOf( $route ), self::SKIPPED_AREAS, true ) ) {
			unset( $this->beforeSnapshots[ spl_object_id( $request ) ], $this->beforeLabels[ spl_object_id( $request ) ] );
			return $response;
		}

		$user                  = $this->sessions->currentUser();
		$status                = $response instanceof WP_REST_Response ? $response->get_status() : ( $response instanceof WP_Error ? 400 : 200 );
		$result                = $response instanceof WP_Error || $status >= 400 ? 'failed' : 'success';
		[$action, $entityType] = $this->classify( $method, $route );
		$entityPublicId        = $this->entityId( $request, $response );
		$payload               = (array) ( $request->get_json_params() ?: array() );
		$before                = $this->beforeSnapshots[ spl_object_id( $request ) ] ?? array();
		unset( $this->beforeSnapshots[ spl_object_id( $request ) ] );
		$label = $this->beforeLabels[ spl_object_id( $request ) ] ?? '';
		unset( $this->beforeLabels[ spl_object_id( $request ) ] );
		if ( $label === '' && $method !== 'DELETE' ) {
			$label = $this->entityLabel( $route, $entityPublicId );
		}
		if ( $label === '' ) {
			$label = $this->payloadLabel( $payload );
		}
		$after = $entityPublicId !== null ? $this->snapshot( $route, $entityPublicId ) : array();
		$changes = $this->changes( $before, $after );
		$changedFields = array_values( array_unique( array_merge( $this->fieldNames( $payload ), array_keys( $changes ) ) ) );
		// Record that a personal field changed, never what it changed to.
		$changes = array_diff_key( $changes, array_fill_keys( self::SENSITIVE_FIELDS, true ) );

		try {
			$this->repository->record(
				$action,
				$entityType,
				$entityPublicId,
				(int) $user?->ID,
				$result,
				array(
					'entity_label'   => $label,
					'changed_fields' => $changedFields,
					'changes'        => $changes,
					'summary'        => $this->summary( $method, $route, $result ),
				)
			);
			if ( $result === 'failed' ) {
				$this->sendFailureEmail( $action, $entityType );
			}
		} catch ( Throwable ) {
			// Audit failure must never expose data or break the completed business action.
		}

		return $response;
	}

	private function sendFailureEmail( string $action, ?string $entityType ): void {
		$company   = $this->settings->get();
		$recipient = sanitize_email( (string) ( $company['email'] ?? get_option( 'admin_email', '' ) ) );
		if ( ! is_email( $recipient ) ) {
			return;
		}
		$isDanish  = (string) ( $company['locale'] ?? 'en_US' ) === 'da_DK';
		$area       = $this->failureArea( $entityType, $isDanish );
		$safeAction = sanitize_text_field( $action );
		$subject    = $isDanish ? 'Lead to Cash kræver handling: ' . $area : 'Lead to Cash needs attention: ' . $area;
		$message    = $isDanish
			? "En handling i Lead to Cash fejlede.\n\nOmråde: {$area}\nHandling: {$safeAction}\nTid: " . current_time( 'd-m-Y H:i' ) . "\n\nÅbn notifikationsklokken eller loggen i Lead to Cash for at undersøge fejlen."
			: "An action in Lead to Cash failed.\n\nArea: {$area}\nAction: {$safeAction}\nTime: " . current_time( 'Y-m-d H:i' ) . "\n\nOpen the notification centre or audit log in Lead to Cash to investigate the error.";
		wp_mail( $recipient, $subject, $message, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	private function failureArea( ?string $entityType, bool $isDanish ): string {
		$english = array(
			'accounting' => 'Accounting integration',
			'receipt'    => 'Receipts',
			'invoice'    => 'Invoices',
			'quote'      => 'Quotes',
			'lead'       => 'Enquiries',
			'customer'   => 'Customers',
			'job'        => 'Jobs',
			'calendar'   => 'Calendar',
			'review'     => 'Reviews',
			'settings'   => 'Settings',
		);
		$danish = array(
			'accounting' => 'Regnskabsintegration',
			'receipt'    => 'Kvitteringer',
			'invoice'    => 'Fakturaer',
			'quote'      => 'Tilbud',
			'lead'       => 'Henvendelser',
			'customer'   => 'Kunder',
			'job'        => 'Opgaver',
			'calendar'   => 'Kalender',
			'review'     => 'Anmeldelser',
			'settings'   => 'Indstillinger',
		);
		$areas = $isDanish ? $danish : $english;
		return $areas[ $entityType ?? '' ] ?? ( $isDanish ? 'Systemet' : 'System' );
	}

	/** @param array<string,mixed> $metadata */
	public function recordAdmin( string $action, string $summary, array $metadata = array(), string $result = 'success' ): void {
		try {
			$this->repository->record(
				$action,
				'settings',
				null,
				get_current_user_id(),
				$result,
				array(
					'changed_fields' => $this->fieldNames( $metadata ),
					'summary'        => sanitize_text_field( $summary ),
				)
			);
		} catch ( Throwable ) {
		}
	}

	/** @return array{0:string,1:?string} */
	private function areaOf( string $route ): string {
		$segments = explode( '/', trim( str_replace( '/nimble-ltc/v1/', '', $route ), '/' ) );
		$area     = sanitize_key( $segments[0] ?? '' );
		if ( $area === 'delete' || $area === 'purge' ) {
			$area = sanitize_key( $segments[1] ?? '' );
		}
		return $area;
	}

	/**
	 * A human name for the record the action touched, read while it still
	 * exists. Resolving this when the log is displayed would leave every
	 * deletion unnamed, which is the one row where the name matters most.
	 */
	private function entityLabel( string $route, ?string $publicId ): string {
		global $wpdb;

		if ( $publicId === null || $publicId === '' ) {
			return '';
		}
		$map = array(
			'leads'     => array( 'leads', '', 'details_cipher', 'subject' ),
			'customers' => array( 'contacts', '', 'pii_cipher', 'name' ),
			'contacts'  => array( 'contacts', '', 'pii_cipher', 'name' ),
			'jobs'      => array( 'jobs', 'job_number', 'details_cipher', 'title' ),
			'quotes'    => array( 'quotes', 'quote_number', 'details_cipher', 'title' ),
			'invoices'  => array( 'invoices', 'invoice_number', '', '' ),
			'calendar'  => array( 'calendar_events', '', '', 'title' ),
		);
		$area = $this->areaOf( $route );
		if ( ! isset( $map[ $area ] ) ) {
			return '';
		}
		[$table, $numberColumn, $cipherColumn, $titleKey] = $map[ $area ];

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1',
				$wpdb->prefix . 'nimble_ltc_' . $table,
				sanitize_text_field( $publicId )
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return '';
		}

		$parts = array();
		if ( $numberColumn !== '' && (string) ( $row[ $numberColumn ] ?? '' ) !== '' ) {
			$parts[] = (string) $row[ $numberColumn ];
		}
		$title = '';
		if ( $cipherColumn !== '' && $titleKey !== '' ) {
			$title = (string) ( $this->crypto->decryptArray( (string) ( $row[ $cipherColumn ] ?? '' ) )[ $titleKey ] ?? '' );
		} elseif ( $titleKey !== '' ) {
			$title = (string) ( $row[ $titleKey ] ?? '' );
		}
		if ( $title !== '' ) {
			$parts[] = $title;
		}
		if ( $area !== 'customers' && $area !== 'contacts' ) {
			$customer = $this->contactName( (int) ( $row['contact_id'] ?? 0 ) );
			if ( $customer !== '' ) {
				$parts[] = $customer;
			}
		}

		return sanitize_text_field( implode( ' · ', $parts ) );
	}

	private function contactName( int $contactId ): string {
		global $wpdb;

		if ( $contactId < 1 ) {
			return '';
		}
		$cipher = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT pii_cipher FROM %i WHERE id = %d AND company_id = 1',
				$wpdb->prefix . 'nimble_ltc_contacts',
				$contactId
			)
		);
		return (string) ( $this->crypto->decryptArray( $cipher )['name'] ?? '' );
	}

	/**
	 * Settings carry no record of their own, so the log used to say only that a
	 * field called "section" was present. The section is the one thing that
	 * makes such a row mean anything.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function payloadLabel( array $payload ): string {
		return sanitize_text_field( (string) ( $payload['section'] ?? '' ) );
	}

	private function classify( string $method, string $route ): array {
		$path     = trim( str_replace( '/nimble-ltc/v1/', '', $route ), '/' );
		$segments = explode( '/', $path );
		$area     = sanitize_key( $segments[0] ?? 'system' );
		// Both carry the entity in the second segment: /delete/invoices/{id} and
		// /purge/invoices/{id}. Without this the log would file the removal of a
		// finalised invoice under "system" and show no invoice at all.
		if ( $area === 'delete' || $area === 'purge' ) {
			$area = sanitize_key( $segments[1] ?? 'system' );
		}
		$entity = array(
			'leads'         => 'lead',
			'customers'     => 'customer',
			'contacts'      => 'customer',
			'quotes'        => 'quote',
			'jobs'          => 'job',
			'invoices'      => 'invoice',
			'calendar'      => 'calendar',
			'reviews'       => 'review',
			'accounting'    => 'accounting',
			'settings'      => 'settings',
			'intake'        => 'lead',
			'dashboard'     => 'dashboard',
			'notifications' => 'notification',
		)[ $area ] ?? $area;
		$verb   = match ( $method ) {
			'DELETE' => 'deleted',
			'PATCH', 'PUT' => 'updated',
			default => 'created',
		};
		$last = sanitize_key( (string) end( $segments ) );
		if ( in_array( $last, array( 'send', 'transition', 'duplicate', 'revision', 'queue', 'test', 'read', 'read-all' ), true ) ) {
			$verb = $last;
		}
		return array( $entity . '.' . $verb, $entity );
	}

	private function entityId( WP_REST_Request $request, mixed $response ): ?string {
		$id = sanitize_text_field( (string) $request->get_param( 'id' ) );
		if ( $id !== '' ) {
			return $id;
		}
		if ( $response instanceof WP_REST_Response ) {
			$data = $response->get_data();
			if ( is_array( $data ) && isset( $data['public_id'] ) ) {
				return sanitize_text_field( (string) $data['public_id'] );
			}
		}
		return null;
	}

	/** @param array<string,mixed> $payload @return list<string> */
	private function fieldNames( array $payload ): array {
		$fields = array();
		foreach ( array_keys( $payload ) as $key ) {
			$clean = sanitize_key( (string) $key );
			/*
			 * The NAME of a field is not the secret; its value is. Filtering names
			 * here is what reduced a changed address or description to nothing at
			 * all in the log. The values are withheld where they are recorded.
			 */
			if ( $clean !== '' ) {
				$fields[] = $clean;
			} elseif ( $clean !== '' ) {
				$fields[] = $clean . '_protected';
			}
		}
		return array_values( array_unique( $fields ) );
	}

	private function summary( string $method, string $route, string $result ): string {
		return sprintf( '%s %s · %s', $method, str_replace( '/nimble-ltc/v1/', '', $route ), $result === 'success' ? 'completed' : 'failed' );
	}

	/** @return array<string,mixed> */
	private function snapshot( string $route, string $publicId ): array {
		if ( $publicId === '' ) {
			return array();
		}
		global $wpdb;
		$area       = explode( '/', trim( str_replace( '/nimble-ltc/v1/', '', $route ), '/' ) )[0] ?? '';
		$definition = array(
			'leads'     => array( 'leads', array( 'status', 'assigned_user_id', 'next_action_at', 'won_at', 'lost_at' ), 'details_cipher', array( 'subject' ) ),
			'customers' => array( 'contacts', array( 'status' ), '', array() ),
			'contacts'  => array( 'contacts', array( 'status' ), '', array() ),
			'quotes'    => array( 'quotes', array( 'status', 'quote_number', 'valid_until', 'subtotal_minor', 'vat_minor', 'total_minor', 'sent_at', 'accepted_at', 'rejected_at', 'expired_at' ), 'details_cipher', array( 'title' ) ),
			'jobs'      => array( 'jobs', array( 'status', 'priority', 'assigned_user_id', 'due_at', 'estimated_minutes', 'actual_minutes', 'budget_minor', 'started_at', 'completed_at' ), 'details_cipher', array( 'title' ) ),
			'invoices'  => array( 'invoices', array( 'status', 'invoice_number', 'subtotal_minor', 'vat_minor', 'total_minor', 'due_date', 'booked_at', 'sent_at', 'paid_at' ), '', array() ),
			'calendar'  => array( 'calendar_events', array( 'event_type', 'starts_at', 'ends_at', 'all_day', 'assigned_user_id', 'recurrence', 'reminder_minutes', 'title' ), '', array() ),
			'reviews'   => array( 'review_requests', array( 'status', 'rating', 'sent_at', 'completed_at' ), '', array() ),
		)[ $area ] ?? null;
		if ( ! is_array( $definition ) ) {
			return array();
		}
		[$table, $columns, $cipherColumn, $detailKeys] = $definition;
		$tableName         = $wpdb->prefix . 'nimble_ltc_' . $table;
		$row               = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1',
				$tableName,
				sanitize_text_field( $publicId )
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array();
		}
		$state = array_intersect_key( $row, array_fill_keys( $columns, true ) );
		/*
		 * Titles and subjects live inside the encrypted details, so comparing
		 * plain columns alone could only ever report that a title "was provided".
		 */
		if ( $cipherColumn !== '' && $detailKeys !== array() ) {
			$details = $this->crypto->decryptArray( (string) ( $row[ $cipherColumn ] ?? '' ) );
			foreach ( $detailKeys as $key ) {
				$state[ $key ] = (string) ( $details[ $key ] ?? '' );
			}
		}

		return $state;
	}

	/** @param array<string,mixed> $before @param array<string,mixed> $after @return array<string,array{before:mixed,after:mixed}> */
	private function changes( array $before, array $after ): array {
		$changes = array();
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $field ) {
			$old = $before[ $field ] ?? null;
			$new = $after[ $field ] ?? null;
			if ( (string) $old !== (string) $new ) {
				$changes[ sanitize_key( (string) $field ) ] = array(
					'before' => $old,
					'after'  => $new,
				);
			}
		}
		return $changes;
	}
}
