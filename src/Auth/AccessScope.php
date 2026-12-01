<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Auth;

use WP_User;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * What a restricted user is allowed to see.
 *
 * A consultant starts with nothing. An administrator grants them a customer, an
 * enquiry or a single job, and the grant resolves downwards: a customer carries
 * its enquiries, quotes, jobs and documents; an enquiry carries the quotes and
 * jobs that grew out of it; a job carries only itself.
 *
 * Grants live in their own table, written only by the access controller.
 *
 * They were briefly kept in the responsibilities table, which has the same
 * shape. That was wrong: responsibility is written by ordinary product code
 * from the request body, so creating a job on somebody else's customer with
 * responsible_user_ids set to yourself granted you that customer. Authorisation
 * and "who is working on this" must not be the same row.
 *
 * Every method returns ids. The decision to apply them belongs to the
 * repositories and controllers: this class never decides what a request may do,
 * only what it may reach.
 */
final class AccessScope {

	public const GRANT_TYPES = array( 'contact', 'lead', 'job' );

	/** @var array<int,array<string,list<int>>> Resolved once per request, per user. */
	private static array $resolved = array();

	/**
	 * Whether this user's reads have to be narrowed at all.
	 *
	 * Administrators and ordinary colleagues see the company's work; only a
	 * consultant is restricted. Anything that cannot identify the user is
	 * treated as restricted, because failing closed is the only safe default
	 * for a question about access.
	 */
	public static function isRestricted( WP_User|int|null $user ): bool {
		if ( null === $user ) {
			return true;
		}
		/*
		 * Spoerg hvad brugeren maa, ikke hvem hun er. Indtil 27-11-2026 stod
		 * der isConsultant() her, og saa var "begraenset" det samme som ét
		 * rollenavn. Det holder ikke, naar en virksomhed selv kan lave roller:
		 * saa er svaret et sæt tilladelser, og AccessPolicy er det sted, det
		 * slaas op. Konsulenten er fortsat den eneste indbyggede rolle, der
		 * svarer ja.
		 */
		return AccessPolicy::reachIsNarrowed( $user );
	}

	/**
	 * The signed-in LTC user, as WordPress knows them.
	 *
	 * SessionService::currentUser() calls wp_set_current_user() once the LTC
	 * session is validated, so the ordinary WordPress accessor is already the
	 * right answer here. Reading it rather than threading a user through every
	 * repository is what keeps this change from rewriting sixty method
	 * signatures - and it means a caller cannot forget to pass the user.
	 */
	public static function currentUserId(): int {
		return (int) get_current_user_id();
	}

	/** Whether the user behind this request has to be narrowed. */
	public static function restrictedNow(): bool {
		$id = self::currentUserId();

		return $id > 0 && AccessPolicy::reachIsNarrowed( $id );
	}

	/**
	 * An AND fragment for a query, or an empty string for an unrestricted user.
	 *
	 * Callers append it directly:
	 *
	 *     WHERE j.company_id=1" . AccessScope::clauseFor( 'jobs', 'j' ) . "
	 *
	 * Every id in it has been through intval(), so there is nothing to prepare.
	 * An unknown entity name yields 1=0 rather than an empty string: a typo has
	 * to fail closed, not silently remove the restriction.
	 */
	public static function clauseFor( string $entity, string $alias = '' ): string {
		if ( ! self::restrictedNow() ) {
			return '';
		}

		$userId = self::currentUserId();
		$prefix = '' === $alias ? '' : $alias . '.';

		switch ( $entity ) {
			case 'jobs':
				return ' AND ' . self::sqlIn( $prefix . 'id', self::jobIds( $userId ) );
			case 'leads':
				return ' AND ' . self::sqlIn( $prefix . 'id', self::leadIds( $userId ) );
			case 'quotes':
				return ' AND ' . self::sqlIn( $prefix . 'id', self::quoteIds( $userId ) );
			case 'contacts':
				return ' AND ' . self::sqlIn( $prefix . 'id', self::contactIds( $userId ) );
			case 'documents':
				/*
				 * Uploads carry both the enquiry and the customer, so matching
				 * on the wide customer set would have handed a consultant every
				 * document filed on that customer's other enquiries. A document
				 * is theirs when it belongs to an enquiry they hold, when the
				 * customer was granted outright, or when it is filed on the
				 * customer with no enquiry at all.
				 */
				return ' AND (' . self::sqlIn( $prefix . 'lead_id', self::leadIds( $userId ) )
					. ' OR ' . self::sqlIn( $prefix . 'contact_id', self::ownedContactIds( $userId ) )
					. ' OR (' . $prefix . 'lead_id IS NULL AND ' . self::sqlIn( $prefix . 'contact_id', self::contactIds( $userId ) ) . '))';
			case 'invoices':
				/*
				 * Samme omhu som 'documents' ovenfor, og af samme grund.
				 *
				 * Et bilag peger paa en opgave, paa en henvendelse, eller paa
				 * ingen af delene. I det sidste tilfaelde hoerer det kun til,
				 * hvis kunden er tildelt *udtrykkeligt* - det brede kundesaet
				 * ville give bilagene paa den kundes oevrige henvendelser med,
				 * og dem er hun ikke tildelt.
				 */
				return ' AND (' . self::sqlIn( $prefix . 'job_id', self::jobIds( $userId ) )
					. ' OR ' . self::sqlIn( $prefix . 'lead_id', self::leadIds( $userId ) )
					. ' OR (' . $prefix . 'job_id IS NULL AND ' . $prefix . 'lead_id IS NULL AND '
					. self::sqlIn( $prefix . 'contact_id', self::ownedContactIds( $userId ) ) . '))';
			default:
				return ' AND 1=0';
		}
	}

