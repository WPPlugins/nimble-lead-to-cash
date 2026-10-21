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

	/** @return array<string,int> */
	private function counts( int $userId ): array {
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
				'enquiries' => 0,
				'customers' => 0,
				'jobs'      => 0,
				'invoices'  => 0,
				'completed' => 0,
			);
		}

		$customersSeen = (string) get_user_meta( $userId, self::CUSTOMER_SEEN_META, true );
		$completedSeen = (string) get_user_meta( $userId, self::COMPLETED_SEEN_META, true );
		$nowUtc        = current_time( 'mysql', true );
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

		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				 (SELECT COUNT(*) FROM %i WHERE company_id=1 AND status='new' AND archived_at IS NULL) AS enquiries,
				 (SELECT COUNT(*) FROM %i WHERE company_id=1 AND status='won' AND archived_at IS NULL AND won_at IS NOT NULL AND won_at>%s) AS customers,
				 (SELECT COUNT(*) FROM %i WHERE company_id=1 AND status IN ('planned','in_progress','waiting') AND due_at IS NOT NULL AND due_at<=%s) AS jobs,
				 (SELECT COUNT(*) FROM %i WHERE company_id=1 AND status='sent' AND due_date IS NOT NULL AND due_date<%s{$notCredited}) AS invoices,
				 (SELECT COUNT(*) FROM %i WHERE company_id=1 AND status='completed' AND COALESCE(completed_at,updated_at)>%s) AS completed",
				$wpdb->prefix . 'nimble_ltc_leads',
				$wpdb->prefix . 'nimble_ltc_leads',
				$customersSeen,
				$wpdb->prefix . 'nimble_ltc_jobs',
				$nowUtc,
				$wpdb->prefix . 'nimble_ltc_invoices',
				$todayLocal,
				$wpdb->prefix . 'nimble_ltc_jobs',
				$completedSeen
			),
			ARRAY_A
		);
		$counts = is_array( $counts ) ? $counts : array();

		return array(
			'enquiries' => max( 0, (int) ( $counts['enquiries'] ?? 0 ) ),
			'customers' => max( 0, (int) ( $counts['customers'] ?? 0 ) ),
			'jobs'      => max( 0, (int) ( $counts['jobs'] ?? 0 ) ),
			'invoices'  => max( 0, (int) ( $counts['invoices'] ?? 0 ) ),
			'completed' => max( 0, (int) ( $counts['completed'] ?? 0 ) ),
		);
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
