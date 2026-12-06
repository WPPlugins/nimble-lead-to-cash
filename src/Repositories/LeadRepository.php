<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant as the line above: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, and every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in one place.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;

final class LeadRepository {

	/**
	 * Every source an enquiry may carry. The first eight are editable; the last
	 * two are only ever set by the intake, but they belong here all the same -
	 * a value the intake can legitimately write must be a value this repository
	 * recognises, or creation silently rewrites it.
	 */
	/**
	 * Where an enquiry came from.
	 *
	 * Paid and organic are deliberately NOT separate values here. Google Ads
	 * and a Google search are both Google; what separates them is the medium,
	 * below. Splitting them into sources would mean a report that cannot say
	 * "everything from Google" without knowing every variant that exists, and
	 * a list that grows by one every time a channel is added.
	 *
	 * 'no_consent' is not a channel but the honest answer when there is none:
	 * the tracking ran and the visitor declined statistics, so nothing was
	 * stored. Filing those under "contact form" answers how they wrote rather
	 * than where they came from, and hides that the question was asked at all.
	 */
	public const SOURCES = array( 'manual', 'phone', 'website', 'direct', 'meta', 'google', 'bing', 'other_search', 'referral', 'no_consent', 'unknown', 'contact_form', 'other_form', 'bbr_direct', 'price_calculator' );

	/**
	 * How the visit arrived, beside where from.
	 *
	 * The pair is the same one Google Ads, Analytics and UTM links use, so the
	 * numbers here can be held up against the numbers there: google + cpc is
	 * an advert, google + organic is a search result, meta + social is a post.
	 */
	public const MEDIUMS = array( 'cpc', 'organic', 'social', 'referral', 'none', 'email' );

	/**
	 * One rule for what may be stored as a source, used by every write path.
	 *
	 * Creation used to accept any string at all while updating validated, so the
	 * same value could be refused on the edit screen and accepted through the
	 * API. Anything unrecognised falls back to 'manual' rather than being
	 * refused, which is how the status field beside it has always behaved.
	 */
	/**
	 * The medium, in the vocabulary above where it can be recognised.
	 *
	 * Known spellings of the same thing are folded together - an ad platform
	 * writes ppc, paid_search or paid_social for what is all cpc - because a
	 * report that counts them separately counts the same click three times.
	 *
	 * Anything else is kept as it was sent rather than thrown away. This field
	 * has held free text for as long as it has existed, and refusing a value
	 * we simply do not recognise would delete what someone meant to record.
	 */
	public static function normalizeMedium( mixed $raw ): string {
		$medium = sanitize_key( (string) ( $raw ?? '' ) );
		if ( '' === $medium ) {
			return '';
		}
		$synonyms = array(
			'ppc'         => 'cpc',
			'paid'        => 'cpc',
			'paidsearch'  => 'cpc',
			'paid_search' => 'cpc',
			'paidsocial'  => 'cpc',
			'paid_social' => 'cpc',
			'ads'         => 'cpc',
			'adwords'     => 'cpc',
			'display'     => 'cpc',
			'seo'         => 'organic',
			'search'      => 'organic',
			'direct'      => 'none',
			/*
			 * "website" er ikke et medium. Det gentager bare, at henvendelsen
			 * kom gennem hjemmesiden, og det vidste vi. Gemt som et medium
			 * deler det rapporten i to soejler med samme navn - "Google" 9 og
			 * "Google" 4 - hvor forskellen er en oplysning, der ikke findes.
			 * Tom er det aerlige svar.
			 */
			'website'     => '',
			'(none)'      => 'none',
		);

		return $synonyms[ $medium ] ?? $medium;
	}

	/**
	 * Teksten, renset for det der ikke kan laeses - og kun det.
	 *
	 * `sanitize_text_field()` og `sanitize_textarea_field()` kalder
	 * `wp_check_invalid_utf8()` UDEN strip-flaget, og den returnerer en TOM
	 * streng, saa snart bare een byte i teksten ikke er gyldig UTF-8. Den
	 * reparerer ikke; den kasserer alt. En henvendelse 5. december 2026 stod
	 * derfor helt uden besked i appen, mens hele teksten laa hos afsenderen.
	 *
	 * Her saettes flaget, foer der saniteres. Et ulaeseligt tegn falder bort,
	 * og saetningerne omkring det bliver staaende. Det er forskellen paa at
	 * miste et tegn og at miste kundens aerinde.
	 */
	public static function keptText( string $raw ): string {
		if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
			return $raw;
		}
		$repaired = wp_check_invalid_utf8( $raw, true );
		if ( $repaired === $raw ) {
			return $raw;
		}