	/** Whether a resolved row id is inside this request's scope. */
	public static function allows( string $entity, int $id ): bool {
		if ( ! self::restrictedNow() ) {
			return true;
		}
		if ( $id <= 0 ) {
			return false;
		}

		$userId = self::currentUserId();
		switch ( $entity ) {
			case 'jobs':
				return in_array( $id, self::jobIds( $userId ), true );
			case 'leads':
				return in_array( $id, self::leadIds( $userId ), true );
			case 'quotes':
				return in_array( $id, self::quoteIds( $userId ), true );
			case 'contacts':
				return in_array( $id, self::contactIds( $userId ), true );
			default:
				return false;
		}
	}

	/** Grants exactly as stored, without resolving them downwards. */
	public static function grants( int $userId ): array {
		global $wpdb;
		if ( $userId <= 0 ) {
			return array();
		}

		$table = $wpdb->prefix . 'nimble_ltc_access_grants';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, not input.
				"SELECT entity_type, entity_id FROM {$table} WHERE company_id = 1 AND user_id = %d AND entity_type IN ('contact','lead','job') ORDER BY entity_type, entity_id",
				$userId
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	public static function grant( int $userId, string $type, int $entityId ): bool {
		global $wpdb;
		if ( $userId <= 0 || $entityId <= 0 || ! in_array( $type, self::GRANT_TYPES, true ) ) {
			return false;
		}

		/*
		 * The result is returned rather than assumed. A missing table - the
		 * shape of a half-finished upgrade - would otherwise let the screen
		 * report that access had been granted while nothing was stored.
		 */
		$written = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				"INSERT IGNORE INTO {$wpdb->prefix}nimble_ltc_access_grants (company_id, user_id, entity_type, entity_id, created_at) VALUES (1, %d, %s, %d, %s)",
				$userId,
				$type,
				$entityId,
				current_time( 'mysql', true )
			)
		);
		self::forget( $userId );

