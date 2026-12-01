<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant as the line above: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, and every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in one place.
use NimblePlugins\LeadToCash\Services\FiguresScope;
use NimblePlugins\LeadToCash\Services\PhoneIndex;
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\DuplicateContactPolicy;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\OpenBalances;
use NimblePlugins\LeadToCash\Services\UninvoicedValue;
use RuntimeException;

final class ContactRepository {

	public function __construct( private readonly Crypto $crypto ) {
	}

	/** @param array<string,mixed> $data */
	public function findOrCreate( array $data, int $userId ): int {
		global $wpdb;
		$table      = $wpdb->prefix . 'nimble_ltc_contacts';
		$emailIndex   = $this->crypto->blindIndex( (string) ( $data['email'] ?? '' ), 'email' );
		$phoneIndexes = PhoneIndex::candidates( $this->crypto, (string) ( $data['phone'] ?? $data['Phone'] ?? '' ), $this->companyCountry() );

		$conditions = array();
		$values     = array();
		if ( $emailIndex !== null ) {
			$conditions[] = 'email_bidx = %s';
			$values[]     = $emailIndex;
		}
		if ( $phoneIndexes !== array() ) {
			$conditions[] = 'phone_bidx IN (' . implode( ',', array_fill( 0, count( $phoneIndexes ), '%s' ) ) . ')';
			$values       = array_merge( $values, $phoneIndexes );
		}

		if ( $conditions !== array() ) {
			$sql = 'SELECT id, pii_cipher FROM %i WHERE company_id = 1 AND (' . implode( ' OR ', $conditions ) . ')' . AccessScope::clauseFor( 'contacts' ) . " ORDER BY CASE WHEN status = 'customer' THEN 0 ELSE 1 END, id ASC LIMIT 1";
			// Conditions are selected only from the two fixed blind-index
			// columns above; all index values and the table use placeholders.
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$existing = $wpdb->get_row( $wpdb->prepare( $sql, ...array_merge( array( $table ), $values ) ), ARRAY_A );
			if ( is_array( $existing ) && (int) ( $existing['id'] ?? 0 ) > 0 ) {
				$this->mergeMissing( (int) $existing['id'], (string) $existing['pii_cipher'], $data );
				return (int) $existing['id'];
			}
		}

		return $this->insertContact( $data, $userId, 'prospect' );
	}

