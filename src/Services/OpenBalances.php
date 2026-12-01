<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Repositories\PaymentRepository;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * What customers still owe, invoice by invoice: the total, less the part
 * payments received and the credit notes issued on it.
 *
 * Summing the open invoices' totals in SQL - the old way - counted a part-paid
 * invoice at its full amount. Credit notes were netted by adding their
 * negative totals, which also subtracted a refund on an invoice that was long
 * since paid. Here each credit is taken off the invoice it belongs to, and a
 * credit note is never a figure of its own.
 *
 * Memoised for the request only, like CreditedInvoices.
 */
final class OpenBalances {

	/** @var array<int,array{public_id:string,contact_id:int,due_date:string,status:string,outstanding_minor:int,outstanding_ex_vat_minor:int}>|null */
	private static ?array $memo = null;

	public function __construct( private readonly Crypto $crypto ) {}

	/**
	 * Every issued, unpaid invoice with something still owed, by row id.
	 *
	 * @return array<int,array{public_id:string,contact_id:int,due_date:string,status:string,outstanding_minor:int,outstanding_ex_vat_minor:int}>
	 */
	public function invoices(): array {
		if ( self::$memo !== null ) {
			return self::$memo;
		}
		global $wpdb;
		$credited = new CreditedInvoices( $this->crypto );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				/*
				 * Afgraensningen hoerer her og ikke hos kalderen.
				 *
				 * Hovedsiden henter sit udestaaende herfra, og foer
				 * 27-11-2026 var det ikke snaevret: en tildelt bruger saa
				 * husets samlede udestaaende paa sin forside, selv om alt
				 * andet paa siden var hans eget. Det blev opdaget ved at
				 * sammenligne svaret for to brugere felt for felt - ikke af
				 * vagten, der kun laeser DashboardController.
				 *
				 * Kundelisten og fakturaskaermen henter ogsaa herfra, og de
				 * skal snaevres paa samme maade.
				 */
				"SELECT id,public_id,contact_id,due_date,status,total_minor,subtotal_minor FROM %i
				 WHERE company_id=1 AND status IN ('finalized','booked','sent') AND total_minor>0"
				. AccessScope::clauseFor( 'invoices' ) . $credited->sqlExclusion(),
				$wpdb->prefix . 'nimble_ltc_invoices'
			),
			ARRAY_A
		);
		$paid    = ( new PaymentRepository() )->paidByInvoice();
		$credits = $credited->amounts();
		$open    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id          = (int) $row['id'];
			$total       = (int) $row['total_minor'];
			$outstanding = max( 0, $total - (int) ( $paid[ $id ] ?? 0 ) - (int) ( $credits[ (string) $row['public_id'] ] ?? 0 ) );
			if ( $outstanding < 1 ) {
				continue;
			}
			$open[ $id ] = array(
				'public_id'                => (string) $row['public_id'],
				'contact_id'               => (int) $row['contact_id'],
				'due_date'                 => (string) ( $row['due_date'] ?? '' ),
				'status'                   => (string) $row['status'],
				'outstanding_minor'        => $outstanding,
				// VAT in proportion: a quarter paid is a quarter of the VAT paid.
				'outstanding_ex_vat_minor' => $outstanding === $total
					? (int) $row['subtotal_minor']
					: (int) round( $outstanding * (int) $row['subtotal_minor'] / $total ),
			);
		}
		return self::$memo = $open;
	}

	/**
	 * Totals over the open invoices, optionally only those the filter accepts.
	 *
	 * @param callable(array<string,mixed>):bool|null $filter
	 * @return array{count:int,total_minor:int,subtotal_minor:int}
	 */
	public function sum( ?callable $filter = null ): array {
		$sum = array( 'count' => 0, 'total_minor' => 0, 'subtotal_minor' => 0 );
		foreach ( $this->invoices() as $invoice ) {
			/*
			 * En undtaget kunde tæller ikke med i husets udestående, men skylder
			 * stadig sit eget. Filtret sidder derfor her og ikke i invoices():
			 * byContact() - og dermed kundens eget kort - skal blive ved med at
			 * vise beløbet.
			 */
			if ( FiguresScope::excludes( (int) $invoice['contact_id'] ) ) {
				continue;
			}
			if ( $filter !== null && ! $filter( $invoice ) ) {
				continue;
			}
			++$sum['count'];
			$sum['total_minor']    += $invoice['outstanding_minor'];
			$sum['subtotal_minor'] += $invoice['outstanding_ex_vat_minor'];
		}
		return $sum;
	}

	/** @return array<int,array{total_minor:int,subtotal_minor:int}> By contact row id. */
	public function byContact(): array {
		$by = array();
		foreach ( $this->invoices() as $invoice ) {
			$contact = $invoice['contact_id'];
			$by[ $contact ]['total_minor']    = ( $by[ $contact ]['total_minor'] ?? 0 ) + $invoice['outstanding_minor'];
			$by[ $contact ]['subtotal_minor'] = ( $by[ $contact ]['subtotal_minor'] ?? 0 ) + $invoice['outstanding_ex_vat_minor'];
		}
		return $by;
	}

	/** Called after a payment or a status change in this request. */
	public static function forget(): void {
		self::$memo = null;
	}
}
