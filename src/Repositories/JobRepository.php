<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant as the line above: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, and every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in one place.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\ReportMath;
use RuntimeException;

final class JobRepository {

	private const STATUSES   = array( 'planned', 'in_progress', 'waiting', 'completed', 'cancelled' );
	private const PRIORITIES = array( 'low', 'normal', 'high', 'urgent' );

	private readonly ResponsibilityRepository $responsibilities;
	private readonly JobVisitRepository $visits;

	public function __construct(
		private readonly Crypto $crypto,
		private readonly EventRepository $events,
		?ResponsibilityRepository $responsibilities = null,
		?JobVisitRepository $visits = null
	) {
		$this->responsibilities = $responsibilities ?? new ResponsibilityRepository();
		$this->visits           = $visits ?? new JobVisitRepository( $crypto, $events );
	}

	/** The visits carried out under a job; the REST layer writes through this. */
	public function visits(): JobVisitRepository {
		return $this->visits;
	}

	/** @return list<array<string,mixed>> */
	public function list(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			"SELECT j.*,c.public_id AS contact_public_id,c.pii_cipher AS contact_pii_cipher,
                    l.public_id AS lead_public_id,q.public_id AS quote_public_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS assigned_user_display_name
             FROM {$wpdb->prefix}nimble_ltc_jobs j
             INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id=j.contact_id AND c.company_id=j.company_id
             LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l ON l.id=j.lead_id AND l.company_id=j.company_id
             LEFT JOIN {$wpdb->prefix}nimble_ltc_quotes q ON q.id=j.quote_id AND q.company_id=j.company_id
             LEFT JOIN {$wpdb->users} u ON u.ID=j.assigned_user_id
             WHERE j.company_id=1" . AccessScope::clauseFor( 'jobs', 'j' ) . "
             ORDER BY FIELD(j.status,'in_progress','planned','waiting','completed','cancelled'),
                      j.due_at IS NULL,j.due_at,j.created_at DESC",
			ARRAY_A
		);

