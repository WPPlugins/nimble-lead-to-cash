<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dashboard aggregates intentionally read current plugin-owned table state; stale object-cache results would misreport operational data.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
use NimblePlugins\LeadToCash\Repositories\LeadRepository;
use NimblePlugins\LeadToCash\Repositories\ReportRepository;
use NimblePlugins\LeadToCash\Services\FiguresScope;
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\CreditedInvoices;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\OpenBalances;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class DashboardController {

	private const KPI_META = 'nimble_ltc_kpi_order';
	private const KPI_IDS  = array(
		'new_leads',
		'awaiting_customer',
		'quote_sent',
		'won',
		'open_leads',
		'overdue_followups',
		'due_soon_invoices',
		'overdue_invoices',
		'outstanding',
		'paid_month',
		'invoice_drafts',
		'booked_month',
	);

	public function __construct( private readonly SessionService $sessions ) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/dashboard',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/dashboard/kpi-order',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'saveKpiOrder' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'resetKpiOrder' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function show(): WP_REST_Response {
		global $wpdb;

		$prefix       = $wpdb->prefix . 'nimble_ltc_';
		$leadTable    = $prefix . 'leads';
		$invoiceTable = $prefix . 'invoices';
		$now          = current_time( 'mysql', true );
		$today        = current_time( 'Y-m-d', true );
		$dueUntil     = gmdate( 'Y-m-d', strtotime( $today . ' +14 days' ) );
		$monthStart   = current_time( 'Y-m-01 00:00:00', true );
		$nextMonth    = gmdate( 'Y-m-d H:i:s', strtotime( $monthStart . ' +1 month' ) );

		/*
		 * Conditional aggregation keeps all lead KPIs on one indexed table scan
		 * rather than re-reading the same table for every dashboard tile.
		 */
		$leadMetrics = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				 SUM(CASE WHEN status IS NULL OR TRIM(status) = '' OR status = 'new' THEN 1 ELSE 0 END) AS status_new,
				 SUM(CASE WHEN status = 'contacted' THEN 1 ELSE 0 END) AS status_contacted,
				 SUM(CASE WHEN status = 'awaiting_customer' THEN 1 ELSE 0 END) AS status_awaiting_customer,
				 SUM(CASE WHEN status = 'followup' THEN 1 ELSE 0 END) AS status_followup,
				 SUM(CASE WHEN status = 'meeting' THEN 1 ELSE 0 END) AS status_meeting,
				 SUM(CASE WHEN status = 'phone' THEN 1 ELSE 0 END) AS status_phone,
				 SUM(CASE WHEN status = 'email' THEN 1 ELSE 0 END) AS status_email,
				 SUM(CASE WHEN status = 'other_action' THEN 1 ELSE 0 END) AS status_other_action,
				 SUM(CASE WHEN status = 'inspection_scheduled' THEN 1 ELSE 0 END) AS status_inspection_scheduled,
				 SUM(CASE WHEN status = 'quote_drafting' THEN 1 ELSE 0 END) AS status_quote_drafting,
				 SUM(CASE WHEN status = 'quote_sent' THEN 1 ELSE 0 END) AS status_quote_sent,
				 SUM(CASE WHEN status = 'won' THEN 1 ELSE 0 END) AS status_won,
				 SUM(CASE WHEN status = 'lost' THEN 1 ELSE 0 END) AS status_lost,
				 SUM(CASE WHEN status IS NULL OR TRIM(status) = '' OR status NOT IN (" . LeadRepository::closedSqlList() . ") THEN 1 ELSE 0 END) AS open_leads,
				 SUM(CASE WHEN (status IS NULL OR TRIM(status) = '' OR status NOT IN (" . LeadRepository::closedSqlList() . ")) AND next_action_at IS NOT NULL AND next_action_at < %s THEN 1 ELSE 0 END) AS overdue_followups,
				 SUM(CASE WHEN (status IS NULL OR TRIM(status) = '' OR status NOT IN (" . LeadRepository::closedSqlList() . ")) AND next_action_at IS NOT NULL AND next_action_at >= %s AND next_action_at < DATE_ADD(%s, INTERVAL 7 DAY) THEN 1 ELSE 0 END) AS upcoming_followups,
				 SUM(CASE WHEN won_at >= %s AND won_at < %s THEN 1 ELSE 0 END) AS won_month
				 FROM %i WHERE company_id = 1" . AccessScope::clauseFor( 'leads' ) . FiguresScope::clause() . " AND archived_at IS NULL",
				$now,
				$now,
				$now,
				$monthStart,
				$nextMonth,
				$leadTable
			),
			ARRAY_A
		);
		$leadMetrics = is_array( $leadMetrics ) ? $leadMetrics : array();

		$leadCounts = array(
			'new'                  => (int) ( $leadMetrics['status_new'] ?? 0 ),
			'contacted'            => (int) ( $leadMetrics['status_contacted'] ?? 0 ),
			'awaiting_customer'    => (int) ( $leadMetrics['status_awaiting_customer'] ?? 0 ),
			'followup'             => (int) ( $leadMetrics['status_followup'] ?? 0 ),
			'meeting'              => (int) ( $leadMetrics['status_meeting'] ?? 0 ),
			'phone'                => (int) ( $leadMetrics['status_phone'] ?? 0 ),
			'email'                => (int) ( $leadMetrics['status_email'] ?? 0 ),
			'other_action'         => (int) ( $leadMetrics['status_other_action'] ?? 0 ),
			'inspection_scheduled' => (int) ( $leadMetrics['status_inspection_scheduled'] ?? 0 ),
			'quote_drafting'       => (int) ( $leadMetrics['status_quote_drafting'] ?? 0 ),
			'quote_sent'           => (int) ( $leadMetrics['status_quote_sent'] ?? 0 ),
			'won'                  => (int) ( $leadMetrics['status_won'] ?? 0 ),
			'lost'                 => (int) ( $leadMetrics['status_lost'] ?? 0 ),
		);

		/*
		 * A fully credited invoice and the credit note that cancels it are a
		 * correction, not turnover. Both leave every figure on the dashboard,
		 * for the same reason they leave the reports: an invoice settled by a
		 * credit note has nothing outstanding, which is what "paid" means to
		 * the database - so it would be counted as money received.
		 */
		$notCredited    = ( new CreditedInvoices( new Crypto() ) )->sqlExclusion();
		$invoiceMetrics = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				 SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS status_draft,
				 SUM(CASE WHEN status IN ('finalized','booked') THEN 1 ELSE 0 END) AS status_finalized,
				 SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) AS status_sent,
				 SUM(CASE WHEN status = 'paid' THEN 1 ELSE 0 END) AS status_paid,
				 SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date >= %s AND due_date <= %s THEN 1 ELSE 0 END) AS due_soon_count,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date >= %s AND due_date <= %s THEN total_minor ELSE 0 END),0) AS due_soon_minor,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date >= %s AND due_date <= %s THEN subtotal_minor ELSE 0 END),0) AS due_soon_subtotal_minor,
				 SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date < %s THEN 1 ELSE 0 END) AS overdue_count,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date < %s THEN total_minor ELSE 0 END),0) AS overdue_minor,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND due_date < %s THEN subtotal_minor ELSE 0 END),0) AS overdue_subtotal_minor,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') THEN total_minor ELSE 0 END),0) AS outstanding_minor,
				 COALESCE(SUM(CASE WHEN status IN ('finalized','booked','sent') THEN subtotal_minor ELSE 0 END),0) AS outstanding_subtotal_minor,
				 SUM(CASE WHEN status = 'paid' AND paid_at >= %s AND paid_at < %s THEN 1 ELSE 0 END) AS paid_month_count,
				 COALESCE(SUM(CASE WHEN status = 'paid' AND paid_at >= %s AND paid_at < %s THEN total_minor ELSE 0 END),0) AS paid_month_minor,
				 COALESCE(SUM(CASE WHEN status = 'paid' AND paid_at >= %s AND paid_at < %s THEN subtotal_minor ELSE 0 END),0) AS paid_month_subtotal_minor,
				 SUM(CASE WHEN booked_at >= %s AND booked_at < %s THEN 1 ELSE 0 END) AS booked_month_count,
				 COALESCE(SUM(CASE WHEN booked_at >= %s AND booked_at < %s THEN total_minor ELSE 0 END),0) AS booked_month_minor,
				 COALESCE(SUM(CASE WHEN booked_at >= %s AND booked_at < %s THEN subtotal_minor ELSE 0 END),0) AS booked_month_subtotal_minor
				 FROM %i WHERE company_id = 1" . AccessScope::clauseFor( 'invoices' ) . $notCredited . FiguresScope::clause(),
				$today,
				$dueUntil,
				$today,
				$dueUntil,
				$today,
				$dueUntil,
				$today,
				$today,
				$today,
				$monthStart,
				$nextMonth,
				$monthStart,
				$nextMonth,
				$monthStart,
				$nextMonth,
				$monthStart,
				$nextMonth,
				$monthStart,
				$nextMonth,
				$monthStart,
				$nextMonth,
				$invoiceTable
			),
			ARRAY_A
		);
		$invoiceMetrics = is_array( $invoiceMetrics ) ? $invoiceMetrics : array();

		/*
		 * The amounts are what is still owed - part payments and credit notes
		 * taken off each invoice - not the invoices' totals. The counts come
		 * from the same place, so a credit note with a due date of its own is
		 * not counted as an invoice due.
		 */
		$open     = new OpenBalances( new Crypto() );
		$all      = $open->sum();
		$dueSoon  = $open->sum( static fn ( array $i ): bool => $i['due_date'] !== '' && $i['due_date'] >= $today && $i['due_date'] <= $dueUntil );
		$overdue  = $open->sum( static fn ( array $i ): bool => $i['due_date'] !== '' && $i['due_date'] < $today );
		$invoiceMetrics['outstanding_minor']          = $all['total_minor'];
		$invoiceMetrics['outstanding_subtotal_minor'] = $all['subtotal_minor'];
		$invoiceMetrics['due_soon_minor']             = $dueSoon['total_minor'];
		$invoiceMetrics['due_soon_subtotal_minor']    = $dueSoon['subtotal_minor'];
		$invoiceMetrics['overdue_minor']              = $overdue['total_minor'];
		$invoiceMetrics['overdue_subtotal_minor']     = $overdue['subtotal_minor'];
		$invoiceMetrics['due_soon_count']             = $dueSoon['count'];
		$invoiceMetrics['overdue_count']              = $overdue['count'];

		$invoiceCounts = array(
			'draft'     => (int) ( $invoiceMetrics['status_draft'] ?? 0 ),
			'finalized' => (int) ( $invoiceMetrics['status_finalized'] ?? 0 ),
			'sent'      => (int) ( $invoiceMetrics['status_sent'] ?? 0 ),
			'paid'      => (int) ( $invoiceMetrics['status_paid'] ?? 0 ),
		);

		$countMetrics = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
				 (SELECT COUNT(*) FROM %i WHERE company_id = 1 AND status = 'customer'" . AccessScope::clauseFor( 'contacts' ) . FiguresScope::clause( '', 'id' ) . ") AS contacts,
				 (SELECT COUNT(*) FROM %i WHERE company_id = 1" . AccessScope::clauseFor( 'quotes' ) . FiguresScope::clause() . ") AS quotes,
				 (SELECT COUNT(*) FROM %i WHERE company_id = 1" . AccessScope::clauseFor( 'jobs' ) . FiguresScope::clause() . ") AS jobs",
				$prefix . 'contacts',
				$prefix . 'quotes',
				$prefix . 'jobs'
			),
			ARRAY_A
		);
		$countMetrics = is_array( $countMetrics ) ? $countMetrics : array();

		$recentLeads = $this->recentLeads( $leadTable, $prefix . 'contacts' );
		$dueInvoices = $this->dueInvoices( $invoiceTable );

		$user        = $this->sessions->currentUser();
		$storedOrder = $user ? get_user_meta( (int) $user->ID, self::KPI_META, true ) : array();
		$kpiOrder    = $this->sanitizeKpiOrder( is_array( $storedOrder ) ? $storedOrder : array() );

		return new WP_REST_Response(
			array(
				'lead_statuses'           => $leadCounts,
				'invoice_statuses'        => $invoiceCounts,
				'open_leads'              => (int) ( $leadMetrics['open_leads'] ?? 0 ),
				'overdue_followups'       => (int) ( $leadMetrics['overdue_followups'] ?? 0 ),
				'upcoming_followups'      => (int) ( $leadMetrics['upcoming_followups'] ?? 0 ),
				'due_soon_invoices'       => array(
					'count'        => (int) ( $invoiceMetrics['due_soon_count'] ?? 0 ),
					'total_minor'    => (int) ( $invoiceMetrics['due_soon_minor'] ?? 0 ),
					'subtotal_minor' => (int) ( $invoiceMetrics['due_soon_subtotal_minor'] ?? 0 ),
					'through_date' => $dueUntil,
				),
				'overdue_invoices'        => array(
					'count'       => (int) ( $invoiceMetrics['overdue_count'] ?? 0 ),
					'total_minor'    => (int) ( $invoiceMetrics['overdue_minor'] ?? 0 ),
					'subtotal_minor' => (int) ( $invoiceMetrics['overdue_subtotal_minor'] ?? 0 ),
				),
				'outstanding_total_minor'    => (int) ( $invoiceMetrics['outstanding_minor'] ?? 0 ),
				'outstanding_subtotal_minor' => (int) ( $invoiceMetrics['outstanding_subtotal_minor'] ?? 0 ),
				/*
				 * Vundet vaerdi i indevaerende maaned.
				 *
				 * Tallet hentes fra rapportens egen beregning frem for at blive
				 * regnet igen her. To beregninger af det samme driver fra
				 * hinanden, og saa staar Hovedsiden og Rapporter med hvert sit
				 * beloeb under det samme ord.
				 */
				'won_value_this_month'    => ( new ReportRepository( new Crypto() ) )->wonValueForPeriod(
					substr( $monthStart, 0, 10 ),
					gmdate( 'Y-m-d', strtotime( $nextMonth . ' -1 day' ) )
				),
				'paid_this_month'         => array(
					'count'          => (int) ( $invoiceMetrics['paid_month_count'] ?? 0 ),
					'total_minor'    => (int) ( $invoiceMetrics['paid_month_minor'] ?? 0 ),
					'subtotal_minor' => (int) ( $invoiceMetrics['paid_month_subtotal_minor'] ?? 0 ),
				),
				'booked_this_month'       => array(
					'count'          => (int) ( $invoiceMetrics['booked_month_count'] ?? 0 ),
					'total_minor'    => (int) ( $invoiceMetrics['booked_month_minor'] ?? 0 ),
					'subtotal_minor' => (int) ( $invoiceMetrics['booked_month_subtotal_minor'] ?? 0 ),
				),
				'won_this_month'          => (int) ( $leadMetrics['won_month'] ?? 0 ),
				'counts'                  => array(
					'contacts'  => (int) ( $countMetrics['contacts'] ?? 0 ),
					'quotes'    => (int) ( $countMetrics['quotes'] ?? 0 ),
					'jobs'      => (int) ( $countMetrics['jobs'] ?? 0 ),
					'completed' => $leadCounts['won'] + $leadCounts['lost'],
					'reviews'   => 0,
				),
				'kpi_order'               => $kpiOrder,
				'recent_leads'            => $recentLeads,
				'due_invoices'            => $dueInvoices,
				'generated_at'            => $now,
			)
		);
	}

	/** @return list<array<string,mixed>> */
	private function recentLeads( string $leadTable, string $contactTable ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.public_id,l.status,l.details_cipher,l.created_at,c.pii_cipher AS contact_pii_cipher
                 FROM %i l INNER JOIN %i c ON c.id=l.contact_id AND c.company_id=l.company_id
                 WHERE l.company_id=1 AND l.archived_at IS NULL" . AccessScope::clauseFor( 'leads', 'l' ) . " ORDER BY l.created_at DESC,l.id DESC LIMIT 5",
				$leadTable,
				$contactTable
			),
			ARRAY_A
		);
		$crypto = new \NimblePlugins\LeadToCash\Services\Crypto();
		return array_values( array_map(
			static function ( array $row ) use ( $crypto ): array {
				$details = $crypto->decryptArray( (string) $row['details_cipher'] );
				$contact = $crypto->decryptArray( (string) $row['contact_pii_cipher'] );
				return array(
					'public_id'  => (string) $row['public_id'],
					'status'     => (string) ( $row['status'] ?: 'new' ),
					'subject'    => (string) ( $details['subject'] ?? '' ),
					'created_at' => (string) $row['created_at'],
					'contact'    => array( 'name' => (string) ( $contact['name'] ?? '' ) ),
				);
			},
			is_array( $rows ) ? $rows : array()
		) );
	}

	/** @return list<array<string,mixed>> */
	private function dueInvoices( string $invoiceTable ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,status,due_date,total_minor,snapshot_cipher
                 FROM %i WHERE company_id=1 AND status IN ('finalized','booked','sent') AND due_date IS NOT NULL AND total_minor>0" . AccessScope::clauseFor( 'invoices' ) . "
                 ORDER BY due_date ASC,id DESC LIMIT 50",
				$invoiceTable
			),
			ARRAY_A
		);
		$crypto   = new \NimblePlugins\LeadToCash\Services\Crypto();
		$balances = array();
		foreach ( ( new OpenBalances( $crypto ) )->invoices() as $open ) {
			$balances[ $open['public_id'] ] = $open;
		}
		/*
		 * Credit notes (total_minor > 0 above), and invoices with nothing left
		 * to pay - fully credited, or settled by part payments and a credit -
		 * are not due.
		 */
		$rows = array_slice(
			array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn ( array $row ): bool => isset( $balances[ (string) $row['public_id'] ] ) ) ),
			0,
			5
		);
		return array_values( array_map(
			static function ( array $row ) use ( $crypto, $balances ): array {
				$snapshot = $crypto->decryptArray( (string) $row['snapshot_cipher'] );
				$open = $balances[ (string) $row['public_id'] ] ?? null;
				return array(
					'public_id'   => (string) $row['public_id'],
					'outstanding_minor' => (int) ( $open['outstanding_minor'] ?? $row['total_minor'] ),
					'status'      => (string) ( $row['status'] === 'booked' ? 'finalized' : $row['status'] ),
					'due_date'    => (string) $row['due_date'],
					'total_minor' => (int) $row['total_minor'],
					'customer'    => is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array(),
				);
			},
			is_array( $rows ) ? $rows : array()
		) );
	}

	public function saveKpiOrder( WP_REST_Request $request ): WP_REST_Response {
		$payload = (array) $request->get_json_params();
		$order   = $this->sanitizeKpiOrder( is_array( $payload['order'] ?? null ) ? $payload['order'] : array() );
		$user    = $this->sessions->currentUser();
		if ( $user ) {
			update_user_meta( (int) $user->ID, self::KPI_META, $order );
		}
		return new WP_REST_Response( array( 'order' => $order ) );
	}

	public function resetKpiOrder(): WP_REST_Response {
		$user = $this->sessions->currentUser();
		if ( $user ) {
			delete_user_meta( (int) $user->ID, self::KPI_META );
		}
		return new WP_REST_Response( array( 'order' => self::KPI_IDS ) );
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();
		if ( ! $user ) {
			return SessionService::sessionExpired();
		}
		if ( ! user_can( $user, 'nimble_ltc_manage' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to change the dashboard.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	/** @param array<int,mixed> $order @return list<string> */
	private function sanitizeKpiOrder( array $order ): array {
		$clean = array();
		foreach ( $order as $id ) {
			$id = sanitize_key( (string) $id );
			if ( in_array( $id, self::KPI_IDS, true ) && ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}
		}
		foreach ( self::KPI_IDS as $id ) {
			if ( ! in_array( $id, $clean, true ) ) {
				$clean[] = $id;
			}
		}
		return $clean;
	}

	public function canRead(): bool|WP_Error {
		/*
		 * Her blev en snaevret bruger tidligere afvist helt.
		 *
		 * AEndret 27-11-2026 paa Tims bestilling: hovedsiden skal tilpasses
		 * tildelingen. Afgraensningen ligger i show(), hvor hver forespoergsel
		 * baerer sin AccessScope::clauseFor() - og tools/check/dashboard-scope.php
		 * laeser filen efter og fejler, hvis et forespoergselssted mangler sin.
		 *
		 * Den vigtige del er, at der ikke er noget at glemme at *tilfoeje*: en
		 * ukendt enhed giver 1=0, og en tom tildeling giver 1=0. Det, der gaar
		 * galt, bliver tomt - ikke en andens tal.
		 */
		$user = $this->sessions->currentUser();
		return ( $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' ) )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}
}
