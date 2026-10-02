<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\Crypto;

final class CompletedRepository {

	public function __construct( private readonly Crypto $crypto ) {
	}

	/** @return array{items:list<array<string,mixed>>,stats:array<string,int>,total:int} */
	public function list(): array {
		global $wpdb;
		$items = array();

		$jobs = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.public_id,j.job_number,j.status,j.completed_at,j.updated_at,j.details_cipher,c.pii_cipher,
			        (SELECT COUNT(*) FROM %i i WHERE i.company_id=j.company_id AND i.job_id=j.id) AS invoice_count
             FROM %i j INNER JOIN %i c ON c.id=j.contact_id AND c.company_id=j.company_id
             WHERE j.company_id=1 AND j.status='completed'" . AccessScope::clauseFor( 'jobs', 'j' ) . "
             ORDER BY COALESCE(j.completed_at,j.updated_at) DESC,j.id DESC",
				$wpdb->prefix . 'nimble_ltc_invoices',
				$wpdb->prefix . 'nimble_ltc_jobs',
				$wpdb->prefix . 'nimble_ltc_contacts'
			),
			ARRAY_A
		);
		foreach ( is_array( $jobs ) ? $jobs : array() as $row ) {
			$details  = $this->crypto->decryptArray( (string) $row['details_cipher'] );
			$customer = $this->crypto->decryptArray( (string) $row['pii_cipher'] );
			$items[]  = array(
				'entity_type'   => 'job',
				'public_id'     => (string) $row['public_id'],
				'status'        => 'completed',
				'number'        => (string) ( $row['job_number'] ?: 'Job' ),
				'title'         => (string) ( $details['title'] ?? '' ),
				'customer_name' => (string) ( $customer['name'] ?? '' ),
				'completed_at'  => (string) ( $row['completed_at'] ?: $row['updated_at'] ),
				'invoice_count' => (int) ( $row['invoice_count'] ?? 0 ),
				'total_minor'   => 0,
			);
		}

		return array(
			'items' => $items,
			'stats' => array(
				'all'         => count( $items ),
				'job'         => count( $items ),
				'lead'        => 0,
				'quote'       => 0,
				'invoice'     => 0,
				'value_minor' => 0,
			),
			'total' => count( $items ),
		);
	}
}
