<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * The invoices a credit note has cancelled in full, and the credit notes that
 * cancel them.
 *
 * A full credit is a correction, not turnover followed by a refund, so both
 * sides leave the figures together. Left in, the pair is worse than noise: a
 * credit note settles the invoice to zero, and "nothing outstanding" is what an
 * accounting system calls paid - so an invoice nobody ever paid is counted as
 * revenue received.
 *
 * A partial credit is deliberately not listed here. Its negative amount nets
 * against the invoice in the same totals, which is the right answer for a
 * partial refund.
 */
final class CreditedInvoices {

	/**
	 * Memoised for the request only.
	 *
	 * Several figures on one screen ask the same question, and the answer
	 * cannot change while a single request runs. A cache that outlived the
	 * request would instead mean the dashboard kept showing an invoice as
	 * turnover for minutes after it was credited, which is exactly the lag this
	 * whole change exists to remove.
	 *
	 * @var list<int>|null
	 */
	private static ?array $memo = null;

	/**
	 * Issued credit per original invoice, full and partial alike, by the
	 * invoice's public id. Memoised with the ids, for the same reason.
	 *
	 * @var array<string,int>|null
	 */
	private static ?array $amounts = null;

	public function __construct( private readonly Crypto $crypto ) {}

	/**
	 * Row ids to leave out of every money figure.
	 *
	 * @return list<int>
	 */
	public function ids(): array {
		if ( self::$memo === null ) {
			self::$memo = $this->load();
		}
		return self::$memo;
	}

	/**
	 * How much has been credited on each invoice by issued credit notes, in
	 * minor units, keyed by the invoice's public id. This is what takes a
	 * partial credit off what the customer still owes; a full credit shows up
	 * here too, with the whole total.
	 *
	 * @return array<string,int>
	 */
	public function amounts(): array {
		if ( self::$amounts === null ) {
			self::$memo = $this->load();
		}
		return self::$amounts ?? array();
	}

	/** An SQL fragment excluding them, or '' when there are none. */
	public function sqlExclusion( string $column = 'id' ): string {
		$ids = $this->ids();
		return $ids === array() ? '' : ' AND ' . $column . ' NOT IN (' . implode( ',', $ids ) . ')';
	}

	/** @return list<int> */
	private function load(): array {
		global $wpdb;

		/*
		 * Credit notes are stored with negative totals, so they can be found
		 * without decrypting every invoice in the database - only the negative
		 * rows are opened, and only to read which invoice they belong to.
		 *
		 * Only an issued credit note cancels anything. A draft is created the
		 * moment someone clicks "Kreditér" - to look at it, or to abandon it -
		 * and it already carries the full negative amount, so counting drafts
		 * would empty the invoice out of every figure while the user was still
		 * deciding, and put it back if they discarded the draft.
		 */
		$notes = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,total_minor,snapshot_cipher FROM %i WHERE company_id=1 AND total_minor<0 AND status IN ('finalized','sent','paid') ORDER BY id DESC LIMIT 2000",
				$wpdb->prefix . 'nimble_ltc_invoices'
			),
			ARRAY_A
		) ?: array();
		self::$amounts = array();
		if ( $notes === array() ) {
			return array();
		}

		$creditedMinor = array();
		$noteIds       = array();
		foreach ( $notes as $note ) {
			$snapshot = $this->crypto->decryptArray( (string) ( $note['snapshot_cipher'] ?? '' ) );
			if ( (string) ( $snapshot['document_type'] ?? '' ) !== 'credit_note' ) {
				continue;
			}
			$origin = trim( (string) ( $snapshot['original_invoice_public_id'] ?? '' ) );
			if ( $origin === '' ) {
				continue;
			}
			$creditedMinor[ $origin ] = ( $creditedMinor[ $origin ] ?? 0 ) + abs( (int) ( $note['total_minor'] ?? 0 ) );
			$noteIds[ $origin ][]     = (int) ( $note['id'] ?? 0 );
		}
		self::$amounts = $creditedMinor;
		if ( $creditedMinor === array() ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $creditedMinor ), '%s' ) );
		$originals    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,public_id,total_minor FROM {$wpdb->prefix}nimble_ltc_invoices WHERE company_id=1 AND public_id IN ($placeholders)",
				...array_keys( $creditedMinor )
			),
			ARRAY_A
		) ?: array();

		$skip = array();
		foreach ( $originals as $row ) {
			$publicId = (string) ( $row['public_id'] ?? '' );
			$total    = (int) ( $row['total_minor'] ?? 0 );
			if ( $total <= 0 || ( $creditedMinor[ $publicId ] ?? 0 ) < $total ) {
				continue;
			}
			$skip[] = (int) ( $row['id'] ?? 0 );
			foreach ( $noteIds[ $publicId ] ?? array() as $id ) {
				$skip[] = $id;
			}
		}

		return array_values( array_unique( array_filter( $skip, static fn( int $id ): bool => $id > 0 ) ) );
	}

	/** Called after an invoice or credit note changes state in this request. */
	public static function forget(): void {
		self::$memo    = null;
		self::$amounts = null;
		OpenBalances::forget();
	}
}
