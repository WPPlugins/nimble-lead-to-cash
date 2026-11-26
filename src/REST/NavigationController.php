<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Navigation counters intentionally reflect current plugin-owned table state.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\CreditedInvoices;
use NimblePlugins\LeadToCash\Services\Crypto;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class NavigationController {

	private const CUSTOMER_SEEN_META  = 'nimble_ltc_nav_customers_seen_at';
	private const COMPLETED_SEEN_META = 'nimble_ltc_nav_completed_seen_at';

	/*
	 * Tidsregistreringerne huskes pr. opgave, ikke pr. liste.
	 *
	 * De to ovenfor er ét tidsstempel hver: har man aabnet listen, er hele
	 * listen set. Det duer ikke her. Et tilsyn staar inde paa opgaven, saa man
	 * har kun set det, hvis man har aabnet netop den opgave - og at aabne én
	 * opgave maa ikke rydde maerket paa de ni andre. Derfor et kort fra
	 * opgavens public_id til tidspunktet, den blev aabnet.
	 *
	 * Kortet holdes i skak af vinduet nedenfor: kun opgaver med en
	 * registrering inden for de seneste 30 dage bliver staaende i det.
	 */
	private const JOB_VISITS_SEEN_META = 'nimble_ltc_nav_job_visits_seen';

	/*
	 * Hvor langt tilbage et tilsyn kan gøre en opgave groen.
	 *
	 * Uden et vindue ville hver eneste gamle opgave med tid paa lyse op den
	 * dag, maerket blev taget i brug, og saa ville det foerste indtryk af
	 * funktionen vaere en liste, der er groen hele vejen ned. Tredive dage er
	 * det samme vindue, nye henvendelser bruger.
	 */
	private const VISIT_WINDOW_DAYS = 30;

	public function __construct( private readonly SessionService $sessions ) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/navigation-counts',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/navigation-counts/seen',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'markSeen' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
	}

	public function index(): WP_REST_Response {
		$userId = (int) $this->sessions->currentUser()?->ID;
		$this->initializeSeenMarkers( $userId );
		return new WP_REST_Response( $this->counts( $userId ) );
	}

	public function markSeen( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$params  = (array) $request->get_json_params();
		$section = sanitize_key( (string) ( $params['section'] ?? '' ) );

		/*
		 * Tilsynene meldes set for én opgave ad gangen, og id'et foelger med.
		 * De oevrige sektioner er hele lister og har ikke et id.
		 */
		if ( $section === 'job_visits' ) {
			$jobId = (string) ( $params['id'] ?? '' );
			if ( $jobId === '' ) {
				return new WP_Error(
					'nimble_ltc_invalid_navigation_section',
					'The job is missing.',
					array( 'status' => 400 )
				);
			}
			$userId = (int) $this->sessions->currentUser()?->ID;
			$seen   = $this->jobVisitsSeen( $userId );
			$seen[ $jobId ] = current_time( 'mysql', true );
			update_user_meta( $userId, self::JOB_VISITS_SEEN_META, $seen );
			return new WP_REST_Response( $this->counts( $userId ) );
		}

		$metaKey = match ( $section ) {
			'customers' => self::CUSTOMER_SEEN_META,
			'completed' => self::COMPLETED_SEEN_META,
			default     => '',
		};
		if ( $metaKey === '' ) {
			return new WP_Error(
				'nimble_ltc_invalid_navigation_section',
				'The navigation section is invalid.',
				array( 'status' => 400 )
			);
		}

		$userId = (int) $this->sessions->currentUser()?->ID;
		update_user_meta( $userId, $metaKey, current_time( 'mysql', true ) );
		return new WP_REST_Response( $this->counts( $userId ) );
	}

	/**
	 * The badge, and the rows behind it, from one source.
	 *
	 * The counters were five COUNT(*) subqueries, and each list worked out for
	 * itself which rows deserved attention. That is the same rule written
	 * twice, and the note further down about the invoice counter is what
	 * happens when two copies drift apart: the badge chased a claim the list
	 * no longer showed.
	 *
	 * So the rows are selected here, and the count is how many came back. The
	 * app marks exactly those rows, which means a badge can no longer point at
	 * something the list does not show. The ids ride along under 'highlights';
	 * the five plain numbers stay where they were, so a Pro that has not been
	 * updated yet reads the response exactly as before.
	 *
	 * @return array<string,int|array<string,list<string>>>
	 */
	private function counts( int $userId ): array {
		$highlights = $this->highlighted( $userId );
		$counts     = array();
		foreach ( $highlights as $section => $ids ) {
			$counts[ $section ] = count( $ids );
		}
		$counts['highlights'] = $highlights;

		return $counts;
	}

	/**
	 * @return array<string,list<string>> Section => public ids of the rows counted.
	 */
	private function highlighted( int $userId ): array {
		global $wpdb;

		/*
		 * These five counters are company-wide by construction - new enquiries,
		 * recently won customers, overdue jobs, overdue invoices, completed
		 * work - and one of them counts invoices. None of it belongs to a
		 * consultant, and a badge is not worth a scoped rewrite of the query,
		 * so a restricted user simply gets zeroes.
		 */
		if ( AccessScope::restrictedNow() ) {
			return array(
				'enquiries'  => array(),
				'customers'  => array(),
				'jobs'       => array(),
				'invoices'   => array(),
				'completed'  => array(),
				'timelogged' => array(),
			);
		}

		$customersSeen = (string) get_user_meta( $userId, self::CUSTOMER_SEEN_META, true );
		$completedSeen = (string) get_user_meta( $userId, self::COMPLETED_SEEN_META, true );
		$nowUtc        = current_time( 'mysql', true );
		/* Et doegn frem. Regnet i UTC som alt andet her, saa et sommertidsskift
		   ikke goer vinduet til 23 eller 25 timer. */
		$soonUtc       = gmdate( 'Y-m-d H:i:s', strtotime( $nowUtc . ' UTC' ) + 86400 );
		$todayLocal    = wp_date( 'Y-m-d', null, wp_timezone() );

		/*
		 * The invoice counter must mean the same thing as the word next to it.
		 *
		 * It said "overdue" but asked a wider question, and the badge drifted
		 * away from the list it links to in two ways. An invoice cancelled in
		 * full by a credit note keeps status 'sent' - closeIfSettledByCredit()
		 * only closes one that was also part paid - so it kept a due date that
		 * went by, and the badge chased a claim that no longer exists. And
		 * due_date<=today counts an invoice due today, while the list gives the
		 * customer the day out.
		 *
		 * Both are settled here the way the dashboard, the payment reminders
		 * and the dunning plan already settle them: leave the credited out, and
		 * overdue starts the day after.
		 */
		$notCredited = ( new CreditedInvoices( new Crypto() ) )->sqlExclusion();

		/*
		 * The customer badge asks about enquiries but hangs over a list of
		 * customers, and the two are not the same thing: one customer can win
		 * two enquiries in the same stretch. It counted the enquiries, so it
		 * could say two about a list with one row to show for it. It now
		 * counts the customers it can point at - DISTINCT does that - which is
		 * what the word next to it has always said.
		 */
		return array(
			'enquiries' => $this->ids(
				"SELECT public_id FROM %i WHERE company_id=1 AND status='new' AND archived_at IS NULL ORDER BY created_at DESC",
				$wpdb->prefix . 'nimble_ltc_leads'
			),
			'customers' => $this->ids(
				"SELECT DISTINCT c.public_id FROM %i l INNER JOIN %i c ON c.id=l.contact_id AND c.company_id=l.company_id
				 WHERE l.company_id=1 AND l.status='won' AND l.archived_at IS NULL AND l.won_at IS NOT NULL AND l.won_at>%s",
				$wpdb->prefix . 'nimble_ltc_leads',
				$wpdb->prefix . 'nimble_ltc_contacts',
				$customersSeen
			),
			/*
			 * Et doegn frem, ikke kun det der allerede er overskredet.
			 *
			 * En frist i morgen tidlig er den, der kan naas - er den foerst
			 * passeret, er skaden sket, og maerket kommer for sent. Derfor
			 * taeller baade det forfaldne og det, der forfalder inden for 24
			 * timer, med i det samme maerke: begge dele kraever noget af en i
			 * dag, og to slags maerker ville bare skulle laeres udenad.
			 */
			'jobs'      => $this->ids(
				"SELECT public_id FROM %i WHERE company_id=1 AND status IN ('planned','in_progress','waiting') AND due_at IS NOT NULL AND due_at<=%s ORDER BY due_at ASC",
				$wpdb->prefix . 'nimble_ltc_jobs',
				$soonUtc
			),
			'invoices'  => $this->ids(
				"SELECT public_id FROM %i WHERE company_id=1 AND status='sent' AND due_date IS NOT NULL AND due_date<%s{$notCredited} ORDER BY due_date ASC",
				$wpdb->prefix . 'nimble_ltc_invoices',
				$todayLocal
			),
			'completed' => $this->ids(
				"SELECT public_id FROM %i WHERE company_id=1 AND status='completed' AND COALESCE(completed_at,updated_at)>%s",
				$wpdb->prefix . 'nimble_ltc_jobs',
				$completedSeen
			),
			'timelogged' => $this->unseenTimeLogged( $userId, $nowUtc ),
		);
	}

	/**
	 * Opgaver med en registreret tid, brugeren ikke har vaeret inde og se.
	 *
	 * Et tilsyn uden minutter er en aftale, ikke en registrering, saa det
	 * taeller ikke med - maerket skal betyde "her er der skrevet tid paa".
	 * Sammenligningen mod det sete sker i PHP og ikke i SQL, fordi kortet
	 * ligger i brugerens meta og ikke i en tabel, der kan joines.
	 *
	 * @return list<string>
	 */
	private function unseenTimeLogged( int $userId, string $nowUtc ): array {
		global $wpdb;

		$floor = gmdate(
			'Y-m-d H:i:s',
			strtotime( $nowUtc . ' UTC' ) - ( self::VISIT_WINDOW_DAYS * 86400 )
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.public_id AS public_id, MAX(v.created_at) AS logged_at
				 FROM %i v
				 INNER JOIN %i j ON j.id=v.job_id AND j.company_id=v.company_id
				 WHERE v.company_id=1 AND v.status='performed' AND v.duration_minutes>0
				   AND v.created_at>%s
				 GROUP BY j.public_id
				 ORDER BY logged_at DESC
				 LIMIT 500",
				$wpdb->prefix . 'nimble_ltc_job_visits',
				$wpdb->prefix . 'nimble_ltc_jobs',
				$floor
			),
			ARRAY_A
		);

		$seen  = $this->jobVisitsSeen( $userId );
		$ids   = array();
		$keep  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$jobId  = (string) $row['public_id'];
			$logged = (string) $row['logged_at'];
			if ( isset( $seen[ $jobId ] ) ) {
				// Opgaven er stadig inden for vinduet, saa dens maerke beholdes.
				$keep[ $jobId ] = $seen[ $jobId ];
				if ( $logged <= $seen[ $jobId ] ) {
					continue;
				}
			}
			$ids[] = $jobId;
		}

		/*
		 * Kortet beskaeres til det, der stadig kan lyse op. Ellers voksede det
		 * med én post for hver opgave, nogen nogensinde har aabnet, og en
		 * brugermeta er ikke et sted at samle paa den slags.
		 */
		if ( $keep !== $seen ) {
			update_user_meta( $userId, self::JOB_VISITS_SEEN_META, $keep );
		}

		return $ids;
	}

	/** @return array<string,string> Opgavens public_id => hvornaar den blev aabnet. */
	private function jobVisitsSeen( int $userId ): array {
		$stored = get_user_meta( $userId, self::JOB_VISITS_SEEN_META, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$seen = array();
		foreach ( $stored as $jobId => $at ) {
			$seen[ (string) $jobId ] = (string) $at;
		}

		return $seen;
	}

	/**
	 * @param  string                $sql  Query selecting a single public_id column.
	 * @param  string|int|float|bool ...$args Placeholder values, in order.
	 * @return list<string>
	 */
	private function ids( string $sql, ...$args ): array {
		global $wpdb;

		$rows = $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) );

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : array();
	}

	private function initializeSeenMarkers( int $userId ): void {
		$now = current_time( 'mysql', true );
		if ( get_user_meta( $userId, self::CUSTOMER_SEEN_META, true ) === '' ) {
			update_user_meta( $userId, self::CUSTOMER_SEEN_META, $now );
		}
		if ( get_user_meta( $userId, self::COMPLETED_SEEN_META, true ) === '' ) {
			update_user_meta( $userId, self::COMPLETED_SEEN_META, $now );
		}
	}

	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		return $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' )
			? true
			: new WP_Error( 'unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		$user = $this->sessions->currentUser();
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