		return false !== $written;
	}

	public static function revoke( int $userId, string $type, int $entityId ): bool {
		global $wpdb;
		if ( $userId <= 0 || $entityId <= 0 || ! in_array( $type, self::GRANT_TYPES, true ) ) {
			return false;
		}

		$wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_access_grants',
			array( 'company_id' => 1, 'user_id' => $userId, 'entity_type' => $type, 'entity_id' => $entityId ),
			array( '%d', '%d', '%s', '%d' )
		);
		self::forget( $userId );

		return true;
	}

	/** Drop the memoised resolution, after a grant changes. */
	public static function forget( int $userId ): void {
		unset( self::$resolved[ $userId ] );
	}

	/** @return list<int> Enquiries this user may reach. */
	public static function leadIds( int $userId ): array {
		return self::resolve( $userId )['leads'];
	}

	/** @return list<int> Jobs this user may reach. */
	public static function jobIds( int $userId ): array {
		return self::resolve( $userId )['jobs'];
	}

	/** @return list<int> Quotes this user may reach. */
	public static function quoteIds( int $userId ): array {
		return self::resolve( $userId )['quotes'];
	}

	/**
	 * @return list<int> Customers this user may open.
	 *
	 * Wider than the granted customers: a consultant given one enquiry still
	 * needs the customer's address and telephone number to do the work. It does
	 * not follow that they may see that customer's other enquiries or jobs -
	 * those are filtered separately, by leadIds() and jobIds().
	 */
	public static function contactIds( int $userId ): array {
		return self::resolve( $userId )['contacts'];
	}

	/** @return list<int> Customers granted outright, whose whole history is open. */
	public static function ownedContactIds( int $userId ): array {
		return self::resolve( $userId )['owned_contacts'];
	}

	/**
	 * A WHERE fragment for one column, safe to interpolate.
	 *
	 * Returns a condition that is never empty: with no grants it yields a
	 * fragment that matches nothing, so a caller that forgets to handle the
	 * empty case still shows nothing rather than everything. That asymmetry is
	 * deliberate - the failure mode of this function has to be an empty list,
	 * never someone else's data.
	 */
	/**
	 * En IN-klausul af heltal, og kun af heltal.
	 *
	 * Det her er stedet, hele adgangsbegrænsningen hviler på, så invarianten
	 * står skrevet: hver eneste værdi går gennem intval() og bliver derefter
	 * kasseret, hvis den ikke er større end nul. Der findes ingen vej, hvor en
	 * streng fra en bruger kan ende i det, der returneres. Kolonnenavnet kommer
	 * fra clauseFor(), hvor det er en konstant i koden - aldrig fra input.
	 *
	 * Derfor er der ingen pladsholdere: der er ikke noget at binde. WordPress'
	 * kodetjek kan ikke se det og melder klausulen som ubeskyttet hvert eneste
	 * sted, den bruges. De filer bærer en undtagelse, der peger herpå.
	 *
	 * Ændres denne funktion, så den kan returnere noget andet end tal, falder
	 * den antagelse - og så skal undtagelserne fjernes igen.
	 */
	public static function sqlIn( string $column, array $ids ): string {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$ids = array_values( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) );
		if ( array() === $ids ) {
			return '1=0';
		}

		return $column . ' IN (' . implode( ',', $ids ) . ')';
	}

	/** @return array{leads:list<int>,jobs:list<int>,quotes:list<int>,contacts:list<int>,owned_contacts:list<int>} */
	private static function resolve( int $userId ): array {
		if ( isset( self::$resolved[ $userId ] ) ) {
			return self::$resolved[ $userId ];
		}

		$empty = array( 'leads' => array(), 'jobs' => array(), 'quotes' => array(), 'contacts' => array(), 'owned_contacts' => array() );
		if ( $userId <= 0 ) {
			return $empty;
		}

		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';

		$grantedContacts = array();
		$grantedLeads    = array();
		$grantedJobs     = array();
		foreach ( self::grants( $userId ) as $row ) {
			$id = (int) ( $row['entity_id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			switch ( (string) ( $row['entity_type'] ?? '' ) ) {
				case 'contact':
					$grantedContacts[] = $id;
					break;
				case 'lead':
					$grantedLeads[] = $id;
					break;
				case 'job':
					$grantedJobs[] = $id;
					break;
			}
		}

		if ( array() === $grantedContacts && array() === $grantedLeads && array() === $grantedJobs ) {
			self::$resolved[ $userId ] = $empty;
			return $empty;
		}

		// A granted customer carries every enquiry on that customer.
		if ( array() !== $grantedContacts ) {
			$rows = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int by sqlIn(); table name from $wpdb->prefix.
				"SELECT id FROM {$prefix}leads WHERE " . self::sqlIn( 'contact_id', $grantedContacts )
			);
			$grantedLeads = array_merge( $grantedLeads, array_map( 'intval', (array) $rows ) );
		}

		// A granted customer or enquiry carries the jobs beneath it.
		$jobConditions = array();
		if ( array() !== $grantedContacts ) {
			$jobConditions[] = self::sqlIn( 'contact_id', $grantedContacts );
		}
		if ( array() !== $grantedLeads ) {
			$jobConditions[] = self::sqlIn( 'lead_id', $grantedLeads );
		}
		if ( array() !== $jobConditions ) {
			$rows        = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int by sqlIn().
				"SELECT id FROM {$prefix}jobs WHERE " . implode( ' OR ', $jobConditions )
			);
			$grantedJobs = array_merge( $grantedJobs, array_map( 'intval', (array) $rows ) );
		}

		$leads = self::clean( $grantedLeads );
		$jobs  = self::clean( $grantedJobs );

		// Quotes follow their enquiry, their job, or an outright granted customer.
		$quoteConditions = array();
		if ( array() !== $grantedContacts ) {
			$quoteConditions[] = self::sqlIn( 'contact_id', $grantedContacts );
		}
		if ( array() !== $leads ) {
			$quoteConditions[] = self::sqlIn( 'lead_id', $leads );
		}
		if ( array() !== $jobs ) {
			$quoteConditions[] = self::sqlIn( 'job_id', $jobs );
		}
		$quotes = array();
		if ( array() !== $quoteConditions ) {
			$rows   = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int by sqlIn().
				"SELECT id FROM {$prefix}quotes WHERE " . implode( ' OR ', $quoteConditions )
			);
			$quotes = self::clean( array_map( 'intval', (array) $rows ) );
		}

		// The customers behind everything reachable, so the work can be done.
		$contacts = $grantedContacts;
		foreach ( array( array( 'leads', $leads ), array( 'jobs', $jobs ), array( 'quotes', $quotes ) ) as [$table, $ids] ) {
			if ( array() === $ids ) {
				continue;
			}
			$rows     = $wpdb->get_col(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- ids are cast to int by sqlIn().
				"SELECT contact_id FROM {$prefix}{$table} WHERE " . self::sqlIn( 'id', $ids )
			);
			$contacts = array_merge( $contacts, array_map( 'intval', (array) $rows ) );
		}

		$result = array(
			'leads'          => $leads,
			'jobs'           => $jobs,
			'quotes'         => $quotes,
			'contacts'       => self::clean( $contacts ),
			'owned_contacts' => self::clean( $grantedContacts ),
		);

		self::$resolved[ $userId ] = $result;

		return $result;
	}

	/** @return list<int> */
	private static function clean( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		$ids = array_filter( $ids, static fn ( int $id ): bool => $id > 0 );

		return array_values( array_unique( $ids ) );
	}
}
