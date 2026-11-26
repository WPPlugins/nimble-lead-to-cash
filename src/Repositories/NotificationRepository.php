<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\Repositories;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Localization\Locale;
use NimblePlugins\LeadToCash\Services\OperationsTelemetry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
final class NotificationRepository {

	/**
	 * The administrator's own choice to be told only about their own work.
	 *
	 * Set from the profile screen in Pro. Absent or anything but '1' means the
	 * administrator keeps the full view, so nobody's bell changes by itself.
	 */
	public const SCOPE_META = 'nimble_ltc_notifications_own_only';

	public static function ownOnly( int $userId ): bool {
		return $userId > 0 && (string) get_user_meta( $userId, self::SCOPE_META, true ) === '1';
	}

	/**
	 * Everything the bell shows this user.
	 *
	 * Audience rules, applied consistently below:
	 * - Work items (enquiries, quotes, jobs, invoices) reach the users who are
	 *   responsible for the enquiry, customer or job behind them. Administrators
	 *   see all of them, so nothing can go unnoticed because an owner is away -
	 *   unless the administrator has turned that off for themselves on their
	 *   profile, see ownOnly() below.
	 * - Being made responsible for something is always personal.
	 * - Receipts are a shared inbox: everyone but the uploader sees a new one.
	 * - Calendar reminders follow the event's owner.
	 * - Operational failures and plugin updates are for administrators only -
	 *   they are the ones who can act on them.
	 */
	public function list( int $userId ): array {
		global $wpdb;
		$now      = current_time( 'mysql', true );
		$today    = current_time( 'Y-m-d', true );
		$prefix   = $wpdb->prefix . 'nimble_ltc_';
		$isAdmin  = $userId > 0 && user_can( $userId, 'manage_options' );
		$seesAll  = $isAdmin && ! self::ownOnly( $userId );
		$danish   = Locale::frontend( $userId ) === 'da_DK';
		$tr       = static fn( string $english, string $danishText ): string => $danish ? $danishText : $english;
		$items    = array();

		$mineLeads    = $this->responsibleIds( 'lead', $userId );
		$mineContacts = $this->responsibleIds( 'contact', $userId );
		$mineJobs     = $this->responsibleIds( 'job', $userId );

		/*
		 * New enquiry. Only responsible users receive it; assigned_user_id stays
		 * in the predicate as a fallback for historical rows without a
		 * responsibility relation.
		 */
		$cutoff = (string) get_option( 'nimble_ltc_new_enquiry_notifications_from', '' );
		if ( $cutoff !== '' ) {
			$recentFloor = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );
			$from        = $cutoff > $recentFloor ? $cutoff : $recentFloor;
			$rows        = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT l.public_id,l.created_at
					 FROM %i l
					 LEFT JOIN %i r
					   ON r.company_id=l.company_id AND r.entity_type='lead' AND r.entity_id=l.id AND r.user_id=%d
					 WHERE l.company_id=1 AND l.archived_at IS NULL AND l.created_at>=%s
					   AND (%d=1 OR r.user_id=%d OR l.assigned_user_id=%d)
					 ORDER BY l.created_at DESC LIMIT 50",
					$prefix . 'leads',
					$prefix . 'responsibilities',
					$userId,
					$from,
					$seesAll ? 1 : 0,
					$userId,
					$userId
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				$items[] = $this->item( 'lead_created', (string) $r['public_id'], $tr( 'New enquiry', 'Ny henvendelse' ), (string) $r['created_at'], 'leads', 'new' );
			}
		}

		// Made responsible for an enquiry, a customer or a job.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT entity_type,entity_id,created_at FROM %i
				 WHERE company_id=1 AND user_id=%d AND created_at>=DATE_SUB(%s,INTERVAL 14 DAY)
				 ORDER BY created_at DESC LIMIT 50",
				$prefix . 'responsibilities',
				$userId,
				$now
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$assignment = $this->assignmentTarget( (string) $r['entity_type'], (int) $r['entity_id'], $danish );
			if ( $assignment === null ) {
				continue;
			}
			$items[] = $this->item( 'assignment', $assignment['public_id'], $assignment['title'], (string) $r['created_at'], $assignment['view'], 'new' );
		}

		// Enquiry follow-ups. Archived enquiries are filed away and stay silent.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.public_id,l.next_action_at FROM %i l
				 WHERE l.company_id=1 AND l.archived_at IS NULL AND l.next_action_at IS NOT NULL
				   AND l.next_action_at<=DATE_ADD(%s,INTERVAL 24 HOUR) AND l.status NOT IN (" . LeadRepository::closedSqlList() . ")
				   AND (%d=1 OR l.id IN ({$this->idList( $mineLeads )}))
				 ORDER BY l.next_action_at LIMIT 50",
				$prefix . 'leads',
				$now,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$items[] = $this->item( 'lead_followup', $r['public_id'], $tr( 'Follow-up on enquiry', 'Opfølgning på henvendelse' ), $r['next_action_at'], 'leads', $r['next_action_at'] < $now ? 'overdue' : 'upcoming' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,quote_number,valid_until FROM %i
				 WHERE company_id=1 AND status='sent' AND valid_until<=DATE_ADD(%s,INTERVAL 3 DAY)
				   AND (%d=1 OR contact_id IN ({$this->idList( $mineContacts )}) OR lead_id IN ({$this->idList( $mineLeads )}))
				 ORDER BY valid_until LIMIT 50",
				$prefix . 'quotes',
				$today,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$number  = trim( (string) ( $r['quote_number'] ?? '' ) );
			$items[] = $this->item( 'quote_expiry', $r['public_id'], trim( $tr( 'Quote', 'Tilbud' ) . ' ' . $number ) . $tr( ' expires', ' udløber' ), $r['valid_until'] . ' 09:00:00', 'quotes', $r['valid_until'] < $today ? 'overdue' : 'upcoming' );
		}

		$invoiceScope = "(%d=1 OR contact_id IN ({$this->idList( $mineContacts )}) OR lead_id IN ({$this->idList( $mineLeads )}) OR job_id IN ({$this->idList( $mineJobs )}))";

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// En faktura meldes paa forfaldsdagen, ikke tre dage foer. Et
				// varsel er brugbart paa et tilbud, der loeber ud af sig selv,
				// men en faktura kraever foerst en handling, naar den rent
				// faktisk er forfalden - og en notifikation, der staar og
				// lyser i dagevis, mister sin betydning.
				"SELECT public_id,invoice_number,due_date FROM %i
				 WHERE company_id=1 AND status IN ('finalized','sent') AND due_date<=%s
				   AND {$invoiceScope}
				 ORDER BY due_date LIMIT 50",
				$prefix . 'invoices',
				$today,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$number  = trim( (string) ( $r['invoice_number'] ?? '' ) );
			$items[] = $this->item( 'invoice_due', $r['public_id'], trim( $tr( 'Invoice', 'Faktura' ) . ' ' . $number ) . $tr( ' is due', ' forfalder' ), $r['due_date'] . ' 09:00:00', 'invoices', $r['due_date'] < $today ? 'overdue' : 'upcoming' );
		}

		// Invoice sent, and invoice paid - the two states worth knowing about.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,invoice_number,sent_at FROM %i
				 WHERE company_id=1 AND sent_at IS NOT NULL AND sent_at>=DATE_SUB(%s,INTERVAL 7 DAY) AND {$invoiceScope}
				 ORDER BY sent_at DESC LIMIT 50",
				$prefix . 'invoices',
				$now,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$number  = trim( (string) ( $r['invoice_number'] ?? '' ) );
			$items[] = $this->item( 'invoice_sent', $r['public_id'], trim( $tr( 'Invoice', 'Faktura' ) . ' ' . $number ) . $tr( ' was sent', ' er sendt' ), (string) $r['sent_at'], 'invoices', 'new' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,invoice_number,paid_at,total_minor,currency FROM %i
				 WHERE company_id=1 AND paid_at IS NOT NULL AND paid_at>=DATE_SUB(%s,INTERVAL 14 DAY) AND {$invoiceScope}
				 ORDER BY paid_at DESC LIMIT 50",
				$prefix . 'invoices',
				$now,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$number  = trim( (string) ( $r['invoice_number'] ?? '' ) );
			$items[] = $this->item( 'invoice_paid', $r['public_id'], trim( $tr( 'Invoice', 'Faktura' ) . ' ' . $number ) . $tr( ' has been paid', ' er betalt' ), (string) $r['paid_at'], 'invoices', 'new' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,job_number,due_at FROM %i
				 WHERE company_id=1 AND status NOT IN ('completed','cancelled') AND due_at<=DATE_ADD(%s,INTERVAL 14 DAY)
				   AND (%d=1 OR id IN ({$this->idList( $mineJobs )}) OR contact_id IN ({$this->idList( $mineContacts )}))
				 ORDER BY due_at LIMIT 50",
				$prefix . 'jobs',
				$now,
				$seesAll ? 1 : 0
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$number  = trim( (string) ( $r['job_number'] ?? '' ) );
			$items[] = $this->item( 'job_due', $r['public_id'], trim( $tr( 'Job', 'Opgave' ) . ' ' . $number ) . $tr( ' has a deadline', ' har en frist' ), $r['due_at'], 'jobs', $r['due_at'] < $now ? 'overdue' : 'upcoming' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,title,starts_at FROM %i
				 WHERE company_id=1 AND reminder_minutes IS NOT NULL
				   AND starts_at<=DATE_ADD(%s,INTERVAL reminder_minutes MINUTE) AND starts_at>DATE_SUB(%s,INTERVAL 1 DAY)
				   AND (assigned_user_id IS NULL OR assigned_user_id=%d)
				 ORDER BY starts_at LIMIT 50",
				$prefix . 'calendar_events',
				$now,
				$now,
				$userId
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$items[] = $this->item( 'calendar_reminder', $r['public_id'], $tr( 'Calendar: ', 'Kalender: ' ) . $r['title'], $r['starts_at'], 'calendar', 'upcoming' );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,display_name,original_name,uploaded_at FROM %i
				 WHERE company_id=1 AND uploaded_by != %d AND uploaded_at >= DATE_SUB(%s, INTERVAL 7 DAY)
				 ORDER BY uploaded_at DESC LIMIT 50",
				$prefix . 'receipts',
				$userId,
				$now
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$items[] = $this->item( 'receipt_uploaded', $r['public_id'], $tr( 'New receipt: ', 'Ny kvittering: ' ) . ( $r['display_name'] ?: $r['original_name'] ), $r['uploaded_at'], 'receipts', 'new' );
		}

		if ( $isAdmin ) {
			foreach ( $this->operationalFailures( $now, $danish ) as $failure ) {
				$items[] = $failure;
			}
			$update = $this->pluginUpdate( $danish );
			if ( $update !== null ) {
				$items[] = $update;
			}
		}

		/**
		 * Lets an add-on put something in the bell.
		 *
		 * Everything above is gathered from Lead to Cash's own tables, which
		 * an add-on cannot add rows to. Without this, work that lives beside
		 * the app - a letter from an authority with a deadline on it, say -
		 * has nowhere to appear except a page somebody has to remember to
		 * open, and the whole point of the bell is not having to remember.
		 *
		 * An added item is treated like any other from here on: it can be
		 * read and dismissed, it is filtered for a restricted user, and it
		 * sorts among the rest by its date. Use item shapes as built above:
		 * key, type, title, due_at, view, entity_id, severity.
		 *
		 * @param list<array<string,mixed>> $items
		 * @param int                       $userId Who is asking.
		 */
		$added = apply_filters( 'nimble_ltc_notifications', array(), $userId );
		foreach ( is_array( $added ) ? $added : array() as $item ) {
			if ( is_array( $item ) && isset( $item['key'], $item['title'], $item['due_at'], $item['view'] ) ) {
				$items[] = array(
					'key'       => (string) $item['key'],
					'type'      => (string) ( $item['type'] ?? 'addon' ),
					'title'     => trim( (string) $item['title'] ),
					'due_at'    => (string) $item['due_at'],
					'view'      => (string) $item['view'],
					'entity_id' => (string) ( $item['entity_id'] ?? '' ),
					'severity'  => in_array( (string) ( $item['severity'] ?? '' ), array( 'new', 'upcoming', 'overdue' ), true )
						? (string) $item['severity']
						: 'new',
				);
			}
		}

		$keys      = array_column( $items, 'key' );

		$read      = array();
		$dismissed = array();
		if ( $keys ) {
			$stateRows   = $wpdb->get_results( $wpdb->prepare( "SELECT notification_key, dismissed_at FROM {$wpdb->prefix}nimble_ltc_notification_reads WHERE user_id=%d", $userId ), ARRAY_A );
			$currentKeys = array_fill_keys( $keys, true );
			foreach ( is_array( $stateRows ) ? $stateRows : array() as $row ) {
				$key = (string) ( $row['notification_key'] ?? '' );
				if ( ! isset( $currentKeys[ $key ] ) ) {
					continue;
				}
				$read[ $key ] = true;
				if ( ! empty( $row['dismissed_at'] ) ) {
					$dismissed[ $key ] = true;
				}
			}
		}
		// Dismissed notifications stay hidden for this user until the underlying deadline changes (new key).
		$items = array_values( array_filter( $items, static fn( array $i ): bool => ! isset( $dismissed[ $i['key'] ] ) ) );
		foreach ( $items as &$item ) {
			$item['read'] = isset( $read[ $item['key'] ] );
		}
		unset( $item );

		$deduplicated = array();
		foreach ( $items as $item ) {
			$deduplicated[ (string) $item['key'] ] = $item;
		}
		$items = array_values( $deduplicated );

		/*
		 * Several of the sources above are company-wide by nature: quotes about
		 * to expire, invoices falling due, failed accounting exports. Their
		 * rows are gathered before anyone knows who is asking, so a restricted
		 * user is filtered here instead, against an allowlist of the views they
		 * are permitted to reach at all. An allowlist rather than a blocklist:
		 * a source added later is excluded until somebody decides otherwise.
		 */
		if ( AccessScope::restrictedNow() ) {
			$permitted = array( 'jobs', 'customers', 'documents', 'calendar' );
			$items     = array_values(
				array_filter(
					$items,
					static fn( array $i ): bool => in_array( (string) ( $i['view'] ?? '' ), $permitted, true )
				)
			);
		}

		usort(
			$items,
			static function ( array $a, array $b ): int {
				$dateOrder = strcmp( (string) $b['due_at'], (string) $a['due_at'] );
				return $dateOrder !== 0 ? $dateOrder : strcmp( (string) $b['key'], (string) $a['key'] );
			}
		);
		return array(
			'items'  => $items,
			'unread' => count( array_filter( $items, static fn( $i )=> ! $i['read'] ) ),
		);
	}
	/**
	 * En noegle, der maa skrives i tabellen.
	 *
	 * Husets egne er sha256 - 64 hex-tegn - og vagten her krævede netop det.
	 * Men filteret nimble_ltc_notifications lover et tilfoejet punkt, at det
	 * "kan laeses og ryddes som ethvert andet", og den slags noegler ser ud
	 * som 'nimble-dunning-wait-a1b2c3'. De blev tavst kasseret: knappen gjorde
	 * ingenting, notifikationen blev staaende, og der var intet at se efter.
	 *
	 * Noeglen kommer fra browseren, saa den skal stadig vaere snaever. Den
	 * bindes som en parameter, saa faren er ikke SQL men skrald i tabellen -
	 * og kolonnen er char(64), saa en laengere noegle ville blive klippet og
	 * aldrig passe igen. Derfor: smaa bogstaver, tal, bindestreg og
	 * understreg, hoejst 64 tegn.
	 *
	 * \z og ikke $: i PHP matcher $ ogsaa lige foer et afsluttende linjeskift,
	 * saa "nimble-dunning
" ville slippe igennem - blive skrevet med sit
	 * linjeskift og aldrig passe til den noegle, filteret giver naeste gang.
	 * Altsaa praecis den fejl, vagten her blev lavet om for at rette.
	 */
	private static function validKey( $key ): bool {
		return (bool) preg_match( '/^[a-z0-9][a-z0-9_\-]{0,63}\z/', (string) $key );
	}

	public function markRead( int $userId, array $keys ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		foreach ( array_slice( $keys, 0, 100 ) as $key ) {
			if ( ! self::validKey( $key ) ) {
				continue;
			}
			// Upsert that keeps dismissed_at intact (REPLACE would reset it).
			$wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (company_id, user_id, notification_key, read_at) VALUES (1, %d, %s, %s) ON DUPLICATE KEY UPDATE read_at = VALUES(read_at)',
					$wpdb->prefix . 'nimble_ltc_notification_reads',
					$userId,
					$key,
					$now
				)
			);}}
	public function markAll( int $userId ): void {
		$data = $this->list( $userId );
		$this->markRead( $userId, array_column( $data['items'], 'key' ) );}
	/** Hides the notifications for this user (they stay in the underlying data). */
	public function dismiss( int $userId, array $keys ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		foreach ( array_slice( $keys, 0, 200 ) as $key ) {
			if ( ! self::validKey( $key ) ) {
				continue;
			}
			$wpdb->replace(
				$wpdb->prefix . 'nimble_ltc_notification_reads',
				array(
					'company_id'       => 1,
					'user_id'          => $userId,
					'notification_key' => $key,
					'read_at'          => $now,
					'dismissed_at'     => $now,
				),
				array( '%d', '%d', '%s', '%s', '%s' )
			);
		}
	}
	public function dismissAll( int $userId ): void {
		$data = $this->list( $userId );
		$this->dismiss( $userId, array_column( $data['items'], 'key' ) );}
	/**
	 * Ids of the records this user is responsible for, for one entity type.
	 *
	 * @return list<int>
	 */
	private function responsibleIds( string $entityType, int $userId ): array {
		global $wpdb;
		if ( $userId < 1 ) {
			return array();
		}
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT entity_id FROM %i WHERE company_id=1 AND entity_type=%s AND user_id=%d LIMIT 2000',
				$wpdb->prefix . 'nimble_ltc_responsibilities',
				$entityType,
				$userId
			)
		);
		return array_map( 'intval', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Safe SQL id list. Never empty, so the surrounding IN () stays valid and
	 * simply matches nothing when the user owns nothing.
	 *
	 * @param list<int> $ids
	 */
	private function idList( array $ids ): string {
		$clean = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		return $clean === array() ? '0' : implode( ',', array_slice( $clean, 0, 2000 ) );
	}

	/**
	 * Turns a responsibility row into something the user can open.
	 *
	 * @return array{public_id:string,title:string,view:string}|null
	 */
	private function assignmentTarget( string $entityType, int $entityId, bool $danish ): ?array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';
		$map    = array(
			'lead'    => array( 'leads', 'leads', 'You were made responsible for an enquiry', 'Du er gjort ansvarlig for en henvendelse' ),
			'contact' => array( 'contacts', 'customers', 'You were made responsible for a customer', 'Du er gjort ansvarlig for en kunde' ),
			'job'     => array( 'jobs', 'jobs', 'You were made responsible for a job', 'Du er gjort ansvarlig for en opgave' ),
		);
		if ( ! isset( $map[ $entityType ] ) || $entityId < 1 ) {
			return null;
		}
		[$table, $view, $english, $danishText] = $map[ $entityType ];
		$publicId                              = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT public_id FROM %i WHERE id=%d AND company_id=1 LIMIT 1',
				$prefix . $table,
				$entityId
			)
		);
		if ( $publicId === '' ) {
			return null;
		}
		return array(
			'public_id' => $publicId,
			'title'     => $danish ? $danishText : $english,
			'view'      => $view,
		);
	}

	/**
	 * Things that failed and need a human: mail, form capture, accounting
	 * transfers and receipt uploads. Administrators only - see list().
	 *
	 * @return list<array<string,mixed>>
	 */
	private function operationalFailures( string $now, bool $danish ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';
		$items  = array();

		foreach ( array(
			'mail' => array( 'email deliveries failed in the last 24 hours', 'e-mails kunne ikke sendes i de sidste 24 timer' ),
			'form' => array( 'form submissions failed in the last 24 hours', 'formularindsendelser fejlede i de sidste 24 timer' ),
		) as $channel => $labels ) {
			$count = OperationsTelemetry::countSince( $channel, 'failed', 24 );
			if ( $count < 1 ) {
				continue;
			}
			$at      = OperationsTelemetry::lastAt( $channel, 'failed' ) ?: $now;
			$items[] = $this->item(
				'system_failure',
				$channel . ':' . gmdate( 'Y-m-d', strtotime( $at ) ?: time() ),
				$count . ' ' . ( $danish ? $labels[1] : $labels[0] ),
				$at,
				$channel === 'mail' ? 'settings' : 'settings',
				'overdue'
			);
		}

		if ( $this->tableExists( $prefix . 'accounting_exports' ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT e.public_id,e.provider,e.last_error,e.updated_at,i.invoice_number
					 FROM %i e LEFT JOIN %i i ON i.id=e.invoice_id
					 WHERE e.company_id=1 AND e.status='failed' AND e.updated_at>=DATE_SUB(%s,INTERVAL 30 DAY)
					 ORDER BY e.updated_at DESC LIMIT 20",
					$prefix . 'accounting_exports',
					$prefix . 'invoices',
					$now
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				$number  = trim( (string) ( $r['invoice_number'] ?? '' ) );
				$items[] = $this->item(
					'system_failure',
					(string) $r['public_id'],
					$danish
						? sprintf( 'Overførsel til %s fejlede%s', ucfirst( (string) $r['provider'] ), $number !== '' ? ' (faktura ' . $number . ')' : '' )
						: sprintf( 'Transfer to %s failed%s', ucfirst( (string) $r['provider'] ), $number !== '' ? ' (invoice ' . $number . ')' : '' ),
					(string) $r['updated_at'],
					'accounting',
					'overdue'
				);
			}
		}

		if ( $this->tableExists( $prefix . 'receipts' ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT public_id,display_name,original_name,updated_at FROM %i
					 WHERE company_id=1 AND last_error IS NOT NULL AND last_error<>'' AND updated_at>=DATE_SUB(%s,INTERVAL 30 DAY)
					 ORDER BY updated_at DESC LIMIT 20",
					$prefix . 'receipts',
					$now
				),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				$name    = (string) ( $r['display_name'] ?: $r['original_name'] );
				$items[] = $this->item(
					'system_failure',
					(string) $r['public_id'],
					( $danish ? 'Kvittering kunne ikke overføres: ' : 'Receipt could not be transferred: ' ) . $name,
					(string) $r['updated_at'],
					'receipts',
					'overdue'
				);
			}
		}

		$sync = get_option( 'nimble_ltc_accounting_payment_sync_last', array() );
		if ( is_array( $sync ) && ! empty( $sync['errors'] ) ) {
			$items[] = $this->item(
				'system_failure',
				'payment_sync:' . (string) ( $sync['at'] ?? '' ),
				$danish
					? sprintf( 'Hentning af betalingsstatus fejlede (%d)', (int) $sync['errors'] )
					: sprintf( 'Payment status check failed (%d)', (int) $sync['errors'] ),
				(string) ( $sync['at'] ?? $now ),
				'accounting',
				'overdue'
			);
		}

		return $items;
	}

	/** A pending Lead to Cash update, straight from WordPress's own check. */
	private function pluginUpdate( bool $danish ): ?array {
		$updates = get_site_transient( 'update_plugins' );
		$plugins = is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : array();
		foreach ( $plugins as $file => $data ) {
			$slug = strtok( (string) $file, '/' );
			if ( ! in_array( $slug, array( 'nimble-lead-to-cash', 'nimble-lead-to-cash-pro' ), true ) ) {
				continue;
			}
			$version = (string) ( is_object( $data ) ? ( $data->new_version ?? '' ) : ( $data['new_version'] ?? '' ) );
			$name    = $slug === 'nimble-lead-to-cash' ? 'Lead to Cash' : 'Lead to Cash Pro';
			return $this->item(
				'plugin_update',
				$slug . ':' . $version,
				$danish
					? sprintf( '%s %s er klar til opdatering', $name, $version )
					: sprintf( '%s %s is ready to install', $name, $version ),
				current_time( 'mysql', true ),
				'settings',
				'upcoming'
			);
		}
		return null;
	}

	private function tableExists( string $table ): bool {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	private function item( string $type, string $id, string $title, string $due, string $view, string $severity ): array {
		return array(
			'key'       => hash( 'sha256', $type . '|' . $id . '|' . $due ),
			'type'      => $type,
			'title'     => trim( $title ),
			'due_at'    => $due,
			'view'      => $view,
			'entity_id' => $id,
			'severity'  => $severity,
		);}
}
