<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Integrations;

use NimblePlugins\LeadToCash\Repositories\JobRepository;
use NimblePlugins\LeadToCash\Repositories\LeadRepository;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * Stable in-process integration contract for Nimble Mileage.
 *
 * Existing job filters remain backward-compatible. Responsibility is now
 * many-to-many: any responsible LTC user may see an active assigned job.
 *
 * The contexts filters are a forward-compatible contract for Mileage clients
 * that can expose pre-sale enquiries as well as delivery jobs.
 */
final class MileageIntegration {

	public function __construct(
		private readonly JobRepository $jobs,
		private readonly ?LeadRepository $leads = null
	) {}

	public function register(): void {
		add_filter( 'nimble_mileage_ltc_status', array( $this, 'status' ), 10, 2 );
		add_filter( 'nimble_mileage_ltc_jobs', array( $this, 'assignedJobs' ), 10, 2 );
		add_filter( 'nimble_mileage_ltc_job', array( $this, 'assignedJob' ), 10, 3 );
		add_filter( 'nimble_mileage_ltc_contexts', array( $this, 'assignedContexts' ), 10, 2 );
		add_filter( 'nimble_mileage_ltc_context', array( $this, 'assignedContext' ), 10, 4 );
		add_action( 'nimble_mileage_trip_persisted', array( $this, 'persistMileageTrip' ), 10, 1 );
	}

	/** @param array<string,mixed> $status @return array<string,mixed> */
	public function status( array $status, int $userId ): array {
		return array(
			'installed'  => true,
			'provider'   => 'nimble_ltc',
			'version'    => defined( 'NIMBLE_LTC_VERSION' ) ? NIMBLE_LTC_VERSION : '',
			'permitted'  => $this->canRead( $userId ),
			'contexts'   => $this->leads !== null,
			'assignment' => 'multi_responsible',
		);
	}

	/** @param list<array<string,mixed>> $items @return list<array<string,mixed>> */
	public function assignedJobs( array $items, int $userId ): array {
		if ( ! $this->canRead( $userId ) ) {
			return array();
		}

		$allowedStatuses = array( 'in_progress', 'planned', 'waiting' );
		$out = array();

		foreach ( $this->jobs->list() as $job ) {
			if ( ! $this->isResponsible( $job, $userId ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $job['status'] ?? '' ), $allowedStatuses, true ) ) {
				continue;
			}
			$out[] = $this->normalizeJob( $job );
		}

		return $out;
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	public function assignedJob( array $item, int $userId, string $publicId ): array {
		if ( ! $this->canRead( $userId ) || ! preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			return array();
		}

		$job = $this->jobs->get( $publicId );
		if ( $job === array() || ! $this->isResponsible( $job, $userId ) ) {
			return array();
		}
		if ( ! in_array( (string) ( $job['status'] ?? '' ), array( 'in_progress', 'planned', 'waiting' ), true ) ) {
			return array();
		}

		return $this->normalizeJob( $job );
	}

	/**
	 * Generic work-context provider: active enquiries + active jobs.
	 *
	 * @param list<array<string,mixed>> $items
	 * @return list<array<string,mixed>>
	 */
	public function assignedContexts( array $items, int $userId ): array {
		if ( ! $this->canRead( $userId ) ) {
			return array();
		}

		$out = array();
		if ( $this->leads !== null ) {
			$page = 1;
			do {
				$result = $this->leads->list( $page, 100, null );
				foreach ( (array) ( $result['items'] ?? array() ) as $lead ) {
					if ( in_array( (string) ( $lead['status'] ?? '' ), LeadRepository::CLOSED_STATUSES, true ) ) {
						continue;
					}
					if ( ! $this->isResponsible( $lead, $userId ) ) {
						continue;
					}
					$out[] = $this->normalizeLeadContext( $lead );
				}
				$page++;
			} while ( ( $page - 1 ) * 100 < (int) ( $result['total'] ?? 0 ) );
		}

		foreach ( $this->assignedJobs( array(), $userId ) as $job ) {
			$job['context_type'] = 'job';
			$job['context_id']   = (string) ( $job['job_id'] ?? '' );
			$out[] = $job;
		}

		return $out;
	}

	/** @param array<string,mixed> $item @return array<string,mixed> */
	public function assignedContext( array $item, int $userId, string $contextType, string $publicId ): array {
		if ( ! $this->canRead( $userId ) || ! preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			return array();
		}

		$contextType = sanitize_key( $contextType );
		if ( $contextType === 'job' ) {
			$job = $this->assignedJob( array(), $userId, $publicId );
			if ( $job === array() ) {
				return array();
			}
			$job['context_type'] = 'job';
			$job['context_id']   = $publicId;
			return $job;
		}

		if ( $contextType !== 'inquiry' || $this->leads === null ) {
			return array();
		}
		$lead = $this->leads->getByPublicId( $publicId );
		if (
			$lead === array()
			|| in_array( (string) ( $lead['status'] ?? '' ), LeadRepository::CLOSED_STATUSES, true )
			|| ! $this->isResponsible( $lead, $userId )
		) {
			return array();
		}
		return $this->normalizeLeadContext( $lead );
	}