	/**
	 * Inserts a contact unconditionally, skipping the email/phone matching.
	 *
	 * Used when the operator has been shown the existing match and has asked
	 * for a separate record anyway — two companies can share a mailbox, and a
	 * household can share a phone. Public because LeadRepository needs the same
	 * guarantee when an enquiry is confirmed past the duplicate warning.
	 *
	 * @param array<string,mixed> $data
	 */
	public function insertContact( array $data, int $userId, string $status ): int {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_contacts',
			array(
				'public_id'  => wp_generate_uuid4(),
				'company_id' => 1,
				'status'     => $status,
				'pii_cipher' => $this->crypto->encryptArray( $this->sanitizePii( $data ) ),
				'email_bidx' => $this->crypto->blindIndex( (string) ( $data['email'] ?? '' ), 'email' ),
				'phone_bidx' => $this->crypto->blindIndex( (string) ( $data['phone'] ?? $data['Phone'] ?? '' ), 'phone' ),
				'created_by' => max( 0, $userId ),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( $inserted === false ) {
			throw new RuntimeException( 'The contact could not be created.' );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Looks up an already-established customer (status = customer) whose email
	 * or phone blind index matches the given contact details, without creating
	 * or modifying anything. Used to warn an operator before they manually
	 * create a second, disconnected enquiry for a contact who already exists
	 * in the customer register.
	 *
	 * @param array<string,mixed> $data
	 * @return array{public_id:string,name:string}|null
	 */
	/**
	 * The established customer whose email or phone matches these details.
	 *
	 * The two details are checked one at a time rather than in a single OR, so
	 * the answer can say WHICH one matched and with what value. A warning that
	 * only names the other customer leaves the operator guessing; one that says
	 * "the phone number 12 34 56 78 is already on Betina Kabbel" is either
	 * obviously right or obviously wrong at a glance.
	 *
	 * @param array<string,mixed> $data
	 * @return array{public_id:string,name:string,matched_field:string,matched_value:string}|null
	 */
	public function findExistingCustomerByContact( array $data ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_contacts';

		$candidates = array(
			'email' => array( 'email_bidx', (string) ( $data['email'] ?? '' ) ),
			'phone' => array( 'phone_bidx', (string) ( $data['phone'] ?? $data['Phone'] ?? '' ) ),
		);

		foreach ( $candidates as $field => $candidate ) {
			[ $column, $value ] = $candidate;
			$indexes = 'phone' === $field
				? PhoneIndex::candidates( $this->crypto, $value, $this->companyCountry() )
				: array_filter( array( $this->crypto->blindIndex( $value, $field ) ) );
			if ( array() === $indexes ) {
				continue;
			}

			$placeholders = implode( ',', array_fill( 0, count( $indexes ), '%s' ) );
			$sql          = 'SELECT public_id, pii_cipher FROM %i WHERE company_id = 1 AND status = %s AND ' . $column . ' IN (' . $placeholders . ')' . AccessScope::clauseFor( 'contacts' ) . ' LIMIT 1';
			// The column name is one of the two fixed blind-index columns above.
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$row = $wpdb->get_row( $wpdb->prepare( $sql, ...array_merge( array( $table, 'customer' ), array_values( $indexes ) ) ), ARRAY_A );
			if ( ! is_array( $row ) || (string) ( $row['public_id'] ?? '' ) === '' ) {
				continue;
			}

			$pii = $this->crypto->decryptArray( (string) $row['pii_cipher'] );
			return array(
				'public_id'     => (string) $row['public_id'],
				'name'          => ContactPii::displayName( $pii ),
				'matched_field' => $field,
				'matched_value' => trim( $value ),
			);
		}

		return null;
	}

	/**
	 * Det samme opslag, men for en henvendelse der oprettes i hånden.
	 *
	 * findExistingCustomerByContact() ser kun efter en etableret kunde. Det
	 * lod en prospect med en henvendelse i gang slippe igennem, og det er
	 * netop dér dubletten opstår: to ens henvendelser med et døgn imellem.
	 *
	 * Her matches derfor på enhver kontakt, og DuplicateContactPolicy
	 * afgør bagefter, om der er noget at standse op ved. Giver den null,
	 * er kontakten kendt men uden noget i gang - en ny sag på en gammel
	 * bekendt - og så skal der ikke spørges.
	 *
	 * @param array<string,mixed> $data
	 * @return array{public_id:string,name:string,matched_field:string,matched_value:string,kind:string}|null
	 */
	public function findExistingContactForEnquiry( array $data ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_contacts';
		$leads = $wpdb->prefix . 'nimble_ltc_leads';

		$candidates = array(
			'email' => array( 'email_bidx', (string) ( $data['email'] ?? '' ) ),
			'phone' => array( 'phone_bidx', (string) ( $data['phone'] ?? $data['Phone'] ?? '' ) ),
		);

		foreach ( $candidates as $field => $candidate ) {
			[ $column, $value ] = $candidate;
			$indexes = 'phone' === $field
				? PhoneIndex::candidates( $this->crypto, $value, $this->companyCountry() )
				: array_filter( array( $this->crypto->blindIndex( $value, $field ) ) );
			if ( array() === $indexes ) {
				continue;
			}

			$placeholders = implode( ',', array_fill( 0, count( $indexes ), '%s' ) );
			/*
			 * En kunde foretrækkes frem for en prospect, når både en af hver
			 * matcher - samme rækkefølge som findOrCreate(), så advarslen
			 * peger på den samme kontakt, henvendelsen ender på.
			 */
			$sql = 'SELECT id, public_id, status, pii_cipher FROM %i WHERE company_id = 1 AND ' . $column . ' IN (' . $placeholders . ')' . AccessScope::clauseFor( 'contacts' ) . " ORDER BY CASE WHEN status = 'customer' THEN 0 ELSE 1 END, id ASC LIMIT 1";
			// The column name is one of the two fixed blind-index columns above.
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$row = $wpdb->get_row( $wpdb->prepare( $sql, ...array_merge( array( $table ), array_values( $indexes ) ) ), ARRAY_A );
			if ( ! is_array( $row ) || (string) ( $row['public_id'] ?? '' ) === '' ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; the id is bound.
			$statuses = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT status FROM {$leads} WHERE company_id = 1 AND contact_id = %d AND archived_at IS NULL" . AccessScope::clauseFor( 'leads' ),
					(int) $row['id']
				)
			);
			$kind = DuplicateContactPolicy::kindFor(
				(string) ( $row['status'] ?? '' ),
				array_map( 'strval', is_array( $statuses ) ? $statuses : array() )
			);
			if ( $kind === null ) {
				continue;
			}

			$pii = $this->crypto->decryptArray( (string) $row['pii_cipher'] );
			return array(
				'public_id'     => (string) $row['public_id'],
				'name'          => ContactPii::displayName( $pii ),
				'matched_field' => $field,
				'matched_value' => trim( $value ),
				'kind'          => $kind,
			);
		}

		return null;
	}

	/**
	 * Creates a customer straight from the customer register.
	 *
	 * Most customers arrive by winning an enquiry, but a business that is
	 * already a customer — one carried over from another system, say — should
	 * not need a fictional enquiry first.
	 *
	 * An existing contact with the same email or phone is reused and promoted
	 * rather than duplicated, so the history stays on one record. When that
	 * contact is already a customer, the caller is asked to confirm instead,
	 * which is the same guard manual enquiries use.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 * @throws DuplicateCustomerException When an established customer matches and the caller has not confirmed.
	 */
	public function createCustomer( array $data, int $userId ): array {
		if ( empty( $data['confirm_existing_customer'] ) ) {
			$existing = $this->findExistingCustomerByContact( $data );
			if ( $existing !== null ) {
				/*
				 * De fire vaerdier er data om den dublet, der blev fundet - kunde-id,
				 * navn, hvilket felt der matchede og hvad der stod i det. Beskeden er
				 * en fast saetning inde i undtagelsen selv.
				 *
				 * Kodetjekket antager, at det foerste argument til en undtagelse er
				 * tekst, der vises, og beder om en escape. Gjorde man det, ville
				 * kunde-id'et komme ud gennem API'et med HTML-entiteter i, og den, der
				 * skal svare ja eller nej til dubletten, ville se noget forkert.
				 * REST-laget koder svaret som JSON; der er intet HTML at beskytte.
				 */
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Structured data, not a message; the fixed message lives inside the exception.
				throw DuplicateCustomerException::forContact(
					$existing['public_id'],
					$existing['name'],
					$existing['matched_field'],
					$existing['matched_value']
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$pii = ContactPii::normalize( $data );
		if ( ContactPii::displayName( $pii ) === '' ) {
			throw new RuntimeException( 'The customer name is required.' );
		}

		if ( ! empty( $data['confirm_existing_customer'] ) ) {
			// The operator has seen the match and asked for a separate record.
			$id = $this->insertContact( $data, $userId, 'customer' );

			return $this->get( $id );
		}

		$id = $this->findOrCreate( $data, $userId );
		$this->promoteToCustomer( $id );

		/*
		 * findOrCreate() may have matched an existing prospect, and its merge
		 * only fills blanks. What the operator just typed is newer than what
		 * that record holds, so it wins - otherwise the customer silently
		 * opens with the old name and address.
		 */
		$stated = array_filter( $pii, static fn( string $value ): bool => $value !== '' );
		unset( $stated['customer_type'] );
		if ( $stated !== array() ) {
			$stated['customer_type'] = $pii['customer_type'];
			$this->update( $id, $stated );
		}

		return $this->get( $id );
	}

	/**
	 * Fills in blanks on a known contact, without matching on email or phone.
	 *
	 * @param array<string,mixed> $data
	 */
	public function mergeMissingByPublicId( string $publicId, array $data ): int {
		global $wpdb;
		$id = $this->internalIdByPublicId( $publicId );
		if ( $id < 1 ) {
			return 0;
		}

		$cipher = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT pii_cipher FROM %i WHERE id = %d AND company_id = 1' . AccessScope::clauseFor( 'contacts' ) . ' LIMIT 1', $wpdb->prefix . 'nimble_ltc_contacts', $id )
		);
		if ( $cipher !== '' ) {
			$this->mergeMissing( $id, $cipher, $data );
		}

		return $id;
	}

	public function promoteToCustomer( int $id ): void {
		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_contacts',
			array(
				'status'     => 'customer',
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'         => $id,
				'company_id' => 1,
			),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
		if ( $updated === false ) {
			throw new RuntimeException( 'The contact could not be activated as a customer.' );
		}
	}

	public function demoteFromCustomer( int $id ): void {
		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_contacts',
			array(
				'status'            => 'prospect',
				'engagement_status' => 'active',
				'updated_at'        => current_time( 'mysql', true ),
			),
			array(
				'id'         => $id,
				'company_id' => 1,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%d' )
		);
		if ( $updated === false ) {
			throw new RuntimeException( 'The customer conversion could not be reverted.' );
		}
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function update( int $id, array $changes ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_contacts';
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT pii_cipher, engagement_status, excluded_from_figures FROM %i WHERE id = %d AND company_id = 1' . AccessScope::clauseFor( 'contacts' ) . ' LIMIT 1', $table, $id ),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return array();
		}

		$currentPii = $this->sanitizePii( $this->crypto->decryptArray( (string) $row['pii_cipher'] ) );
		$pii        = $currentPii;
		if ( array_key_exists( 'Phone', $changes ) && ! array_key_exists( 'phone', $changes ) ) {
			$changes['phone'] = $changes['Phone'];
		}
		$allowed = ContactPii::fields();
		foreach ( $allowed as $field ) {
			if ( array_key_exists( $field, $changes ) ) {
				$pii[ $field ] = $changes[ $field ];
			}
		}
		foreach ( array( 'work', 'billing' ) as $prefix ) {
			$parts = array( $prefix . '_street', $prefix . '_postcode', $prefix . '_city' );
			$sentParts = array_filter( $parts, static fn( string $key ): bool => array_key_exists( $key, $changes ) );
			if ( array_key_exists( $prefix . '_address', $changes ) && $sentParts === array() ) {
				// Only the composed address was sent: let it be re-split rather
				// than letting the stored parts overwrite it again.
				foreach ( $parts as $key ) {
					$pii[ $key ] = '';
				}
			}
		}
		$pii = $this->sanitizePii( $pii );

		$fields  = array();
		$formats = array();
		if ( $pii !== $currentPii ) {
			$fields['pii_cipher'] = $this->crypto->encryptArray( $pii );
			$fields['email_bidx'] = $this->crypto->blindIndex( (string) ( $pii['email'] ?? '' ), 'email' );
			$fields['phone_bidx'] = $this->crypto->blindIndex( (string) ( $pii['phone'] ?? '' ), 'phone' );
			$formats               = array( '%s', '%s', '%s' );
		}
		/*
		 * Kunden tæller ikke med i tallene. Regnskabet rører det ikke - se
		 * FiguresScope for hvorfor det er et filter og ikke en sletning.
		 */
		if ( array_key_exists( 'excluded_from_figures', $changes ) ) {
			$excluded = empty( $changes['excluded_from_figures'] ) ? 0 : 1;
			if ( $excluded !== (int) ( $row['excluded_from_figures'] ?? 0 ) ) {
				$fields['excluded_from_figures'] = $excluded;
				$formats[]                       = '%d';
				FiguresScope::forget();
			}
		}
		if ( array_key_exists( 'engagement_status', $changes ) ) {
			$status = (string) $changes['engagement_status'] === 'completed' ? 'completed' : 'active';
			if ( $status !== (string) ( $row['engagement_status'] ?? 'active' ) ) {
				$fields['engagement_status'] = $status;
				$formats[]                   = '%s';
			}
		}

		if ( $fields === array() ) {
			return $this->get( $id );
		}
		$fields['updated_at'] = current_time( 'mysql', true );
		$formats[]            = '%s';

		$updated = $wpdb->update(
			$table,
			$fields,
			array(
				'id'         => $id,
				'company_id' => 1,
			),
			$formats,
			array( '%d', '%d' )
		);

		if ( $updated === false ) {
			throw new RuntimeException( 'The contact could not be updated.' );
		}

		return $this->get( $id );
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function updateByPublicId( string $publicId, array $changes ): array {
		$id = $this->internalIdByPublicId( $publicId );
		return $id > 0 ? $this->update( $id, $changes ) : array();
	}

	/** @return array<string,mixed> */
	public function get( int $id ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, public_id, status, engagement_status, excluded_from_figures, pii_cipher, created_at, updated_at FROM {$wpdb->prefix}nimble_ltc_contacts WHERE id = %d AND company_id = 1" . AccessScope::clauseFor( 'contacts' ), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	/** @return array<string,mixed> */
	public function getByPublicId( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, public_id, status, engagement_status, excluded_from_figures, pii_cipher, created_at, updated_at FROM {$wpdb->prefix}nimble_ltc_contacts WHERE public_id = %s AND company_id = 1" . AccessScope::clauseFor( 'contacts' ) . " LIMIT 1", $publicId ),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	public function internalIdByPublicId( string $publicId ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}nimble_ltc_contacts WHERE public_id = %s AND company_id = 1" . AccessScope::clauseFor( 'contacts' ) . " LIMIT 1",
				$publicId
			)
		);
	}

	/**
	 * Returns the canonical contact plus historical duplicate contact rows that
	 * resolve to the same exact email or phone blind index. This keeps pre-sale
	 * history visible for customers created before contact de-duplication became
	 * reliable, without matching on fuzzy names or addresses.
	 *
	 * @return list<int>
	 */
	public function relatedInternalIdsByPublicId( string $publicId ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_contacts';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,email_bidx,phone_bidx FROM %i WHERE company_id = 1 AND public_id = %s' . AccessScope::clauseFor( 'contacts' ) . ' LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || (int) ( $row['id'] ?? 0 ) < 1 ) {
			return array();
		}

		$ids        = array( (int) $row['id'] );
		$conditions = array();
		$params     = array( $table );

		$emailIndex = trim( (string) ( $row['email_bidx'] ?? '' ) );
		$phoneIndex = trim( (string) ( $row['phone_bidx'] ?? '' ) );
		if ( $emailIndex !== '' ) {
			$conditions[] = 'email_bidx = %s';
			$params[]     = $emailIndex;
		}
		if ( $phoneIndex !== '' ) {
			$conditions[] = 'phone_bidx = %s';
			$params[]     = $phoneIndex;
		}

		if ( $conditions !== array() ) {
			$sql = 'SELECT id FROM %i WHERE company_id = 1 AND (' . implode( ' OR ', $conditions ) . ')' . AccessScope::clauseFor( 'contacts' ) . ' ORDER BY id ASC';
			// Conditions are selected only from fixed blind-index columns above.
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$matched = $wpdb->get_col( $wpdb->prepare( $sql, ...$params ) );
			foreach ( is_array( $matched ) ? $matched : array() as $id ) {
				if ( (int) $id > 0 ) {
					$ids[] = (int) $id;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int}
	 */
	public function listCustomers( int $page = 1, int $perPage = 100, string $search = '', string $sortBy = 'last_activity', string $sortDir = 'desc' ): array {
		global $wpdb;
		$page     = max( 1, $page );
		$perPage  = min( 250, max( 1, $perPage ) );
		$search   = trim( $search );
		$sortBy   = in_array( $sortBy, array( 'name', 'address', 'status', 'outstanding', 'last_activity' ), true ) ? $sortBy : 'last_activity';
		$sortDir  = $sortDir === 'asc' ? 'asc' : 'desc';
		$contacts = $wpdb->prefix . 'nimble_ltc_contacts';
		$leads    = $wpdb->prefix . 'nimble_ltc_leads';
		$jobs     = $wpdb->prefix . 'nimble_ltc_jobs';
		$invoices = $wpdb->prefix . 'nimble_ltc_invoices';

		/*
		 * Name/address live only inside the encrypted pii_cipher blob, so they
		 * cannot be ordered in SQL. The fast path below (default sort, no
		 * search) is the common case and stays a single indexed query; any
		 * other sort, or an active search, decrypts every customer row and
		 * sorts/paginates in PHP — the same approach the search branch below
		 * already used before per-column sorting existed.
		 */
		if ( $search === '' && $sortBy === 'last_activity' && $sortDir === 'desc' ) {
			$total  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id=1 AND status=%s' . AccessScope::clauseFor( 'contacts' ), $contacts, 'customer' ) );
			$offset = ( $page - 1 ) * $perPage;
			$rows   = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.id,c.public_id,c.status,c.engagement_status,c.excluded_from_figures,c.pii_cipher,c.created_at,c.updated_at,
                        COALESCE(l.lead_count,0) AS lead_count,
                        COALESCE(l.open_lead_count,0) AS open_lead_count,
                        COALESCE(j.job_count,0) AS job_count,
                        COALESCE(i.invoice_count,0) AS invoice_count,
                        COALESCE(i.outstanding_minor,0) AS outstanding_minor,
                        COALESCE(i.outstanding_subtotal_minor,0) AS outstanding_subtotal_minor,
                        COALESCE(i.invoiced_net_subtotal_minor,0) AS invoiced_net_subtotal_minor,
                        l.latest_lead_at,j.latest_job_at,i.latest_invoice_at
                 FROM %i c
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS lead_count,
                            SUM(CASE WHEN status NOT IN (" . LeadRepository::closedSqlList() . ") THEN 1 ELSE 0 END) AS open_lead_count,
                            MAX(updated_at) AS latest_lead_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) l ON l.contact_id=c.id
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS job_count,MAX(updated_at) AS latest_job_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) j ON j.contact_id=c.id
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS invoice_count,
                            SUM(CASE WHEN status IN ('finalized','booked','sent') THEN total_minor ELSE 0 END) AS outstanding_minor,
                            SUM(CASE WHEN status IN ('finalized','booked','sent') THEN subtotal_minor ELSE 0 END) AS outstanding_subtotal_minor,
                            SUM(CASE WHEN status IN ('finalized','booked','sent','paid') THEN subtotal_minor ELSE 0 END) AS invoiced_net_subtotal_minor,
                            MAX(updated_at) AS latest_invoice_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) i ON i.contact_id=c.id
                 WHERE c.company_id=1 AND c.status='customer'" . AccessScope::clauseFor( 'contacts', 'c' ) . " ORDER BY GREATEST(c.updated_at,COALESCE(l.latest_lead_at,c.updated_at),COALESCE(j.latest_job_at,c.updated_at),COALESCE(i.latest_invoice_at,c.updated_at)) DESC,c.id DESC LIMIT %d OFFSET %d",
					$contacts,
					$leads,
					$jobs,
					$invoices,
					$perPage,
					$offset
				),
				ARRAY_A
			);
			$items  = array_map( fn ( array $row ): array => $this->hydrateCustomerListRow( $row ), is_array( $rows ) ? $rows : array() );
			return array( 'items' => array_values( $items ), 'total' => $total, 'page' => $page, 'per_page' => $perPage );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id,c.public_id,c.status,c.engagement_status,c.excluded_from_figures,c.pii_cipher,c.created_at,c.updated_at,
                        COALESCE(l.lead_count,0) AS lead_count,
                        COALESCE(l.open_lead_count,0) AS open_lead_count,
                        COALESCE(j.job_count,0) AS job_count,
                        COALESCE(i.invoice_count,0) AS invoice_count,
                        COALESCE(i.outstanding_minor,0) AS outstanding_minor,
                        COALESCE(i.outstanding_subtotal_minor,0) AS outstanding_subtotal_minor,
                        COALESCE(i.invoiced_net_subtotal_minor,0) AS invoiced_net_subtotal_minor,
                        l.latest_lead_at,j.latest_job_at,i.latest_invoice_at
                 FROM %i c
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS lead_count,
                            SUM(CASE WHEN status NOT IN (" . LeadRepository::closedSqlList() . ") THEN 1 ELSE 0 END) AS open_lead_count,
                            MAX(updated_at) AS latest_lead_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) l ON l.contact_id=c.id
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS job_count,MAX(updated_at) AS latest_job_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) j ON j.contact_id=c.id
                 LEFT JOIN (
                     SELECT contact_id,COUNT(*) AS invoice_count,
                            SUM(CASE WHEN status IN ('finalized','booked','sent') THEN total_minor ELSE 0 END) AS outstanding_minor,
                            SUM(CASE WHEN status IN ('finalized','booked','sent') THEN subtotal_minor ELSE 0 END) AS outstanding_subtotal_minor,
                            SUM(CASE WHEN status IN ('finalized','booked','sent','paid') THEN subtotal_minor ELSE 0 END) AS invoiced_net_subtotal_minor,
                            MAX(updated_at) AS latest_invoice_at
                     FROM %i WHERE company_id=1 GROUP BY contact_id
                 ) i ON i.contact_id=c.id
                 WHERE c.company_id=1 AND c.status='customer'" . AccessScope::clauseFor( 'contacts', 'c' ) . "",
				$contacts,
				$leads,
				$jobs,
				$invoices
			),
			ARRAY_A
		);

		$needle = $search !== '' ? ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search ) ) : '';
		$items  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item = $this->hydrateCustomerListRow( $row );
			if ( $needle !== '' ) {
				$haystackRaw = implode( ' ', array( (string) ( $item['name'] ?? '' ), (string) ( $item['company_name'] ?? '' ), (string) ( $item['contact_person'] ?? '' ), (string) ( $item['cvr'] ?? '' ), (string) ( $item['email'] ?? '' ), (string) ( $item['phone'] ?? '' ), (string) ( $item['work_address'] ?? '' ), (string) ( $item['billing_address'] ?? '' ) ) );
				$haystack    = function_exists( 'mb_strtolower' ) ? mb_strtolower( $haystackRaw ) : strtolower( $haystackRaw );
				if ( ! str_contains( $haystack, $needle ) ) {
					continue;
				}
			}
			$items[] = $item;
		}

		usort( $items, function ( array $a, array $b ) use ( $sortBy ): int {
			return $this->compareCustomerRows( $a, $b, $sortBy );
		} );
		if ( $sortDir === 'desc' ) {
			$items = array_reverse( $items );
		}

		$total  = count( $items );
		$offset = ( $page - 1 ) * $perPage;
		return array( 'items' => array_values( array_slice( $items, $offset, $perPage ) ), 'total' => $total, 'page' => $page, 'per_page' => $perPage );
	}

	/**
	 * Sorting on an address means sorting on the street, so "Vestergade 12"
	 * lands under V and not under its postcode.
	 *
	 * @param array<string,mixed> $row
	 */
	private function sortableAddress( array $row ): string {
		foreach ( array( 'work_street', 'billing_street', 'work_address', 'billing_address' ) as $key ) {
			$value = trim( (string) ( $row[ $key ] ?? '' ) );
			if ( $value !== '' ) {
				return $value;
			}
		}

		return '';
	}

	/** @param array<string,mixed> $a @param array<string,mixed> $b */
	private function compareCustomerRows( array $a, array $b, string $sortBy ): int {
		switch ( $sortBy ) {
			case 'name':
				return strcasecmp( (string) ( $a['name'] ?? '' ), (string) ( $b['name'] ?? '' ) );
			case 'address':
				$addressA = $this->sortableAddress( $a );
				$addressB = $this->sortableAddress( $b );
				return strcasecmp( $addressA, $addressB );
			case 'status':
				return strcasecmp( (string) ( $a['engagement_status'] ?? 'active' ), (string) ( $b['engagement_status'] ?? 'active' ) );
			case 'outstanding':
				return ( (int) ( $a['outstanding_minor'] ?? 0 ) ) <=> ( (int) ( $b['outstanding_minor'] ?? 0 ) );
			default:
				return strcmp( (string) ( $a['last_activity_at'] ?? '' ), (string) ( $b['last_activity_at'] ?? '' ) );
		}
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrateCustomerListRow( array $row ): array {
		$item                      = $this->hydrate( $row );
		$item['lead_count']        = (int) ( $row['lead_count'] ?? 0 );
		$item['open_lead_count']   = (int) ( $row['open_lead_count'] ?? 0 );
		$item['job_count']         = (int) ( $row['job_count'] ?? 0 );
		/*
		 * The aggregate joins count every invoice on the customer, not only the
		 * work this request may see, so a restricted user would be handed the
		 * customer's outstanding balance on a list they are otherwise allowed
		 * to open. Invoicing is not a consultant's business at any level.
		 */
		$restricted = AccessScope::restrictedNow();
		$item['invoice_count']            = $restricted ? 0 : (int) ( $row['invoice_count'] ?? 0 );
		// What is still owed, part payments and credit notes taken off.
		$owed                             = ( new OpenBalances( $this->crypto ) )->byContact()[ (int) ( $row['id'] ?? 0 ) ] ?? array( 'total_minor' => 0, 'subtotal_minor' => 0 );
		$item['outstanding_minor']        = $restricted ? 0 : (int) $owed['total_minor'];
		$item['outstanding_ex_vat_minor'] = $restricted ? 0 : (int) $owed['subtotal_minor'];
		/*
		 * Hvad der er faktureret, ikke hvad der mangler at blive betalt.
		 *
		 * De to er blevet forvekslet, og det er til at forstaa: en kunde med en
		 * betalt faktura paa 20.000 stod med 0,00 kr. i listen, fordi 0 var det
		 * rigtige svar paa et andet spoergsmaal end det, man laeste den som.
		 *
		 * Summen er subtotalerne paa bogfoerte bilag. Kreditnotaer er negative
		 * raekker i den samme tabel, saa de traekker fra af sig selv, og hvert
		 * bilag taelles én gang. Kilden er den samme tabel som udestaaende
		 * regnes af - der opstaar ingen ny oekonomisk sandhed her.
		 */
		$item['invoiced_net_ex_vat_minor'] = $restricted ? 0 : (int) ( $row['invoiced_net_subtotal_minor'] ?? 0 );
		/*
		 * Hvad der staar paa kundens opgaver uden at vaere faktureret endnu.
		 *
		 * Budgettet paa opgaven, eller - er der ingen opgave - estimatet paa
		 * henvendelsen. Ikke en pris kunden har accepteret, derfor "estimeret".
		 * Listen viste 0 kr. for en kunde med 20.000 paa en opgave og 0 kr. for
		 * en kunde med 41.907 i estimat; begge tal var rigtige om fakturering,
		 * og begge gange manglede der et tal ved siden af.
		 */
		$estimated = ( new UninvoicedValue( $this->crypto ) )->detailsByContact()[ (int) ( $row['id'] ?? 0 ) ]
			?? array( 'budget' => 0, 'estimate' => 0, 'total' => 0, 'jobs' => 0 );
		$item['estimated_not_invoiced_ex_vat_minor'] = $restricted ? 0 : (int) $estimated['total'];
		/*
		 * Og delt op efter hvor tallet kommer fra.
		 *
		 * De to er ikke lige meget vaerd. Et budget staar paa en opgave, der
		 * findes; et estimat er et tal, nogen skoennede paa en henvendelse. Det
		 * samlede tal kunne ikke efterproeves, fordi man ikke kunne se hvad der
		 * var hvad - og det var netop derfor, kundelistens total ikke kunne
		 * stemmes af mod rapporten.
		 */
		$item['job_budget_not_invoiced_ex_vat_minor'] = $restricted ? 0 : (int) $estimated['budget'];
		$item['lead_estimate_not_invoiced_ex_vat_minor'] = $restricted ? 0 : (int) $estimated['estimate'];
		/* Hvad kunden er vaerd i alt: regningen plus det, der ligger og venter. */
		$item['total_value_ex_vat_minor'] = $restricted
			? 0
			: (int) $item['invoiced_net_ex_vat_minor'] + (int) $estimated['total'];
		$item['last_activity_at']  = max( array_filter( array( (string) ( $row['updated_at'] ?? '' ), (string) ( $row['latest_lead_at'] ?? '' ), (string) ( $row['latest_job_at'] ?? '' ), (string) ( $row['latest_invoice_at'] ?? '' ) ) ) ) ?: (string) ( $row['updated_at'] ?? '' );
		return $item;
	}

	public function countCustomers(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}nimble_ltc_contacts WHERE company_id = 1 AND status = 'customer' AND excluded_from_figures = 0" . AccessScope::clauseFor( 'contacts' ) );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		$excluded = ! empty( $row['excluded_from_figures'] );
		unset( $row['excluded_from_figures'] );
		$pii = $this->sanitizePii( $this->crypto->decryptArray( (string) $row['pii_cipher'] ) );
		unset( $row['pii_cipher'], $row['id'], $row['lead_count'], $row['open_lead_count'], $row['job_count'], $row['invoice_count'], $row['outstanding_minor'], $row['outstanding_subtotal_minor'], $row['invoiced_net_subtotal_minor'], $row['latest_lead_at'], $row['latest_job_at'], $row['latest_invoice_at'] );
		$row['excluded_from_figures'] = $excluded;
		return array_merge( $row, $pii );
	}

	/** @param array<string,mixed> $incoming */
	private function mergeMissing( int $id, string $cipher, array $incoming ): void {
		$current       = $this->sanitizePii( $this->crypto->decryptArray( $cipher ) );
		$cleanIncoming = $this->sanitizePii( $incoming );
		$changes       = array();
		$promoting     = $cleanIncoming['customer_type'] === ContactPii::TYPE_COMPANY
			&& $current['customer_type'] !== ContactPii::TYPE_COMPANY
			&& trim( $current['company_name'] ) === ''
			&& trim( $current['cvr'] ) === '';
		if ( $promoting ) {
			$changes['customer_type'] = ContactPii::TYPE_COMPANY;
		}
		foreach ( $cleanIncoming as $field => $value ) {
			if ( $field === 'customer_type' ) {
				continue;
			}
			if ( $value !== '' && trim( (string) ( $current[ $field ] ?? '' ) ) === '' ) {
				$changes[ $field ] = $value;
			}
		}
		if ( $changes !== array() ) {
			$this->update( $id, $changes );
		}
	}

	/** The company's own country, which decides what a national number looks like. */
	private function companyCountry(): string {
		$settings = (array) get_option( 'nimble_ltc_company_settings', array() );
		return ContactPii::sanitizeCountry( (string) ( $settings['country'] ?? '' ) );
	}

	/** @param array<string,mixed> $data @return array<string,string> */
	private function sanitizePii( array $data ): array {
		return ContactPii::normalize( $data );
	}

}