		$rowList = is_array( $rows ) ? $rows : array();
		$this->attachInvoiceEconomy( $rowList );
		$this->responsibilities->prime(
			'job',
			array_map( static fn ( array $row ): int => (int) ( $row['id'] ?? 0 ), $rowList )
		);
		return array_values(
			array_map(
				fn( array $row ): array => $this->hydrate( $row ),
				$rowList
			)
		);
	}


	/** @return list<array<string,mixed>> */
	public function listByContactPublicId( string $contactPublicId ): array {
		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $contactPublicId ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.*,c.public_id AS contact_public_id,c.pii_cipher AS contact_pii_cipher,
                        l.public_id AS lead_public_id,q.public_id AS quote_public_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS assigned_user_display_name
                 FROM {$wpdb->prefix}nimble_ltc_jobs j
                 INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id=j.contact_id AND c.company_id=j.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l ON l.id=j.lead_id AND l.company_id=j.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_quotes q ON q.id=j.quote_id AND q.company_id=j.company_id
                 LEFT JOIN {$wpdb->users} u ON u.ID=j.assigned_user_id
                 WHERE j.company_id=1 AND c.public_id=%s" . AccessScope::clauseFor( 'jobs', 'j' ) . "
                 ORDER BY j.created_at DESC,j.id DESC",
				$contactPublicId
			),
			ARRAY_A
		);
		$rowList = is_array( $rows ) ? $rows : array();
		$this->attachInvoiceEconomy( $rowList );
		$this->responsibilities->prime(
			'job',
			array_map( static fn ( array $row ): int => (int) ( $row['id'] ?? 0 ), $rowList )
		);
		return array_values( array_map( fn ( array $row ): array => $this->hydrate( $row ), $rowList ) );
	}

	/** @return array<string,mixed> */
	public function get( string $publicId ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT j.*,c.public_id AS contact_public_id,c.pii_cipher AS contact_pii_cipher,
                        l.public_id AS lead_public_id,q.public_id AS quote_public_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS assigned_user_display_name
                 FROM {$wpdb->prefix}nimble_ltc_jobs j
                 INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id=j.contact_id AND c.company_id=j.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l ON l.id=j.lead_id AND l.company_id=j.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_quotes q ON q.id=j.quote_id AND q.company_id=j.company_id
                 LEFT JOIN {$wpdb->users} u ON u.ID=j.assigned_user_id
                 WHERE j.public_id=%s AND j.company_id=1" . AccessScope::clauseFor( 'jobs', 'j' ) . "",
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array();
		}
		$singleRow = array( $row );
		$this->attachInvoiceEconomy( $singleRow );
		$row = $singleRow[0];

		$job                  = $this->hydrate( $row );
		$job['invoices']      = $this->jobInvoices( (int) $row['id'] );
		$job['invoice_count'] = count( $job['invoices'] );
		$job['timeline']      = $this->events->timeline( 'job', (int) $row['id'] );
		$job['visits']        = $this->visits->listForJob( (int) $row['id'] );
		$job['visit_count']   = count( $job['visits'] );
		$job['visit_minutes'] = $this->visits->performedMinutes( (int) $row['id'] );

		return $job;
	}

	/**
	 * The customer's jobs that are neither completed nor cancelled.
	 *
	 * Titles live inside the encrypted details, so each row is decrypted. A
	 * customer has a handful of jobs, not thousands, and this runs only when a
	 * new job is being created or the customer is being closed.
	 *
	 * @return list<array{job_number:string,title:string,status:string}>
	 */
	public function openJobsForContact( int $contactId ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT job_number,status,details_cipher FROM {$wpdb->prefix}nimble_ltc_jobs
				 WHERE company_id=1 AND contact_id=%d AND status NOT IN ('completed','cancelled')
				 ORDER BY id DESC LIMIT 10",
				$contactId
			),
			ARRAY_A
		);

		$open = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$title = '';
			try {
				$details = $this->crypto->decryptArray( (string) ( $row['details_cipher'] ?? '' ) );
				$title   = (string) ( $details['title'] ?? '' );
			} catch ( \Throwable ) {
				// A row whose details cannot be read still counts as an open
				// job; it just cannot contribute a title.
				$title = '';
			}
			$open[] = array(
				'job_number' => (string) ( $row['job_number'] ?? '' ),
				'title'      => $title,
				'status'     => (string) ( $row['status'] ?? '' ),
			);
		}

		return $open;
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function create( array $input, int $userId ): array {
		global $wpdb;

		$contactId = $this->id( 'contacts', (string) ( $input['customer_id'] ?? '' ) );
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The customer was not found.' );
		}

		/*
		 * Ingen ny opgave paa en afsluttet kunde.
		 *
		 * At lukke en kunde betyder "der kommer ikke mere", og tallene regner
		 * med det: budgetter og estimater paa en lukket kunde taeller ikke med
		 * nogen steder. En opgave oprettet bagefter ville derfor staa til nul
		 * kroner for altid, uden at noget paa skaermen sagde hvorfor.
		 *
		 * En spaerring og ikke en bekraeftelse. Kunden aktiveres foerst - saa
		 * staar det i hendes historik, at der kom arbejde igen.
		 */
		if ( 'completed' === (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT engagement_status FROM {$wpdb->prefix}nimble_ltc_contacts WHERE id = %d AND company_id = 1 LIMIT 1",
				$contactId
			)
		) ) {
			throw new RuntimeException( 'The customer is completed. Make the customer active again before adding a job.' );
		}

		$leadId  = $this->related( 'leads', (string) ( $input['lead_id'] ?? '' ), $contactId );
		$quoteId = $this->related( 'quotes', (string) ( $input['quote_id'] ?? '' ), $contactId );

		/*
		 * A second open job on the same customer has to be said out loud.
		 *
		 * The twin is how the job figures go wrong: one row is completed and
		 * invoiced, its double stays planned with a typed budget, and the total
		 * counts the same work twice - once as revenue, once as expectation.
		 * Nothing links them, so completing one can never close the other.
		 *
		 * Not a block: two open jobs on one customer are often right. The
		 * caller must simply confirm, and the existing jobs are handed back so
		 * it can show them rather than send the user looking.
		 */
		if ( empty( $input['confirm_duplicate'] ) ) {
			$open = $this->openJobsForContact( $contactId );
			if ( $open !== array() ) {
				throw new DuplicateJobException( $open );
			}
		}


		if ( ! empty( $input['conversion_from_lead'] ) ) {
			if ( $leadId < 1 ) {
				throw new RuntimeException( 'The source enquiry is required.' );
			}
			$leadStatus = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT status FROM {$wpdb->prefix}nimble_ltc_leads WHERE id=%d AND company_id=1",
					$leadId
				)
			);
			if ( $leadStatus !== 'won' ) {
				throw new RuntimeException( 'Only a won enquiry can be converted to a job.' );
			}
			$existingJob = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT public_id FROM {$wpdb->prefix}nimble_ltc_jobs WHERE company_id=1 AND lead_id=%d ORDER BY id ASC LIMIT 1",
					$leadId
				)
			);
			if ( $existingJob !== '' ) {
				throw new RuntimeException( 'A job has already been created from this enquiry.' );
			}
		}

		$responsibleRaw = $input['responsible_user_ids'] ?? ( isset( $input['assigned_user_id'] ) ? array( $input['assigned_user_id'] ) : array() );
		if ( ( ! is_array( $responsibleRaw ) || $responsibleRaw === array() ) && $leadId > 0 ) {
			$responsibleRaw = $this->responsibilities->userIdsForEntity( 'lead', $leadId );
		}
		if ( ! is_array( $responsibleRaw ) || $responsibleRaw === array() ) {
			$responsibleRaw = array_map(
				static fn ( array $user ): int => (int) $user['id'],
				$this->responsibilities->usersForContacts( array( $contactId ) )
			);
		}
		$responsibleIds = $this->responsibilities->normalizeUserIds( $responsibleRaw, $userId, true );
		$input['assigned_user_id'] = (int) $responsibleIds[0];

		/*
		 * Vaerdien paa henvendelsen foelger med over paa opgaven.
		 *
		 * Skrev nogen 20.000 paa henvendelsen og vandt den, stod opgaven
		 * bagefter til nul, fordi budgettet var tomt - og estimatet talte ikke
		 * laengere med, for en opgave afloeser estimatet paa henvendelsen.
		 * Pengene forsvandt altsaa i det oejeblik, arbejdet blev til en rigtig
		 * opgave.
		 *
		 * Kun naar der ikke selv er sat et budget. Skriver man et andet tal paa
		 * opgaven, er det dét, der gaelder - opgaven er det nyeste og det
		 * naermeste paa arbejdet.
		 *
		 * Og kun ved oprettelsen. En opdatering, der saetter budgettet til nul,
		 * er et menneske, der mener nul.
		 */
		if ( $leadId > 0 && (float) ( $input['budget'] ?? 0 ) <= 0 ) {
			$estimat = $this->leadEstimateMinor( $leadId );
			if ( $estimat > 0 ) {
				$input['budget'] = $estimat / 100;
			}
		}

		$data    = $this->sanitize( $input );
		$now     = current_time( 'mysql', true );
		$public  = wp_generate_uuid4();
		$ok      = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_jobs',
			array_merge(
				$data['columns'],
				array(
					'public_id'      => $public,
					'company_id'     => 1,
					'contact_id'     => $contactId,
					'lead_id'        => $leadId ?: null,
					'quote_id'       => $quoteId ?: null,
					'details_cipher' => $this->crypto->encryptArray( $data['details'] ),
					'created_by'     => $userId,
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			)
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The job could not be created.' );
		}

		$id     = (int) $wpdb->insert_id;
		$this->responsibilities->replace( 'job', $id, $responsibleIds, (int) $responsibleIds[0] );
		$this->responsibilities->syncContact( $contactId );
		$number = 'JOB-' . str_pad( (string) $id, 5, '0', STR_PAD_LEFT );
		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_jobs',
			array( 'job_number' => $number ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);
		$this->events->add( 'job', $id, 'job.created', array( 'status' => 'planned' ), $userId );

		return $this->get( $public );
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function update( string $publicId, array $input, int $userId ): array {
		global $wpdb;

		$raw = $this->raw( $publicId );
		if ( $raw === array() ) {
			return array();
		}

		$expectedUpdatedAt = sanitize_text_field( (string) ( $input['expected_updated_at'] ?? '' ) );
		if ( $expectedUpdatedAt === '' || ! hash_equals( (string) $raw['updated_at'], $expectedUpdatedAt ) ) {
			throw new RuntimeException( 'The job has changed since it was opened. Reload it before saving.' );
		}
		unset( $input['expected_updated_at'] );

		$old       = $this->hydrate( $raw );
		$contactId = $this->id( 'contacts', (string) ( $input['customer_id'] ?? $old['customer_id'] ) );
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The customer was not found.' );
		}

		$leadId  = $this->related( 'leads', (string) ( $input['lead_id'] ?? $old['lead_id'] ), $contactId );
		$quoteId = $this->related( 'quotes', (string) ( $input['quote_id'] ?? $old['quote_id'] ), $contactId );

		$currentResponsibleIds = $this->responsibilities->userIdsForEntity( 'job', (int) $raw['id'] );
		$responsibleRaw = array_key_exists( 'responsible_user_ids', $input )
			? $input['responsible_user_ids']
			: ( array_key_exists( 'assigned_user_id', $input ) ? array( $input['assigned_user_id'] ) : $currentResponsibleIds );
		if ( is_array( $responsibleRaw ) && $responsibleRaw === array() && $leadId > 0 ) {
			$responsibleRaw = $this->responsibilities->userIdsForEntity( 'lead', $leadId );
		}
		if ( is_array( $responsibleRaw ) && $responsibleRaw === array() ) {
			$responsibleRaw = array_map(
				static fn ( array $user ): int => (int) $user['id'],
				$this->responsibilities->usersForContacts( array( $contactId ) )
			);
		}
		$responsibleIds = $this->responsibilities->normalizeUserIds( $responsibleRaw, $userId, true );
		$input['assigned_user_id'] = (int) $responsibleIds[0];
		$data    = $this->sanitize( array_merge( $old, $input ) );
		$now     = current_time( 'mysql', true );
		$columns = array_merge(
			$data['columns'],
			array(
				'contact_id'     => $contactId,
				'lead_id'        => $leadId ?: null,
				'quote_id'       => $quoteId ?: null,
				'details_cipher' => $this->crypto->encryptArray( $data['details'] ),
				'updated_at'     => $now,
			)
		);

		if ( $data['columns']['status'] === 'completed' && empty( $raw['completed_at'] ) ) {
			$columns['completed_at'] = $now;
		}
		if ( $data['columns']['status'] !== 'completed' ) {
			$columns['completed_at'] = null;
		}
		if ( $data['columns']['status'] === 'in_progress' && empty( $raw['started_at'] ) ) {
			$columns['started_at'] = $now;
		}

		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_jobs',
			$columns,
			array( 'id' => (int) $raw['id'] )
		);
		$this->responsibilities->replace( 'job', (int) $raw['id'], $responsibleIds, (int) $responsibleIds[0] );
		$this->responsibilities->syncContact( $contactId );
		$this->events->add(
			'job',
			(int) $raw['id'],
			'job.updated',
			array( 'status' => $data['columns']['status'], 'responsible_user_ids' => $responsibleIds ),
			$userId
		);
		// Only when the status actually moved. Saving a job without touching its
		// status must not look like progress to anyone listening.
		$previousStatus = (string) ( $raw['status'] ?? '' );
		$currentStatus  = (string) $data['columns']['status'];
		if ( $previousStatus !== $currentStatus ) {
			do_action( 'nimble_ltc_job_status_changed', (int) $raw['id'], $previousStatus, $currentStatus, $userId );
		}

		return $this->get( $publicId );
	}

	/** @return array<string,mixed> */
	public function addNote( string $publicId, string $note, int $userId ): array {
		$raw = $this->raw( $publicId );
		if ( $raw === array() ) {
			return array();
		}

		$note = sanitize_textarea_field( $note );
		if ( $note === '' ) {
			throw new RuntimeException( 'The note must not be empty.' );
		}

		$this->events->add( 'job', (int) $raw['id'], 'job.note', array( 'note' => $note ), $userId );
		return $this->get( $publicId );
	}

	/** @return list<array{id:int,name:string}> */
	public function users(): array {
		return $this->responsibilities->availableUsers();
	}

	/** @param array<string,mixed> $input @return array{columns:array<string,mixed>,details:array<string,mixed>} */

	/**
	 * Det anslaaede beloeb paa en henvendelse, i oere.
	 *
	 * Tallet ligger krypteret sammen med resten af henvendelsens detaljer, saa
	 * der kan ikke spoerges paa det i SQL - raekken skal laases op.
	 */
	private function leadEstimateMinor( int $leadId ): int {
		global $wpdb;

		$cipher = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT details_cipher FROM {$wpdb->prefix}nimble_ltc_leads WHERE id = %d AND company_id = 1 LIMIT 1",
				$leadId
			)
		);
		if ( '' === $cipher ) {
			return 0;
		}

		return max( 0, (int) ( $this->crypto->decryptArray( $cipher )['estimated_value_minor'] ?? 0 ) );
	}

	private function sanitize( array $input ): array {
		$title = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( $title === '' ) {
			throw new RuntimeException( 'The title is required.' );
		}

		$status = sanitize_key( (string) ( $input['status'] ?? 'planned' ) );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new RuntimeException( 'The job status is invalid.' );
		}

		$priority = sanitize_key( (string) ( $input['priority'] ?? 'normal' ) );
		if ( ! in_array( $priority, self::PRIORITIES, true ) ) {
			$priority = 'normal';
		}

		$due = $this->dateTime( (string) ( $input['due_at'] ?? '' ) );

		return array(
			'columns' => array(
				'status'            => $status,
				'priority'          => $priority,
				'assigned_user_id'  => (int) ( $input['assigned_user_id'] ?? 0 ) ?: null,
				'due_at'            => $due ?: null,
				'estimated_minutes' => max( 0, (int) ( $input['estimated_minutes'] ?? 0 ) ),
				'actual_minutes'    => max( 0, (int) ( $input['actual_minutes'] ?? 0 ) ),
				'budget_minor'      => max( 0, (int) round( ( (float) ( $input['budget'] ?? 0 ) ) * 100 ) ),
				'hourly_rate_minor' => max( 0, (int) round( ( (float) ( $input['hourly_rate'] ?? 0 ) ) * 100 ) ),
			),
			'details' => array(
				'title'        => $title,
				'description'  => sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ),
				'work_address' => sanitize_text_field( (string) ( $input['work_address'] ?? '' ) ),
			),
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		global $wpdb;

		$details = $this->crypto->decryptArray( (string) $row['details_cipher'] );
		if ( isset( $row['contact_pii_cipher'] ) ) {
			$contactPublicId = (string) ( $row['contact_public_id'] ?? '' );
			$contactPii      = $this->crypto->decryptArray( (string) $row['contact_pii_cipher'] );
		} else {
			$contact = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT public_id,pii_cipher FROM {$wpdb->prefix}nimble_ltc_contacts WHERE id=%d",
					(int) $row['contact_id']
				),
				ARRAY_A
			);
			$contactPublicId = is_array( $contact ) ? (string) ( $contact['public_id'] ?? '' ) : '';
			$contactPii      = is_array( $contact ) ? $this->crypto->decryptArray( (string) $contact['pii_cipher'] ) : array();
		}
		$leadPublicId = array_key_exists( 'lead_public_id', $row )
			? (string) ( $row['lead_public_id'] ?? '' )
			: $this->publicId( 'leads', (int) ( $row['lead_id'] ?? 0 ) );
		$quotePublicId = array_key_exists( 'quote_public_id', $row )
			? (string) ( $row['quote_public_id'] ?? '' )
			: $this->publicId( 'quotes', (int) ( $row['quote_id'] ?? 0 ) );
		$responsibleUsers = $this->responsibilities->usersForEntity( 'job', (int) $row['id'] );
		if ( $responsibleUsers === array() && (int) ( $row['assigned_user_id'] ?? 0 ) > 0 ) {
			$legacyUser = get_user_by( 'id', (int) $row['assigned_user_id'] );
			if ( $legacyUser ) {
				$responsibleUsers[] = array(
					'id'   => (int) $legacyUser->ID,
					'name' => (string) ( $legacyUser->display_name ?: $legacyUser->user_login ),
				);
			}
		}
		$userName = (string) ( $responsibleUsers[0]['name'] ?? '' );

		unset( $row['id'], $row['company_id'], $row['details_cipher'], $row['created_by'], $row['contact_public_id'], $row['contact_pii_cipher'], $row['lead_public_id'], $row['quote_public_id'], $row['assigned_user_display_name'] );

		return array_merge(
			$row,
			$details,
			array(
				'customer_id'        => $contactPublicId,
				'customer_name'      => $contactPii['name'] ?? '',
				'lead_id'            => $leadPublicId,
				'quote_id'           => $quotePublicId,
				'assigned_user_name'     => $userName,
				'responsible_users'      => $responsibleUsers,
				'responsible_user_ids'   => array_map( static fn ( array $user ): int => (int) $user['id'], $responsibleUsers ),
				'responsible_user_names' => array_map( static fn ( array $user ): string => (string) $user['name'], $responsibleUsers ),
				'budget'                 => (int) $row['budget_minor'] / 100,
				'hourly_rate'            => (int) ( $row['hourly_rate_minor'] ?? 0 ) / 100,
				'hourly_rate_minor'      => (int) ( $row['hourly_rate_minor'] ?? 0 ),
				/*
				 * Hvad den registrerede tid er vaerd i sig selv. Vises ved
				 * siden af oekonomien, ogsaa naar budgettet er det, der
				 * taeller - ellers kan man ikke se, hvad timeprisen svarer
				 * til, uden at regne det i hovedet.
				 */
				'time_value_ex_vat_minor' => ReportMath::timeValueMinor(
					(int) ( $row['actual_minutes'] ?? 0 ),
					(int) ( $row['hourly_rate_minor'] ?? 0 )
				),
				'invoiced_minor'          => (int) ( $row['invoiced_minor'] ?? 0 ),
				'invoiced_ex_vat_minor'   => (int) ( $row['invoiced_subtotal_minor'] ?? 0 ),
				'invoiced_count'          => (int) ( $row['invoiced_count'] ?? 0 ),
				'economy_minor'           => (int) ( $row['invoiced_count'] ?? 0 ) > 0 ? (int) ( $row['invoiced_minor'] ?? 0 ) : ReportMath::jobValueMinor( (int) ( $row['budget_minor'] ?? 0 ), (int) ( $row['actual_minutes'] ?? 0 ), (int) ( $row['hourly_rate_minor'] ?? 0 ) ),
				'economy_ex_vat_minor'    => (int) ( $row['invoiced_count'] ?? 0 ) > 0 ? (int) ( $row['invoiced_subtotal_minor'] ?? 0 ) : ReportMath::jobValueMinor( (int) ( $row['budget_minor'] ?? 0 ), (int) ( $row['actual_minutes'] ?? 0 ), (int) ( $row['hourly_rate_minor'] ?? 0 ) ),
				'economy_source'          => (int) ( $row['invoiced_count'] ?? 0 ) > 0 ? 'invoiced' : 'projected',
			)
		);
	}

	/** @return array<string,mixed> */
	private function raw( string $publicId ): array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_jobs WHERE public_id=%s AND company_id=1" . AccessScope::clauseFor( 'jobs' ),
				$publicId
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : array();
	}

	private function id( string $table, string $publicId ): int {
		if ( $table !== 'contacts' || ! preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			return 0;
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				/*
				 * Scoped like every read. This resolver feeds create() and
				 * update(), so leaving it open let a consultant create a job on
				 * a customer they cannot see - a write to a record they have no
				 * business touching, and the seed of the grant-forging path
				 * this role was hardened against.
				 */
				'SELECT id FROM %i WHERE public_id=%s AND company_id=1' . AccessScope::clauseFor( 'contacts' ),
				$tableName,
				$publicId
			)
		);
	}

	private function related( string $table, string $publicId, int $contactId ): int {
		if ( $publicId === '' ) {
			return 0;
		}
		if ( ! in_array( $table, array( 'leads', 'quotes' ), true ) || ! preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			throw new RuntimeException( $table === 'quotes' ? 'The selected quote does not belong to this customer.' : 'The selected enquiry does not belong to this customer.' );
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		$id        = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE public_id=%s AND contact_id=%d AND company_id=1',
				$tableName,
				$publicId,
				$contactId
			)
		);
		if ( $id < 1 ) {
			throw new RuntimeException( $table === 'quotes' ? 'The selected quote does not belong to this customer.' : 'The selected enquiry does not belong to this customer.' );
		}
		return $id;
	}

	/**
	 * Add the sum of sent/paid invoice totals to job rows. A paid invoice has
	 * necessarily been sent earlier and therefore still counts as invoiced
	 * economy. Drafts and merely finalised invoices do not override the
	 * projected job budget.
	 *
	 * @param list<array<string,mixed>> $rows
	 */
	private function attachInvoiceEconomy( array &$rows ): void {
		/*
		 * Her stod tidligere en nulstilling for snaevrede brugere, med den
		 * begrundelse at fakturering aldrig er en konsulents sag.
		 *
		 * Fjernet 27-11-2026. Konsulentens rapport viser nu faktureret, betalt
		 * og udestaaende paa de sager, han har faaet tildelt. Med nulstillingen
		 * stod den samme opgave med to vaerdier - projiceret paa joblisten,
		 * faktureret i rapporten - og en opgavevaerdi, der er to tal, er et tal
		 * for meget.
		 *
		 * Raekkerne er afgraenset til hans egne opgaver, foer de naar hertil, og
		 * summen hentes pr. job_id. Der er ikke andres beloeb at hente.
		 */

		$jobIds = array_values( array_unique( array_filter( array_map( static fn ( array $row ): int => (int) ( $row['id'] ?? 0 ), $rows ) ) ) );
		if ( $jobIds === array() ) {
			return;
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $jobIds ), '%d' ) );
		$sql = 'SELECT job_id,COUNT(*) AS invoiced_count,SUM(total_minor) AS invoiced_minor,SUM(subtotal_minor) AS invoiced_subtotal_minor FROM %i WHERE company_id=1 AND status IN (\'sent\',\'paid\') AND job_id IN (' . $placeholders . ') GROUP BY job_id';
		$args = array_merge( array( $wpdb->prefix . 'nimble_ltc_invoices' ), $jobIds );
		// The IN placeholders are generated from integer job IDs only.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$invoiceRows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		$totals = array();
		foreach ( is_array( $invoiceRows ) ? $invoiceRows : array() as $invoiceRow ) {
			$totals[ (int) $invoiceRow['job_id'] ] = array(
				'count'    => (int) ( $invoiceRow['invoiced_count'] ?? 0 ),
				'total'    => (int) ( $invoiceRow['invoiced_minor'] ?? 0 ),
				'subtotal' => (int) ( $invoiceRow['invoiced_subtotal_minor'] ?? 0 ),
			);
		}
		foreach ( $rows as &$row ) {
			$invoiceEconomy = $totals[ (int) ( $row['id'] ?? 0 ) ] ?? array( 'count' => 0, 'total' => 0, 'subtotal' => 0 );
			$row['invoiced_count']          = (int) $invoiceEconomy['count'];
			$row['invoiced_minor']          = (int) $invoiceEconomy['total'];
			$row['invoiced_subtotal_minor'] = (int) $invoiceEconomy['subtotal'];
		}
		unset( $row );
	}

	/** @return list<array<string,mixed>> */
	private function jobInvoices( int $jobId ): array {
		if ( $jobId < 1 || AccessScope::restrictedNow() ) {
			return array();
		}
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id, invoice_number, status, due_date, total_minor, created_at
				 FROM {$wpdb->prefix}nimble_ltc_invoices
				 WHERE job_id=%d AND company_id=1
				 ORDER BY created_at DESC,id DESC",
				$jobId
			),
			ARRAY_A
		);

		return array_values(
			array_map(
				static fn( array $row ): array => array(
					'public_id'      => (string) $row['public_id'],
					'invoice_number' => $row['invoice_number'] ?: null,
					'status'         => (string) $row['status'],
					'due_date'       => $row['due_date'] ?: null,
					'total_minor'    => (int) $row['total_minor'],
					'created_at'     => (string) $row['created_at'],
				),
				is_array( $rows ) ? $rows : array()
			)
		);
	}

	private function publicId( string $table, int $id ): string {
		if ( $id < 1 || ! in_array( $table, array( 'leads', 'quotes' ), true ) ) {
			return '';
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT public_id FROM %i WHERE id=%d',
				$tableName,
				$id
			)
		);
	}

	private function dateTime( string $value ): string {
		if ( trim( $value ) === '' ) {
			return '';
		}
		return \NimblePlugins\LeadToCash\Services\DateTimeNormalizer::localInputToUtcSql( $value );
	}
}