	/**
	 * Persist an idempotent Mileage snapshot and add LTC activity.
	 * Mileage remains source of truth for the GPS trip.
	 *
	 * @param array<string,mixed> $trip
	 */
	public function persistMileageTrip( array $trip ): void {
		global $wpdb;
		if ( (string) ( $trip['external_context_provider'] ?? '' ) !== 'nimble_ltc' ) {
			return;
		}
		$tripId = (int) ( $trip['id'] ?? 0 );
		$contextType = sanitize_key( (string) ( $trip['external_context_type'] ?? '' ) );
		$contextPublicId = sanitize_text_field( (string) ( $trip['external_context_id'] ?? '' ) );
		if ( $tripId < 1 || ! in_array( $contextType, array( 'job', 'inquiry' ), true ) || ! preg_match( '/^[a-f0-9-]{36}$/', $contextPublicId ) ) {
			return;
		}

		$jobId = 0;
		$leadId = 0;
		$contactId = 0;
		if ( $contextType === 'job' ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id,lead_id,contact_id FROM {$wpdb->prefix}nimble_ltc_jobs WHERE public_id=%s AND company_id=1 LIMIT 1",
					$contextPublicId
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				return;
			}
			$jobId = (int) $row['id'];
			$leadId = (int) ( $row['lead_id'] ?? 0 );
			$contactId = (int) ( $row['contact_id'] ?? 0 );
		} else {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id,contact_id FROM {$wpdb->prefix}nimble_ltc_leads WHERE public_id=%s AND company_id=1 LIMIT 1",
					$contextPublicId
				),
				ARRAY_A
			);
			if ( ! is_array( $row ) ) {
				return;
			}
			$leadId = (int) $row['id'];
			$contactId = (int) ( $row['contact_id'] ?? 0 );
		}

		$snapshot = array(
			'mileage_trip_id'       => $tripId,
			'context_type'          => $contextType,
			'context_public_id'     => $contextPublicId,
			'employee_user_id'      => (int) ( $trip['user_id'] ?? 0 ),
			'distance_m'            => max( 0, (int) ( $trip['distance_m'] ?? 0 ) ),
			'classification'        => sanitize_key( (string) ( $trip['classification'] ?? 'unclassified' ) ),
			'reimbursement_amount'  => number_format( (float) ( $trip['reimbursement_amount'] ?? 0 ), 2, '.', '' ),
			'reimbursement_currency'=> strtoupper( substr( sanitize_text_field( (string) ( $trip['reimbursement_currency'] ?? 'DKK' ) ), 0, 3 ) ),
			'purpose'               => sanitize_text_field( (string) ( $trip['purpose'] ?? '' ) ),
			'started_at'            => sanitize_text_field( (string) ( $trip['started_at'] ?? '' ) ),
			'ended_at'              => sanitize_text_field( (string) ( $trip['ended_at'] ?? '' ) ),
		);
		$hash = hash( 'sha256', wp_json_encode( $snapshot ) ?: '' );
		$table = $wpdb->prefix . 'nimble_ltc_mileage_records';
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id,snapshot_hash FROM {$table} WHERE company_id=1 AND mileage_trip_id=%d LIMIT 1", $tripId ),
			ARRAY_A
		);
		if ( is_array( $existing ) && hash_equals( (string) $existing['snapshot_hash'], $hash ) ) {
			return;
		}

		$now = current_time( 'mysql', true );
		$data = array_merge(
			array(
				'company_id'    => 1,
				'job_id'        => $jobId ?: null,
				'lead_id'       => $leadId ?: null,
				'contact_id'    => $contactId ?: null,
				'snapshot_hash' => $hash,
				'updated_at'    => $now,
			),
			$snapshot
		);
		if ( is_array( $existing ) ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) );
			$eventType = 'mileage_trip_updated';
		} else {
			$data['created_at'] = $now;
			$wpdb->insert( $table, $data );
			$eventType = 'mileage_trip_recorded';
		}

		$payload = array(
			'mileage_trip_id'      => $tripId,
			'distance_m'           => $snapshot['distance_m'],
			'distance_km'          => round( $snapshot['distance_m'] / 1000, 1 ),
			'classification'       => $snapshot['classification'],
			'reimbursement_amount' => $snapshot['reimbursement_amount'],
			'currency'             => $snapshot['reimbursement_currency'],
			'purpose'              => $snapshot['purpose'],
			'context_type'         => $contextType,
			'context_id'           => $contextPublicId,
		);
		$actor = max( 0, (int) $snapshot['employee_user_id'] );
		$events = new \NimblePlugins\LeadToCash\Repositories\EventRepository( new \NimblePlugins\LeadToCash\Services\Crypto() );

		if ( $jobId > 0 ) {
			$events->add( 'job', $jobId, $eventType, $payload, $actor );
		}
		// Customer/enquiry timeline: prefer the enquiry so provenance is visible.
		if ( $leadId > 0 ) {
			$events->add( 'lead', $leadId, $eventType, $payload, $actor );
		} elseif ( $contactId > 0 ) {
			$events->add( 'contact', $contactId, $eventType, $payload, $actor );
		}
	}

	private function canRead( int $userId ): bool {
		$user = get_user_by( 'id', $userId );
		return (bool) (
			$user
			&& user_can( $user, 'nimble_ltc_access' )
			&& user_can( $user, 'nimble_ltc_decrypt' )
		);
	}

	/** @param array<string,mixed> $entity */
	private function isResponsible( array $entity, int $userId ): bool {
		$ids = array_map( 'intval', (array) ( $entity['responsible_user_ids'] ?? array() ) );
		if ( $ids !== array() ) {
			return in_array( $userId, $ids, true );
		}
		return (int) ( $entity['assigned_user_id'] ?? 0 ) === $userId;
	}

	/** @param array<string,mixed> $job @return array<string,mixed> */
	private function normalizeJob( array $job ): array {
		$jobNumber = sanitize_text_field( (string) ( $job['job_number'] ?? '' ) );
		$title     = sanitize_text_field( (string) ( $job['title'] ?? '' ) );
		$customer  = sanitize_text_field( (string) ( $job['customer_name'] ?? '' ) );
		$users     = array_values( array_filter( (array) ( $job['responsible_users'] ?? array() ), 'is_array' ) );

		return array(
			'provider'               => 'nimble_ltc',
			'job_id'                 => sanitize_text_field( (string) ( $job['public_id'] ?? '' ) ),
			'job_number'             => $jobNumber,
			'title'                  => $title,
			'status'                 => sanitize_key( (string) ( $job['status'] ?? '' ) ),
			'customer_id'            => sanitize_text_field( (string) ( $job['customer_id'] ?? '' ) ),
			'customer_name'          => $customer,
			'address'                => sanitize_text_field( (string) ( $job['work_address'] ?? '' ) ),
			'assigned_user_id'       => (int) ( $job['assigned_user_id'] ?? 0 ),
			'assigned_user_name'     => sanitize_text_field( (string) ( $job['assigned_user_name'] ?? '' ) ),
			'responsible_user_ids'   => array_map( static fn ( array $user ): int => (int) ( $user['id'] ?? 0 ), $users ),
			'responsible_user_names' => array_map( static fn ( array $user ): string => sanitize_text_field( (string) ( $user['name'] ?? '' ) ), $users ),
			'label'                  => trim( $jobNumber . ( $title !== '' ? ' · ' . $title : '' ) ),
			'purpose'                => trim( ( $customer !== '' ? $customer . ' · ' : '' ) . ( $jobNumber !== '' ? $jobNumber : $title ) ),
		);
	}

	/** @param array<string,mixed> $lead @return array<string,mixed> */
	private function normalizeLeadContext( array $lead ): array {
		$contact = is_array( $lead['contact'] ?? null ) ? $lead['contact'] : array();
		$title = sanitize_text_field( (string) ( $lead['subject'] ?? 'Enquiry' ) );
		$customer = sanitize_text_field( (string) ( $contact['name'] ?? '' ) );
		$address = sanitize_text_field( (string) ( $contact['work_address'] ?? '' ) );
		$users = array_values( array_filter( (array) ( $lead['responsible_users'] ?? array() ), 'is_array' ) );

		return array(
			'provider'               => 'nimble_ltc',
			'context_type'           => 'inquiry',
			'context_id'             => sanitize_text_field( (string) ( $lead['public_id'] ?? '' ) ),
			'title'                  => $title,
			'status'                 => sanitize_key( (string) ( $lead['status'] ?? '' ) ),
			'customer_id'            => sanitize_text_field( (string) ( $contact['public_id'] ?? '' ) ),
			'customer_name'          => $customer,
			'address'                => $address,
			'assigned_user_id'       => (int) ( $lead['assigned_user_id'] ?? 0 ),
			'assigned_user_name'     => sanitize_text_field( (string) ( $lead['assigned_user_name'] ?? '' ) ),
			'responsible_user_ids'   => array_map( static fn ( array $user ): int => (int) ( $user['id'] ?? 0 ), $users ),
			'responsible_user_names' => array_map( static fn ( array $user ): string => sanitize_text_field( (string) ( $user['name'] ?? '' ) ), $users ),
			'label'                  => trim( $title . ( $customer !== '' ? ' · ' . $customer : '' ) ),
			'purpose'                => trim( ( $customer !== '' ? $customer . ' · ' : '' ) . $title ),
		);
	}
}
