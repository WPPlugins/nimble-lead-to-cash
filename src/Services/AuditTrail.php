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

	public function __construct(
		private readonly AuditRepository $repository,
		private readonly SessionService $sessions,
		private readonly CompanySettings $settings
	) {
	}

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'captureBefore' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'captureRestMutation' ), 10, 3 );
	}

	public function captureBefore( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		$method = strtoupper( $request->get_method() );
		if ( str_starts_with( $request->get_route(), '/nimble-ltc/v1/' ) && in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			$this->beforeSnapshots[ spl_object_id( $request ) ] = $this->snapshot( $request->get_route(), (string) $request->get_param( 'id' ) );
		}
		return $response;
	}

	public function captureRestMutation( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		$method = strtoupper( $request->get_method() );
		$route  = $request->get_route();
		if ( ! str_starts_with( $route, '/nimble-ltc/v1/' ) || ! in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			return $response;
		}
		if ( in_array( $route, array( '/nimble-ltc/v1/auth/login', '/nimble-ltc/v1/auth/logout' ), true ) ) {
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
		$after   = $entityPublicId !== null ? $this->snapshot( $route, $entityPublicId ) : array();
		$changes = $this->changes( $before, $after );

		try {
			$this->repository->record(
				$action,
				$entityType,
				$entityPublicId,
				(int) $user?->ID,
				$result,
				array(
					'changed_fields' => array_values( array_unique( array_merge( $this->fieldNames( $payload ), array_keys( $changes ) ) ) ),
					'changes'        => $changes,
					'summary'        => $this->summary( $method, $route, $result ),
				)
			);
			if ( $result === 'failed' && $route !== '/nimble-ltc/v1/navigation-counts/seen' ) {
				// Navigation badges are supplementary. A transient mark-as-seen failure
				// is retried by the client and must not generate a system-action email.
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
			if ( $clean !== '' && ! in_array( $clean, self::SENSITIVE_FIELDS, true ) ) {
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
			'leads'     => array( 'leads', array( 'status', 'assigned_user_id', 'next_action_at', 'won_at', 'lost_at' ) ),
			'customers' => array( 'contacts', array( 'status' ) ),
			'contacts'  => array( 'contacts', array( 'status' ) ),
			'quotes'    => array( 'quotes', array( 'status', 'quote_number', 'valid_until', 'subtotal_minor', 'vat_minor', 'total_minor', 'sent_at', 'accepted_at', 'rejected_at', 'expired_at' ) ),
			'jobs'      => array( 'jobs', array( 'status', 'priority', 'assigned_user_id', 'due_at', 'estimated_minutes', 'actual_minutes', 'budget_minor', 'started_at', 'completed_at' ) ),
			'invoices'  => array( 'invoices', array( 'status', 'invoice_number', 'subtotal_minor', 'vat_minor', 'total_minor', 'due_date', 'booked_at', 'sent_at', 'paid_at' ) ),
			'calendar'  => array( 'calendar_events', array( 'event_type', 'starts_at', 'ends_at', 'all_day', 'assigned_user_id', 'recurrence', 'reminder_minutes' ) ),
			'reviews'   => array( 'review_requests', array( 'status', 'rating', 'sent_at', 'completed_at' ) ),
		)[ $area ] ?? null;
		if ( ! is_array( $definition ) ) {
			return array();
		}
		[$table, $columns] = $definition;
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
		return array_intersect_key( $row, array_fill_keys( $columns, true ) );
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