		/*
		 * Kernen saetter U+FFFD ind, hvor en byte ikke kunne laeses. Det tegn
		 * er ikke kundens; det er et spor af fejlen. Det fjernes, saa
		 * saetningen staar som den var ment - men kun naar der faktisk er
		 * repareret, saa et tegn nogen selv har skrevet, bliver staaende.
		 */
		return str_replace( "\u{FFFD}", '', $repaired );
	}

	public static function normalizeSource( mixed $raw ): string {
		$source = sanitize_key( (string) ( $raw ?? '' ) );

		return in_array( $source, self::SOURCES, true ) ? $source : 'manual';
	}

	/**
	 * When an enquiry came in, in SQL.
	 *
	 * created_at is when the row was made; intake_received_at is when the
	 * customer reached out. The second is the one every list and every count
	 * is actually asking about, and it is only different for an enquiry
	 * written down after the fact.
	 *
	 * Defined here, where the table is, so the report and the lists cannot end
	 * up counting on two different clocks.
	 */
	public const RECEIVED_AT_SQL = 'COALESCE(intake_received_at,created_at)';

	/** A received date was given, and it is not a date. */
	public const RECEIVED_AT_INVALID = 'The received date is not a valid date and time.';

	/** A received date was given, and it has not happened yet. */
	public const RECEIVED_AT_FUTURE = 'An enquiry cannot have been received in the future.';

	/**
	 * When the customer actually reached out, as opposed to when we typed it in.
	 *
	 * Those are two different facts, and for an enquiry entered by hand only
	 * the second one was kept. An enquiry from July written down in October
	 * counted as an October enquiry, so July lost one and October gained one -
	 * and the two mistakes do not cancel out, because they are different
	 * months.
	 *
	 * Nothing here rewrites history: created_at still says when the row was
	 * made. This is a second column beside it, and the report prefers it where
	 * it exists.
	 *
	 * The column is UTC, like every other timestamp in this schema, while a
	 * datetime-local field hands over the site's own wall clock. Storing what
	 * was typed would move a late-evening enquiry to the next day, so the value
	 * is converted rather than copied.
	 *
	 * An empty value is not an error - most enquiries have nothing to say here.
	 * A value that was given and cannot be used is: silently dropping a date
	 * someone typed is how a number nobody saved ends up being trusted.
	 *
	 * @throws \InvalidArgumentException When a given value cannot be used.
	 */
	public static function normalizeReceivedAt( mixed $raw ): ?string {
		$value = trim( (string) ( $raw ?? '' ) );
		if ( $value === '' ) {
			return null;
		}

		$value = str_replace( 'T', ' ', $value );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$value .= ' 00:00:00';
		}
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value ) ) {
			$value .= ':00';
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			throw new \InvalidArgumentException( self::RECEIVED_AT_INVALID );
		}

		try {
			$local = new \DateTimeImmutable( $value, wp_timezone() );
		} catch ( \Exception ) {
			throw new \InvalidArgumentException( self::RECEIVED_AT_INVALID );
		}

		/*
		 * 31 February parses without complaint and becomes 3 March, and a local
		 * time that the clock skipped on a daylight-saving night is not a time
		 * either. A value that does not come back as the one that went in was
		 * never a date, so it is refused rather than quietly moved.
		 */
		if ( $local->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw new \InvalidArgumentException( self::RECEIVED_AT_INVALID );
		}

		$utc = $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		if ( $utc > current_time( 'mysql', true ) ) {
			throw new \InvalidArgumentException( self::RECEIVED_AT_FUTURE );
		}

		return $utc;
	}

	/**
	 * Somebody looked, and this was never a customer.
	 *
	 * The man who thought we were the council, the enquiry from the other end
	 * of the country, the supplier who rang the sales line. They were received
	 * and answered like everything else, so they belong on the list - but
	 * filing them as "lost" says we bid for the work and failed, and drags the
	 * win rate down for work nobody ever had.
	 */
	public const STATUS_NOT_RELEVANT = 'not_relevant';

	/**
	 * An enquiry nobody has to do anything about any more.
	 *
	 * Used wherever the question is "is this still open?" - the counters above
	 * the list, follow-up reminders, the mileage prompt, the morning briefing.
	 * Quote statuses happen to share two of the words and are a different set.
	 */
	public const CLOSED_STATUSES = array( 'won', 'lost', self::STATUS_NOT_RELEVANT );

	/** The same set written for an SQL IN (), already quoted. */
	public static function closedSqlList(): string {
		return "'" . implode( "','", array_map( 'esc_sql', self::CLOSED_STATUSES ) ) . "'";
	}

	public const STATUSES = array(
		'new',
		'contacted',
		'awaiting_customer',
		'meeting',
		'phone',
		'email',
		'followup',
		'other_action',
		'inspection_scheduled',
		'quote_drafting',
		'quote_sent',
		'won',
		'lost',
		self::STATUS_NOT_RELEVANT,
	);

	private readonly LeadActionRepository $actions;
	private readonly ResponsibilityRepository $responsibilities;

	public function __construct(
		private readonly Crypto $crypto,
		private readonly ContactRepository $contacts,
		private readonly EventRepository $events,
		?LeadActionRepository $actions = null,
		?ResponsibilityRepository $responsibilities = null
	) {
		$this->actions          = $actions ?? new LeadActionRepository( $crypto, $events );
		$this->responsibilities = $responsibilities ?? new ResponsibilityRepository();
	}

	/** @param array<string,mixed> $data */
	public function create( array $data, int $userId ): array {
		global $wpdb;

		/*
		 * Before anything is written. A date that cannot be used must stop the
		 * enquiry here, not after a contact has already been created for it.
		 */
		$receivedAt = self::normalizeReceivedAt( $data['received_at'] ?? null );

		$initialActions = isset( $data['actions'] ) && is_array( $data['actions'] ) ? array_values( $data['actions'] ) : array();
		if ( $initialActions === array() && ! empty( $data['next_action_at'] ) ) {
			$initialActions[] = array(
				'action_type'  => sanitize_key( (string) ( $data['next_action_type'] ?? 'followup' ) ) ?: 'followup',
				'scheduled_at' => $data['next_action_at'],
				'note'         => sanitize_textarea_field( (string) ( $data['next_action_note'] ?? '' ) ),
			);
		}
		$this->actions->validateInitial( $initialActions );

		$externalRef = $this->sanitizeExternalRef( (string) ( $data['external_ref'] ?? '' ) );
		if ( $externalRef !== null ) {
			$existing = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_leads WHERE external_ref = %s AND company_id = 1" . AccessScope::clauseFor( 'leads' ) . " LIMIT 1", $externalRef ),
				ARRAY_A
			);
			if ( is_array( $existing ) ) {
				$lead              = $this->hydrate( $existing, true );
				$lead['duplicate'] = true;
				return $lead;
			}
		}

		/*
		 * A signed-in operator is manually creating this enquiry (an
		 * automatic intake/form capture always passes userId 0). Manual
		 * creation on a contact that is already an established customer is
		 * almost always an accident, so it requires an explicit
		 * confirm_existing_customer acknowledgement from the UI. Automatic
		 * intake is never blocked here; the resulting enquiry simply carries
		 * the existing customer's contact record, and the app flags it.
		 */
		$isManualEntry   = $userId > 0;
		$contactPublicId = sanitize_text_field( (string) ( $data['contact_public_id'] ?? '' ) );
		$confirmed       = ! empty( $data['confirm_existing_customer'] );
		if ( $isManualEntry && ! $confirmed && $contactPublicId === '' ) {
			$existingCustomer = $this->contacts->findExistingContactForEnquiry( (array) ( $data['contact'] ?? array() ) );
			if ( $existingCustomer !== null ) {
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
				throw \NimblePlugins\LeadToCash\Repositories\DuplicateCustomerException::forContact(
					$existingCustomer['public_id'],
					$existingCustomer['name'],
					$existingCustomer['matched_field'],
					$existingCustomer['matched_value'],
					(string) ( $existingCustomer['kind'] ?? 'customer' )
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		/*
		 * Started from a customer record: bind to that exact contact rather
		 * than matching on email or phone. Matching would create a second,
		 * disconnected contact whenever the customer has neither on file, and
		 * would follow an edited email onto somebody else's record.
		 */
		$contactId = $contactPublicId !== ''
			? $this->contacts->mergeMissingByPublicId( $contactPublicId, (array) ( $data['contact'] ?? array() ) )
			: 0;
		if ( $contactId < 1 ) {
			/*
			 * The operator was shown the match and asked for a separate record,
			 * so make one. Falling through to findOrCreate() here would match
			 * the very contact the warning was about and merge the new details
			 * into it: the enquiry would land on a stranger's card, and that
			 * stranger's blank fields would be filled with this customer's
			 * address. Binding to the matched customer on purpose is a
			 * different answer, and it arrives as contact_public_id above.
			 */
			$contactId = $confirmed
				? $this->contacts->insertContact( (array) ( $data['contact'] ?? array() ), $userId, 'prospect' )
				: $this->contacts->findOrCreate( (array) ( $data['contact'] ?? array() ), $userId );
		}
		$responsibleRaw = $data['responsible_user_ids'] ?? ( isset( $data['assigned_user_id'] ) ? array( $data['assigned_user_id'] ) : array() );
		/*
		 * Every new enquiry must have an owner. If an intake does not supply
		 * one (for example a public form without a logged-in user), resolve
		 * the currently configured company default. Explicitly supplied
		 * responsible users still take precedence.
		 */
		$responsibleIds = $this->responsibilities->normalizeUserIds( $responsibleRaw, $userId, true );
		$primaryResponsibleId = (int) ( $responsibleIds[0] ?? 0 );
		$now       = current_time( 'mysql', true );
		$requestedStatus = (string) ( $data['status'] ?? 'new' );
		$status          = in_array( $requestedStatus, self::STATUSES, true ) ? $requestedStatus : 'new';
		$source          = self::normalizeSource( $data['source'] ?? null );

		$ok = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_leads',
			array(
				'public_id'          => wp_generate_uuid4(),
				'company_id'         => 1,
				'contact_id'         => $contactId,
				'status'             => $status,
				'source'             => $source,
				'medium'             => self::normalizeMedium( $data['medium'] ?? '' ) ?: null,
				'campaign'           => sanitize_text_field( (string) ( $data['campaign'] ?? '' ) ) ?: null,
				'external_ref'       => $externalRef,
				'intake_received_at' => $receivedAt ?? ( $externalRef !== null ? $now : null ),
				/*
				 * Afgoerelsens dato saettes ogsaa her, ikke kun naar statussen
				 * aendres bagefter.
				 *
				 * En henvendelse kan oprettes med en status med det samme - en
				 * sag, der skrives ind efter den er vundet, er et helt
				 * almindeligt tilfaelde. Men won_at blev kun stemplet i
				 * update(), saa den slags henvendelse stod som vundet uden
				 * nogen dato. Alt i rapporten, der spoerger "hvad blev vundet i
				 * perioden", soeger paa won_at, saa den - og dens opgaver,
				 * tilbud og fakturaer - var usynlig i hvert eneste periodetal.
				 *
				 * Opdaget 29-11-2026: en vundet henvendelse med en opgave til
				 * 2.823,33 kr. manglede i "Aftalt, intet faktureret endnu",
				 * uden at noget sagde hvorfor.
				 *
				 * Datoen er modtagelsestidspunktet, naar det er oplyst. Det er
				 * det naermeste, der findes paa en sandhed: en sag, der skrives
				 * ind som vundet, blev vundet dengang, ikke i det oejeblik nogen
				 * naaede at taste den ind.
				 */
				'won_at'             => 'won' === $status ? ( $receivedAt ?? $now ) : null,
				'lost_at'            => 'lost' === $status ? ( $receivedAt ?? $now ) : null,
				'assigned_user_id'   => $primaryResponsibleId > 0 ? $primaryResponsibleId : null,
				'next_action_at'     => null,
				'details_cipher'     => $this->crypto->encryptArray(
					array(
						'subject'               => sanitize_text_field( self::keptText( (string) ( $data['subject'] ?? 'New enquiry' ) ) ),
						'description'           => sanitize_textarea_field( self::keptText( (string) ( $data['description'] ?? '' ) ) ),
						'internal_note'         => sanitize_textarea_field( self::keptText( (string) ( $data['internal_note'] ?? '' ) ) ),
						'intent'                => sanitize_key( (string) ( $data['intent'] ?? '' ) ),
						'source_page'           => esc_url_raw( (string) ( $data['source_page'] ?? '' ) ),
						'form_name'             => sanitize_text_field( (string) ( $data['form_name'] ?? '' ) ),
						'estimated_value_minor' => $this->parseMoneyMinor( $data['estimated_value'] ?? $data['estimated_value_minor'] ?? 0 ),
						'estimated_value_note'  => sanitize_textarea_field( (string) ( $data['estimated_value_note'] ?? '' ) ),
					)
				),
				'created_by'         => $userId,
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			/*
			 * Formaterne er positionelle og foelger kolonnerne ovenfor én til
			 * én. won_at og lost_at staar efter intake_received_at, saa deres
			 * to '%s' skal staa samme sted her - ellers faar hver eneste
			 * kolonne efter dem det forkerte format.
			 */
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( $ok === false ) {
			throw new RuntimeException( 'The enquiry could not be created.' );
		}

		$id = (int) $wpdb->insert_id;
		if ( $responsibleIds !== array() ) {
			$this->responsibilities->replace( 'lead', $id, $responsibleIds, $primaryResponsibleId );
		}
		if ( $status === 'won' ) {
			$this->contacts->promoteToCustomer( $contactId );
		}
		$this->responsibilities->syncContact( $contactId );
		$this->events->add(
			'lead',
			$id,
			'lead_created',
			array(
				'status' => $status,
				'source' => $source,
				'intent' => sanitize_key( (string) ( $data['intent'] ?? '' ) ),
			),
			$userId
		);
		if ( $initialActions !== array() ) {
			/*
			 * A person creating an enquiry and scheduling a meeting on it has
			 * taken that step, and the status should say so. An automatic
			 * intake has not: the call-back it schedules is part of receiving
			 * the enquiry, not of handling it, and an enquiry nobody has
			 * touched must still read as new on the list.
			 */
			$this->actions->createInitial( $id, $initialActions, $userId, $isManualEntry );
		}
		$lead              = $this->getById( $id );
		$lead['duplicate'] = false;
		return $lead;
	}

	/**
	 * @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int,stats:array<string,int>}
	 *
	 * $archivedOnly switches between the two mutually-exclusive views the UI
	 * offers: the normal pipeline (archived enquiries excluded, optionally
	 * narrowed by $status) or the archive (every archived enquiry, regardless
	 * of $status - archiving files an enquiry away independently of its
	 * operational status, so the archive view is not itself status-filtered).
	 */
	public function list( int $page, int $perPage, ?string $status, bool $archivedOnly = false ): array {
		global $wpdb;
		$page    = max( 1, $page );
		$perPage = min( 100, max( 1, $perPage ) );
		$offset  = ( $page - 1 ) * $perPage;

		$where  = 'l.company_id = 1 AND l.archived_at IS ' . ( $archivedOnly ? 'NOT NULL' : 'NULL' ) . AccessScope::clauseFor( 'leads', 'l' );
		$params = array();
		if ( ! $archivedOnly && $status !== null && in_array( $status, self::STATUSES, true ) ) {
			$where   .= ' AND l.status = %s';
			$params[] = $status;
		}

		$table        = $wpdb->prefix . 'nimble_ltc_leads';
		$contactTable = $wpdb->prefix . 'nimble_ltc_contacts';
		$userTable    = $wpdb->users;

		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i AS l WHERE {$where}", $table, ...$params )
		);

		$rowsArgs = array_merge( array( $table, $contactTable, $userTable ), $params, array( $perPage, $offset ) );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id,l.public_id,l.contact_id,l.status,l.source,l.medium,l.campaign,l.external_ref,l.intake_received_at,l.assigned_user_id,l.next_action_at,l.details_cipher,l.archived_at,l.created_at,l.updated_at,
                       c.public_id AS contact_public_id,c.status AS contact_status,c.pii_cipher AS contact_pii_cipher,
                       COALESCE(NULLIF(u.display_name,''),u.user_login) AS assigned_user_display_name
                FROM %i l
                INNER JOIN %i c ON c.id=l.contact_id AND c.company_id=l.company_id
                LEFT JOIN %i u ON u.ID=l.assigned_user_id
                WHERE {$where} ORDER BY COALESCE(l.intake_received_at,l.created_at) DESC LIMIT %d OFFSET %d",
				...$rowsArgs
			),
			ARRAY_A
		);
		$items = array();
		$rowList = is_array( $rows ) ? $rows : array();
		$this->responsibilities->prime(
			'lead',
			array_map( static fn ( array $row ): int => (int) ( $row['id'] ?? 0 ), $rowList )
		);

		foreach ( $rowList as $row ) {
			$items[] = $this->hydrate( $row );
		}

		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $perPage,
			'stats'    => $this->statusCounts( $archivedOnly ) + array(
				'quote_sent_value_minor' => $this->quoteSentValueMinor( $archivedOnly ),
			),
		);
	}

	/**
	 * What the quotes already out are projected to be worth, added up.
	 *
	 * The estimate lives in details_cipher, so SQL cannot add it: each row has
	 * to be decrypted. That is why this asks only for the enquiries the figure
	 * is about - the ones at quote_sent - and not for the whole table.
	 *
	 * The key ends in _minor on purpose. renderStats() adds the other entries
	 * up to decide whether the server's counts and the loaded list agree about
	 * the total, and an amount in that sum would make them disagree every
	 * time; it skips the _minor keys for exactly that reason.
	 */
	private function quoteSentValueMinor( bool $archivedOnly = false ): int {
		global $wpdb;

		$archivedClause = $archivedOnly ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
		$rows           = $wpdb->get_col(
			"SELECT details_cipher FROM {$wpdb->prefix}nimble_ltc_leads
             WHERE company_id = 1 AND status = 'quote_sent' AND {$archivedClause}" . AccessScope::clauseFor( 'leads' )
		);

		$total = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $cipher ) {
			$details = $this->crypto->decryptArray( (string) $cipher );
			$total  += max( 0, (int) ( $details['estimated_value_minor'] ?? 0 ) );
		}

		return $total;
	}

	/** @return array<string,int> */
	private function statusCounts( bool $archivedOnly = false ): array {
		global $wpdb;

		$archivedClause = $archivedOnly ? 'archived_at IS NOT NULL' : 'archived_at IS NULL';
		$counts = array_fill_keys( self::STATUSES, 0 );
		$rows   = $wpdb->get_results(
			"SELECT CASE WHEN status IS NULL OR TRIM(status) = '' THEN 'new' ELSE status END AS status, COUNT(*) AS total
             FROM {$wpdb->prefix}nimble_ltc_leads
             WHERE company_id = 1 AND {$archivedClause}" . AccessScope::clauseFor( 'leads' ) . "
             GROUP BY CASE WHEN status IS NULL OR TRIM(status) = '' THEN 'new' ELSE status END",
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status = sanitize_key( (string) ( $row['status'] ?? '' ) );
			if ( array_key_exists( $status, $counts ) ) {
				$counts[ $status ] = (int) ( $row['total'] ?? 0 );
			}
		}

		return $counts;
	}

	/** @return list<array<string,mixed>> */
	public function listByContactPublicId( string $contactPublicId ): array {
		global $wpdb;
		/*
		 * This contact alone, not everyone who shares its e-mail or telephone
		 * number.
		 *
		 * The same people are often a customer twice on purpose - privately and
		 * through their company - and those are two customers with two sets of
		 * enquiries and two sets of books. Resolving the related contacts here put
		 * the private enquiries on the company's card and the other way round. The
		 * cards cross-reference each other instead; see CustomerController.
		 */
		$contactId  = $this->contacts->internalIdByPublicId( $contactPublicId );
		$contactIds = $contactId > 0 ? array( $contactId ) : array();
		if ( $contactIds === array() ) {
			return array();
		}

		$table        = $wpdb->prefix . 'nimble_ltc_leads';
		$placeholders = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
		$sql          = 'SELECT * FROM %i WHERE company_id = 1 AND contact_id IN (' . $placeholders . ')' . AccessScope::clauseFor( 'leads' ) . ' ORDER BY ' . self::RECEIVED_AT_SQL . ' DESC,id DESC';
		// The IN placeholders are generated from integer contact IDs only.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, ...array_merge( array( $table ), $contactIds ) ),
			ARRAY_A
		);

		$items = array();
		$rowList = is_array( $rows ) ? $rows : array();
		$this->responsibilities->prime(
			'lead',
			array_map( static fn ( array $row ): int => (int) ( $row['id'] ?? 0 ), $rowList )
		);
		foreach ( $rowList as $row ) {
			$items[] = $this->hydrate( $row, false );
		}
		return $items;
	}

	/** @return list<array<string,mixed>> */
	public function listActionsByContactPublicId( string $contactPublicId ): array {
		/*
		 * This contact alone, not everyone who shares its e-mail or telephone
		 * number.
		 *
		 * The same people are often a customer twice on purpose - privately and
		 * through their company - and those are two customers with two sets of
		 * enquiries and two sets of books. Resolving the related contacts here put
		 * the private enquiries on the company's card and the other way round. The
		 * cards cross-reference each other instead; see CustomerController.
		 */
		$contactId  = $this->contacts->internalIdByPublicId( $contactPublicId );
		$contactIds = $contactId > 0 ? array( $contactId ) : array();
		return $contactIds !== array() ? $this->actions->listForContacts( $contactIds ) : array();
	}

	/** @return array<string,mixed> */
	public function getByPublicId( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_leads WHERE public_id = %s AND company_id = 1" . AccessScope::clauseFor( 'leads' ) . " LIMIT 1", $publicId ),
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row, true ) : array();
	}

	/** @param array<string,mixed> $changes */
	public function update( string $publicId, array $changes, int $userId ): array {
		global $wpdb;
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_leads WHERE public_id = %s AND company_id = 1" . AccessScope::clauseFor( 'leads' ) . " LIMIT 1", $publicId ),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$update        = array( 'updated_at' => current_time( 'mysql', true ) );
		$formats       = array( '%s' );
		$changedFields = array();

		$effectiveStatus = (string) $existing['status'];
		if ( isset( $changes['status'] ) && in_array( (string) $changes['status'], self::STATUSES, true ) ) {
			$requestedStatus = (string) $changes['status'];
			$newStatus       = $requestedStatus;

			/*
			 * Actions own the operational status, so saving an enquiry does not
			 * quietly undo what its newest action says. But a person who picks a
			 * different status has said something, and the rule must not talk
			 * over them: an enquiry with an open call booked on it could never
			 * be put back to New, however many times you chose it, and the form
			 * simply snapped back with no explanation.
			 *
			 * So: derive when the status was left alone, obey when it was
			 * changed. Won, Lost and Quote sent are milestones and were always
			 * the user's to set.
			 */
			$statusLeftAlone = $requestedStatus === (string) $existing['status'];
			if ( $statusLeftAlone && ! in_array( $requestedStatus, array_merge( self::CLOSED_STATUSES, array( 'quote_sent' ) ), true ) ) {
				$derivedStatus = $this->actions->derivedStatusForLead( (int) $existing['id'] );
				if ( $derivedStatus !== null ) {
					$newStatus = $derivedStatus;
				}
			}

			$effectiveStatus = $newStatus;
			if ( $newStatus !== (string) $existing['status'] ) {
				$update['status'] = $newStatus;
				$formats[]        = '%s';
				$changedFields[]  = 'status';
				if ( $newStatus === 'won' ) {
					$update['won_at'] = current_time( 'mysql', true );
					$formats[]        = '%s';
				}
				if ( $newStatus === 'lost' ) {
					$update['lost_at'] = current_time( 'mysql', true );
					$formats[]         = '%s';
				}
			}
		}

		if ( isset( $changes['source'] ) ) {
			$source = sanitize_key( (string) $changes['source'] );
			if ( in_array( $source, self::SOURCES, true ) && $source !== (string) $existing['source'] ) {
				$update['source'] = $source;
				$formats[]        = '%s';
				$changedFields[]  = 'source';
			}
		}

		/*
		 * Correcting the received date afterwards matters as much as setting it
		 * at creation: the enquiries that need it most are the ones already
		 * written down under the wrong month. An explicit empty value clears it
		 * again and the row falls back to created_at.
		 */
		if ( array_key_exists( 'received_at', $changes ) ) {
			$receivedAt = self::normalizeReceivedAt( $changes['received_at'] );
			$current    = $existing['intake_received_at'] === null ? null : (string) $existing['intake_received_at'];
			if ( $receivedAt !== $current ) {
				$update['intake_received_at'] = $receivedAt;
				$formats[]                    = '%s';
				$changedFields[]              = 'received_at';

				/*
				 * Afgørelsesdatoen følger med, når den aldrig var andet end
				 * modtagelsesdatoen.
				 *
				 * En sag, der skrives ind bagefter som allerede vundet, får
				 * won_at sat til den dag, den kom ind - der er ikke noget
				 * andet at sætte den til. Rettes modtaget-datoen så
				 * bagefter, blev won_at stående, og de to drev fra hinanden:
				 * henvendelsen talte i den ene måned og sejren i den anden.
				 * Det gav en måned med nul henvendelser og seksten tusind
				 * kroner vundet.
				 *
				 * Kun når de to er ens. Er won_at sat ved et statusskift -
				 * altså den dag, nogen faktisk afgjorde sagen - er den en
				 * oplysning for sig selv, og den skal en rettelse af
				 * modtagelsesdatoen ikke røre.
				 */
				foreach ( array( 'won' => 'won_at', 'lost' => 'lost_at' ) as $status => $felt ) {
					$afgjort = $existing[ $felt ] === null ? null : (string) $existing[ $felt ];
					if ( (string) $existing['status'] === $status && $afgjort !== null && $afgjort === $current ) {
						$update[ $felt ] = $receivedAt;
						$formats[]       = '%s';
						$changedFields[] = $felt;
					}
				}
			}
		}

		// next_action_at is a denormalized field owned by LeadActionRepository.
		// It is intentionally not writable through the enquiry PATCH endpoint.

		$responsibilityChanged = false;
		$responsibleIds = $this->responsibilities->userIdsForEntity( 'lead', (int) $existing['id'] );
		if ( array_key_exists( 'responsible_user_ids', $changes ) || array_key_exists( 'assigned_user_id', $changes ) ) {
			$rawResponsible = array_key_exists( 'responsible_user_ids', $changes )
				? $changes['responsible_user_ids']
				: array( $changes['assigned_user_id'] );
			$newResponsibleIds = $this->responsibilities->normalizeUserIds( $rawResponsible, $userId, true );
			if ( $newResponsibleIds !== $responsibleIds ) {
				$responsibleIds = $newResponsibleIds;
				$update['assigned_user_id'] = (int) $responsibleIds[0];
				$formats[] = '%d';
				$changedFields[] = 'responsible_user_ids';
				$responsibilityChanged = true;
			}
		}

		$hasEstimatedValueChange = array_key_exists( 'estimated_value', $changes ) || array_key_exists( 'estimated_value_minor', $changes );
		if ( isset( $changes['subject'] ) || isset( $changes['description'] ) || isset( $changes['internal_note'] ) || $hasEstimatedValueChange || array_key_exists( 'estimated_value_note', $changes ) ) {
			$details        = $this->crypto->decryptArray( (string) $existing['details_cipher'] );
			$detailsChanged = false;
			foreach ( array( 'subject', 'description', 'internal_note' ) as $field ) {
				if ( ! array_key_exists( $field, $changes ) ) {
					continue;
				}
				$raw   = self::keptText( (string) $changes[ $field ] );
				$value = $field === 'subject'
					? sanitize_text_field( $raw )
					: sanitize_textarea_field( $raw );
				if ( ( $details[ $field ] ?? '' ) !== $value ) {
					$details[ $field ] = $value;
					$changedFields[]   = $field;
					$detailsChanged    = true;
				}
			}
			if ( $hasEstimatedValueChange ) {
				$value = $this->parseMoneyMinor( $changes['estimated_value'] ?? $changes['estimated_value_minor'] ?? 0 );
				if ( (int) ( $details['estimated_value_minor'] ?? 0 ) !== $value ) {
					$details['estimated_value_minor'] = $value;
					$changedFields[]                  = 'estimated_value';
					$detailsChanged                   = true;
				}
			}
			if ( array_key_exists( 'estimated_value_note', $changes ) ) {
				$value = sanitize_textarea_field( (string) $changes['estimated_value_note'] );
				if ( ( $details['estimated_value_note'] ?? '' ) !== $value ) {
					$details['estimated_value_note'] = $value;
					$changedFields[]                 = 'estimated_value_note';
					$detailsChanged                  = true;
				}
			}
			if ( $detailsChanged ) {
				$update['details_cipher'] = $this->crypto->encryptArray( $details );
				$formats[]                = '%s';
			}
		}

		if ( isset( $changes['contact'] ) && is_array( $changes['contact'] ) ) {
			$before = $this->contacts->get( (int) $existing['contact_id'] );
			$after  = $this->contacts->update( (int) $existing['contact_id'], $changes['contact'] );
			foreach ( ContactPii::fields() as $field ) {
				if ( ( $before[ $field ] ?? '' ) !== ( $after[ $field ] ?? '' ) ) {
					$changedFields[] = 'contact.' . $field;
				}
			}
		}

		/*
		 * Archiving is independent of status: an enquiry is filed away rather
		 * than deleted (enquiries can no longer be hard-deleted at all - see
		 * DeletionController), and stays fully intact - only hidden from the
		 * default pipeline view - so it can always be brought back.
		 */
		$archiving = null;
		if ( array_key_exists( 'archived', $changes ) ) {
			$archived          = (bool) $changes['archived'];
			$currentlyArchived = ! empty( $existing['archived_at'] );
			if ( $archived !== $currentlyArchived ) {
				$update['archived_at'] = $archived ? current_time( 'mysql', true ) : null;
				$formats[]             = '%s';
				$changedFields[]       = 'archived';
				$archiving              = $archived;
			}
		}

		if ( count( $update ) > 1 ) {
			$result = $wpdb->update(
				$wpdb->prefix . 'nimble_ltc_leads',
				$update,
				array( 'id' => (int) $existing['id'] ),
				$formats,
				array( '%d' )
			);
			if ( $result === false ) {
				throw new RuntimeException( 'The enquiry could not be updated.' );
			}
		}

		if ( $responsibilityChanged ) {
			$this->responsibilities->replace( 'lead', (int) $existing['id'], $responsibleIds, (int) $responsibleIds[0] );
		}

		if ( in_array( 'status', $changedFields, true ) && $effectiveStatus === 'won' ) {
			$this->contacts->promoteToCustomer( (int) $existing['contact_id'] );
		}
		if ( $responsibilityChanged || $effectiveStatus === 'won' || (string) $existing['status'] === 'won' ) {
			$this->responsibilities->syncContact( (int) $existing['contact_id'] );
		}

		if ( in_array( 'status', $changedFields, true ) ) {
			$this->events->add(
				'lead',
				(int) $existing['id'],
				'status_changed',
				array(
					'from' => (string) $existing['status'],
					'to'   => $effectiveStatus,
				),
				$userId
			);
			/*
			 * Fired beside the event it describes, so the two cannot come apart.
			 * A listener that sends something must do it after the row is
			 * written: a message about a status nobody can see is worse than no
			 * message at all.
			 */
			do_action( 'nimble_ltc_lead_status_changed', (int) $existing['id'], (string) $existing['status'], $effectiveStatus, $userId );
		}

		if ( $archiving !== null ) {
			$this->events->add( 'lead', (int) $existing['id'], $archiving ? 'archived' : 'unarchived', array(), $userId );
		}

		$otherFields = array_values( array_filter( $changedFields, static fn ( string $field ): bool => ! in_array( $field, array( 'status', 'archived' ), true ) ) );
		if ( $otherFields !== array() ) {
			$this->events->add( 'lead', (int) $existing['id'], 'lead_updated', array( 'fields' => $otherFields ), $userId );
		}

		return $this->getById( (int) $existing['id'] );
	}

	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function createAction( string $publicId, array $input, int $userId ): array {
		$leadId = $this->internalIdByPublicId( $publicId );
		if ( $leadId < 1 ) {
			return array();
		}
		$this->actions->create( $leadId, $input, $userId );
		return $this->getById( $leadId );
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function updateAction( string $publicId, string $actionPublicId, array $changes, int $userId ): array {
		$leadId = $this->internalIdByPublicId( $publicId );
		if ( $leadId < 1 || $this->actions->update( $leadId, $actionPublicId, $changes, $userId ) === array() ) {
			return array();
		}
		return $this->getById( $leadId );
	}

	/** @return list<array<string,mixed>> */
	public function overdueActionsForUser( int $userId ): array {
		return $this->actions->overdueForUser( $userId );
	}

	public function deleteAction( string $publicId, string $actionPublicId, int $userId ): array {
		$leadId = $this->internalIdByPublicId( $publicId );
		if ( $leadId < 1 || ! $this->actions->delete( $leadId, $actionPublicId, $userId ) ) {
			return array();
		}
		return $this->getById( $leadId );
	}

	public function internalIdByPublicId( string $publicId ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE public_id = %s AND company_id = 1' . AccessScope::clauseFor( 'leads' ) . ' LIMIT 1', $wpdb->prefix . 'nimble_ltc_leads', $publicId )
		);
	}

	/** @return array<string,mixed> */
	private function getById( int $id ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_leads WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row, true ) : array();
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row, bool $withTimeline = false ): array {
		$details          = $this->crypto->decryptArray( (string) $row['details_cipher'] );
		$status           = sanitize_key( (string) ( $row['status'] ?? '' ) );
		$row['status']    = in_array( $status, self::STATUSES, true ) ? $status : 'new';
		$row['archived']  = ! empty( $row['archived_at'] );
		unset( $row['details_cipher'], $row['company_id'], $row['won_at'], $row['lost_at'], $row['archived_at'], $row['created_by'] );
		if ( isset( $row['contact_pii_cipher'] ) ) {
			$contactPii = ContactPii::normalize( $this->crypto->decryptArray( (string) $row['contact_pii_cipher'] ) );
			$row['contact'] = array_merge(
				array(
					'public_id' => (string) ( $row['contact_public_id'] ?? '' ),
					'status'    => (string) ( $row['contact_status'] ?? 'prospect' ),
				),
				$contactPii
			);
		} else {
			$row['contact'] = $this->contacts->get( (int) $row['contact_id'] );
		}
		unset( $row['contact_id'], $row['contact_public_id'], $row['contact_status'], $row['contact_pii_cipher'] );
		$responsibleUsers = $this->responsibilities->usersForEntity( 'lead', (int) $row['id'] );
		if ( $responsibleUsers === array() && (int) ( $row['assigned_user_id'] ?? 0 ) > 0 ) {
			$legacyUser = get_user_by( 'id', (int) $row['assigned_user_id'] );
			if ( $legacyUser ) {
				$responsibleUsers[] = array(
					'id'   => (int) $legacyUser->ID,
					'name' => (string) ( $legacyUser->display_name ?: $legacyUser->user_login ),
				);
			}
		}
		$row['responsible_users']      = $responsibleUsers;
		$row['responsible_user_ids']   = array_map( static fn ( array $user ): int => (int) $user['id'], $responsibleUsers );
		$row['responsible_user_names'] = array_map( static fn ( array $user ): string => (string) $user['name'], $responsibleUsers );
		$row['assigned_user_name']     = (string) ( $responsibleUsers[0]['name'] ?? 'Unassigned' );
		unset( $row['assigned_user_display_name'] );
		$row = array_merge( $row, $details );
		$nextAction = $this->actions->nextPendingForLead( (int) $row['id'] );
		$row['next_action']      = $nextAction;
		$row['next_action_type'] = (string) ( $nextAction['action_type'] ?? '' ) ?: null;
		if ( $withTimeline ) {
			$row['actions']  = $this->actions->listForLead( (int) $row['id'] );
			$row['timeline'] = $this->events->timeline( 'lead', (int) $row['id'] );
		}
		unset( $row['id'] );
		return $row;
	}

	/**
	 * Converts an operator-entered decimal amount (e.g. "1234.56" or the
	 * Danish "1234,56") into an integer minor-unit amount (cents/øre). Used
	 * for the enquiry's projected/estimated value, which is stored alongside
	 * the other enquiry-owned fields in details_cipher rather than in a
	 * separate financial table, since it is a pre-sale estimate and not an
	 * accounting document.
	 */
	private function parseMoneyMinor( mixed $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}
		if ( is_float( $value ) ) {
			return max( 0, (int) round( $value * 100 ) );
		}
		$raw = trim( (string) ( $value ?? '' ) );
		if ( $raw === '' ) {
			return 0;
		}
		$raw = str_replace( array( ' ', "\xC2\xA0" ), '', $raw );
		if ( str_contains( $raw, ',' ) && str_contains( $raw, '.' ) ) {
			// Comma used as a thousands separator alongside a dot decimal, e.g. "1,234.56".
			$raw = str_replace( ',', '', $raw );
		} else {
			// Danish decimal comma with no thousands separator, e.g. "1234,56".
			$raw = str_replace( ',', '.', $raw );
		}
		if ( ! is_numeric( $raw ) ) {
			return 0;
		}
		return max( 0, (int) round( ( (float) $raw ) * 100 ) );
	}

	private function sanitizeExternalRef( string $value ): ?string {
		$value = trim( $value );
		if ( $value === '' ) {
			return null;
		}
		return hash( 'sha256', function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 500 ) : substr( $value, 0, 500 ) );
	}

	private function sanitizeDateTime( mixed $value ): ?string {
		if ( ! is_string( $value ) || trim( $value ) === '' ) {
			return null;
		}
		try {
			return \NimblePlugins\LeadToCash\Services\DateTimeNormalizer::localInputToUtcSql( $value );
		} catch ( \RuntimeException ) {
			return null;
		}
	}
}
