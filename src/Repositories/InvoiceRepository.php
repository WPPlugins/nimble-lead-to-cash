<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\CreditedInvoices;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\PurgeLog;
use RuntimeException;
use Throwable;

final class InvoiceRepository {

	public const STATUSES = array( 'draft', 'finalized', 'sent', 'paid' );

	private const TRANSITIONS = array(
		'draft'     => 'finalized',
		'finalized' => 'sent',
		'sent'      => 'paid',
	);

	public function __construct(
		private readonly Crypto $crypto,
		private readonly EventRepository $events,
		private readonly CompanySettings $companySettings
	) {
	}


	/** @param array<string,mixed> $input @return array<string,mixed> */
	public function create( array $input, int $userId ): array {
		global $wpdb;

		$contactPublicId = sanitize_text_field( (string) ( $input['customer_id'] ?? '' ) );
		$contactId       = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}nimble_ltc_contacts WHERE public_id=%s AND company_id=1 LIMIT 1",
				$contactPublicId
			)
		);
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The customer was not found.' );
		}

		$leadPublicId  = sanitize_text_field( (string) ( $input['lead_id'] ?? '' ) );
		$quotePublicId = sanitize_text_field( (string) ( $input['quote_id'] ?? '' ) );
		/*
		 * En henvendelse kan ikke oprette en faktura. Aldrig.
		 *
		 * Ruten /leads/{id}/invoices er fjernet, og uden den her kunne det
		 * samme gaa ind ad bagdoeren: et henvendelses-id med i kroppen paa en
		 * almindelig oprettelse. Henvendelsen skal vindes og blive til en
		 * kunde foerst, og derefter kommer regningen via kunden eller opgaven.
		 *
		 * Det er ikke en formalitet. En faktura skrevet paa en henvendelse, der
		 * aldrig blev vundet, staar i omsaetningen uden at hoere til nogen
		 * vundet sag - og saa kan hverken rapporten eller kundelisten goere
		 * rede for, hvor pengene kom fra.
		 *
		 * Henvendelsen paa bilagets opgave saettes stadig nedenfor. Den er
		 * afledt af opgaven og kommer ikke udefra.
		 */
		if ( $leadPublicId !== '' ) {
			throw new RuntimeException( 'An invoice cannot be created from an enquiry. Win the enquiry first, then invoice the customer or the job.' );
		}
		$jobPublicId   = sanitize_text_field( (string) ( $input['job_id'] ?? '' ) );
		$leadId        = $this->relatedId( 'leads', $leadPublicId, $contactId, 'The selected enquiry does not belong to this customer.' );
		$quoteId       = $this->relatedId( 'quotes', $quotePublicId, $contactId, 'The selected quote does not belong to this customer.' );
		$jobId         = $this->relatedId( 'jobs', $jobPublicId, $contactId, 'The selected job does not belong to this customer.' );
		$jobNumber     = null;
		$subject       = __( 'Service', 'nimble-lead-to-cash' );

		if ( $jobId !== null ) {
			$job = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT lead_id,quote_id,job_number,details_cipher FROM {$wpdb->prefix}nimble_ltc_jobs WHERE id=%d AND company_id=1 LIMIT 1",
					$jobId
				),
				ARRAY_A
			);
			if ( is_array( $job ) ) {
				$details   = $this->crypto->decryptArray( (string) $job['details_cipher'] );
				$subject   = sanitize_text_field( (string) ( $details['title'] ?? $job['job_number'] ?? __( 'Service', 'nimble-lead-to-cash' ) ) ) ?: __( 'Service', 'nimble-lead-to-cash' );
				$jobNumber = (string) ( $job['job_number'] ?? '' );
				if ( $leadId === null && (int) ( $job['lead_id'] ?? 0 ) > 0 ) {
					$leadId       = (int) $job['lead_id'];
					$leadPublicId = $this->publicIdForInternal( 'leads', $leadId );
				}
				if ( $quoteId === null && (int) ( $job['quote_id'] ?? 0 ) > 0 ) {
					$quoteId       = (int) $job['quote_id'];
					$quotePublicId = $this->publicIdForInternal( 'quotes', $quoteId );
				}
			}
		}

		if ( $jobId === null && $leadId !== null ) {
			$lead = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT details_cipher FROM {$wpdb->prefix}nimble_ltc_leads WHERE id=%d AND company_id=1 LIMIT 1",
					$leadId
				),
				ARRAY_A
			);
			if ( is_array( $lead ) ) {
				$details = $this->crypto->decryptArray( (string) $lead['details_cipher'] );
				$subject = sanitize_text_field( (string) ( $details['subject'] ?? __( 'Service', 'nimble-lead-to-cash' ) ) ) ?: __( 'Service', 'nimble-lead-to-cash' );
			}
		}

		if ( $jobId === null && $leadId === null && $quoteId !== null ) {
			$quote = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT snapshot_cipher FROM {$wpdb->prefix}nimble_ltc_quotes WHERE id=%d AND company_id=1 LIMIT 1",
					$quoteId
				),
				ARRAY_A
			);
			if ( is_array( $quote ) ) {
				$snapshot = $this->crypto->decryptArray( (string) $quote['snapshot_cipher'] );
				$subject  = sanitize_text_field( (string) ( $snapshot['title'] ?? __( 'Service', 'nimble-lead-to-cash' ) ) ) ?: __( 'Service', 'nimble-lead-to-cash' );
			}
		}

		return $this->createDraft(
			$contactId,
			$leadId,
			$leadPublicId !== '' ? $leadPublicId : null,
			$subject,
			$userId,
			$jobId,
			$quoteId,
			$jobPublicId !== '' ? $jobPublicId : null,
			$jobNumber
		);
	}

	/** @return array<string,mixed> */
	public function createFromContact( string $contactPublicId, int $userId ): array {
		global $wpdb;

		$contactId = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}nimble_ltc_contacts WHERE public_id = %s AND company_id = 1 LIMIT 1",
				$contactPublicId
			)
		);

		return $contactId > 0
			? $this->createDraft( $contactId, null, null, __( 'Service', 'nimble-lead-to-cash' ), $userId )
			: array();
	}


	/** @return array<string,mixed> */
	public function createFromJob( string $jobPublicId, int $userId ): array {
		global $wpdb;

		$job = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT j.id, j.public_id, j.contact_id, j.lead_id, j.quote_id, j.job_number, j.details_cipher,
				        l.public_id AS lead_public_id
				 FROM {$wpdb->prefix}nimble_ltc_jobs j
				 LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l
				   ON l.id = j.lead_id AND l.company_id = j.company_id
				 WHERE j.public_id = %s AND j.company_id = 1
				 LIMIT 1",
				$jobPublicId
			),
			ARRAY_A
		);

		if ( ! is_array( $job ) ) {
			return array();
		}

		$details = $this->crypto->decryptArray( (string) $job['details_cipher'] );
		$subject = sanitize_text_field( (string) ( $details['title'] ?? $job['job_number'] ?? __( 'Service', 'nimble-lead-to-cash' ) ) ) ?: __( 'Service', 'nimble-lead-to-cash' );

		return $this->createDraft(
			(int) $job['contact_id'],
			(int) ( $job['lead_id'] ?? 0 ) ?: null,
			$job['lead_public_id'] ? (string) $job['lead_public_id'] : null,
			$subject,
			$userId,
			(int) $job['id'],
			(int) ( $job['quote_id'] ?? 0 ) ?: null,
			(string) $job['public_id'],
			(string) ( $job['job_number'] ?? '' )
		);
	}

	/** @return array{items:list<array<string,mixed>>,total:int,stats:array<string,int>} */
	public function list( ?string $contactPublicId = null, ?string $leadPublicId = null ): array {
		global $wpdb;

		$where  = array( 'i.company_id = %d' );
		$params = array( 1 );
		if ( $contactPublicId !== null && $contactPublicId !== '' ) {
			$where[]  = 'c.public_id = %s';
			$params[] = $contactPublicId;
		}
		if ( $leadPublicId !== null && $leadPublicId !== '' ) {
			$where[]  = 'l.public_id = %s';
			$params[] = $leadPublicId;
		}

		$sql = $this->selectSql() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY i.created_at DESC, i.id DESC';
		// selectSql() and the optional conditions are private fixed SQL
		// fragments; all externally supplied values remain placeholders.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows                      = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		$items                     = array();
		$stats                     = array_fill_keys( self::STATUSES, 0 );
		$stats['open_total_minor'] = 0;

		/*
		 * An invoice cancelled in full by a credit note reads as "paid", because
		 * nothing is outstanding on it - but nobody paid it. Counting it with
		 * the paid invoices puts money in the figures that was never received,
		 * so it is given its own state and its own count.
		 */
		$credited          = array_flip( ( new CreditedInvoices( $this->crypto ) )->ids() );
		$stats['credited'] = 0;

		/*
		 * A credit note carries a status of its own - it is drafted, finalised
		 * and sent like anything else - but it is not an invoice waiting for
		 * money. Counted with the sent invoices it reads as outstanding work
		 * that does not exist: three credit notes made "Sendt" say five when
		 * two invoices were out. It gets its own count for the same reason a
		 * fully credited invoice does, so the tiles still add up to the list.
		 */
		$stats['credit_notes'] = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status        = $this->normalizeStatus( (string) ( $row['status'] ?? 'draft' ) );
			$row['status'] = $status;
			$item             = $this->hydrate( $row, false );
			$isCreditNote     = ! empty( $item['is_credit_note'] );
			$isCredited       = isset( $credited[ (int) ( $row['id'] ?? 0 ) ] ) && ! $isCreditNote;
			$item['credited'] = $isCredited;
			$items[]       = $item;
			if ( $isCredited ) {
				++$stats['credited'];
			} elseif ( $isCreditNote ) {
				++$stats['credit_notes'];
			} elseif ( array_key_exists( $status, $stats ) ) {
				++$stats[ $status ];
			}
			/*
			 * Credit notes are left out: each invoice's outstanding amount
			 * already has its credit taken off, so adding the credit note's
			 * negative total as well would count it twice.
			 */
			if ( ! $isCredited && ! $isCreditNote && in_array( $status, array( 'draft', 'finalized', 'sent' ), true ) ) {
				$stats['open_total_minor'] += (int) ( $status === 'draft' ? ( $row['total_minor'] ?? 0 ) : ( $item['outstanding_minor'] ?? $row['total_minor'] ?? 0 ) );
			}
		}

		return array(
			'items' => $this->withStatusNotes( $items ),
			'total' => count( $items ),
			'stats' => $stats,
		);
	}

	/**
	 * Short lines other plugins want shown under an invoice's status badge.
	 *
	 * "Over forfald" says the deadline passed. It does not say whether anything
	 * has been done about it, and that is what the person reading the list
	 * actually needs to know: a handover to a debt-collection portal, an
	 * outbound phone call, whatever else happens around the invoice. None of
	 * that belongs in Lead to Cash - this plugin must not learn that a
	 * rykkerportal or a telephony plugin exists - so the list carries an open
	 * shelf instead. Anything may put a short, already-formatted line on it,
	 * and Lead to Cash prints it without interpreting it.
	 *
	 * A note is {label, tone, source, at}. Only label is required; tone is one
	 * of muted|warning|danger|success and decides the colour. At most four
	 * notes per invoice survive, because the cell has to stay a cell.
	 *
	 * The filter runs once per invoice, so a consumer with a table of its own
	 * primes its cache on the prime action rather than querying per row. It is
	 * given the invoice's state, not the invoice: see noteContext().
	 *
	 * @param list<array<string,mixed>> $invoices
	 * @return list<array<string,mixed>>
	 */
	private function withStatusNotes( array $invoices ): array {
		if ( $invoices === array() ) {
			return $invoices;
		}
		if ( ! has_filter( 'nimble_ltc_invoice_status_notes' ) ) {
			foreach ( $invoices as $index => $invoice ) {
				$invoices[ $index ]['status_notes'] = array();
			}
			return $invoices;
		}

		$ids = array();
		foreach ( $invoices as $invoice ) {
			$publicId = (string) ( $invoice['public_id'] ?? '' );
			if ( $publicId !== '' ) {
				$ids[] = $publicId;
			}
		}
		do_action( 'nimble_ltc_invoice_status_notes_prime', $ids );

		foreach ( $invoices as $index => $invoice ) {
			$invoices[ $index ]['status_notes'] = self::sanitizeStatusNotes(
				apply_filters( 'nimble_ltc_invoice_status_notes', array(), self::noteContext( $invoice ) )
			);
		}

		return $invoices;
	}

	/**
	 * What a note writer is told about the invoice.
	 *
	 * Handing the whole hydrated invoice to every hooked plugin would pass out
	 * the customer's email and address, every line on the document and the text
	 * of the last reminders sent - all so that someone can decide whether to
	 * print six words. A note is about the state of the invoice, so that is all
	 * this carries, and a plugin that needs more has to ask for it by name.
	 *
	 * @param array<string,mixed> $invoice
	 * @return array<string,mixed>
	 */
	private static function noteContext( array $invoice ): array {
		$context = array();
		foreach ( array(
			'public_id',
			'invoice_number',
			'document_type',
			'is_credit_note',
			'credited',
			'status',
			'currency',
			'total_minor',
			'due_date',
			'invoice_date',
			'contact_public_id',
			'job_id',
			'job_number',
			'sent_at',
			'paid_at',
			'finalized_at',
		) as $key ) {
			if ( array_key_exists( $key, $invoice ) ) {
				$context[ $key ] = $invoice[ $key ];
			}
		}
		return $context;
	}

	/**
	 * @param mixed $notes
	 * @return list<array{label:string,tone:string,source:string,at:string}>
	 */
	private static function sanitizeStatusNotes( $notes ): array {
		$clean = array();
		if ( ! is_array( $notes ) ) {
			return $clean;
		}
		foreach ( $notes as $note ) {
			if ( count( $clean ) >= 4 ) {
				break;
			}
			if ( ! is_array( $note ) ) {
				continue;
			}
			$label = trim( wp_strip_all_tags( (string) ( $note['label'] ?? '' ) ) );
			if ( $label === '' ) {
				continue;
			}
			$tone = (string) ( $note['tone'] ?? 'muted' );
			if ( ! in_array( $tone, array( 'muted', 'warning', 'danger', 'success' ), true ) ) {
				$tone = 'muted';
			}
			$clean[] = array(
				'label'  => mb_substr( $label, 0, 120 ),
				'tone'   => $tone,
				'source' => sanitize_key( (string) ( $note['source'] ?? '' ) ),
				'at'     => sanitize_text_field( (string) ( $note['at'] ?? '' ) ),
			);
		}
		return $clean;
	}

	/** @return array<string,mixed> */
	public function getByPublicId( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT i.*, c.public_id AS contact_public_id, l.public_id AS lead_public_id,
                        j.public_id AS job_public_id, j.job_number AS job_number
                 FROM {$wpdb->prefix}nimble_ltc_invoices i
                 INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c
                    ON c.id = i.contact_id AND c.company_id = i.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l
                    ON l.id = i.lead_id AND l.company_id = i.company_id
                 LEFT JOIN {$wpdb->prefix}nimble_ltc_jobs j
                    ON j.id = i.job_id AND j.company_id = i.company_id
                 WHERE i.public_id = %s AND i.company_id = 1
                 LIMIT 1",
				$publicId
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return array();
		}
		$hydrated = $this->withStatusNotes( array( $this->hydrate( $row, true ) ) );
		return $hydrated[0];
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function update( string $publicId, array $changes, int $userId ): array {
		global $wpdb;

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id = %s AND company_id = 1 LIMIT 1",
				$publicId
			),
			ARRAY_A
		);

		if ( ! is_array( $existing ) ) {
			return array();
		}
		if ( $this->normalizeStatus( (string) $existing['status'] ) !== 'draft' ) {
			throw new RuntimeException( 'Only invoice drafts can be edited.' );
		}

		$snapshot      = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		$customer      = is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array();
		$changedFields = array();

		if ( isset( $changes['customer'] ) && is_array( $changes['customer'] ) ) {
			/*
			 * The snapshot is normalised as a whole rather than field by field,
			 * so editing a street on the invoice also refreshes the composed
			 * address the PDF prints, and vice versa.
			 */
			$incoming = array_intersect_key( $changes['customer'], array_flip( ContactPii::fields() ) );
			/*
			 * The invoice dialog edits one "customer name" field, which for a
			 * company is its company name. Without this, renaming a company on
			 * an invoice was silently discarded: normalize() derives `name`
			 * from `company_name`, so the edit was overwritten by the old value.
			 */
			if ( array_key_exists( 'name', $incoming ) && ! array_key_exists( 'company_name', $incoming )
				&& ( $customer['customer_type'] ?? '' ) === ContactPii::TYPE_COMPANY ) {
				$incoming['company_name'] = $incoming['name'];
			}
			$before  = ContactPii::normalize( $customer );
			$merged  = ContactPii::normalize( array_merge( $customer, $incoming ) );
			foreach ( ContactPii::fields() as $field ) {
				$value = (string) ( $merged[ $field ] ?? '' );
				if ( ( $before[ $field ] ?? '' ) !== $value ) {
					$customer[ $field ] = $value;
					$changedFields[]    = 'customer.' . $field;
				}
			}
		}
		if ( trim( (string) ( $customer['name'] ?? '' ) ) === '' ) {
			throw new RuntimeException( 'The customer name is required.' );
		}
		$snapshot['customer'] = $customer;

		if ( array_key_exists( 'e_invoice', $changes ) ) {
			$beforeEInvoice = is_array( $snapshot['e_invoice'] ?? null ) ? $snapshot['e_invoice'] : array();
			$incomingEInvoice = is_array( $changes['e_invoice'] ) ? $changes['e_invoice'] : array();
			$enabled = ! empty( $incomingEInvoice['enabled'] );
			$ean = preg_replace( '/\D+/', '', (string) ( $incomingEInvoice['ean'] ?? '' ) );
			$attPerson = $enabled ? trim( (string) ( $customer['name'] ?? '' ) ) : '';
			$orderReference = sanitize_text_field( (string) ( $incomingEInvoice['order_reference'] ?? '' ) );
			if ( $enabled && preg_match( '/^\d{13}$/', (string) $ean ) !== 1 ) {
				throw new RuntimeException( 'EAN/GLN must contain exactly 13 digits.' );
			}
			$nextEInvoice = array(
				'enabled'         => $enabled,
				'ean'             => mb_substr( (string) $ean, 0, 13 ),
				'att_person'      => mb_substr( $attPerson, 0, 100 ),
				'order_reference' => mb_substr( $orderReference, 0, 100 ),
			);
			if ( $beforeEInvoice !== $nextEInvoice ) {
				$changedFields[] = 'e_invoice';
			}
			$snapshot['e_invoice'] = $nextEInvoice;
		}

		if ( array_key_exists( 'invoice_date', $changes ) ) {
			$invoiceDate = $this->sanitizeDate( (string) $changes['invoice_date'] );
			if ( $invoiceDate === null ) {
				throw new RuntimeException( 'The invoice date is invalid.' );
			}
			if ( ( $snapshot['invoice_date'] ?? '' ) !== $invoiceDate ) {
				$snapshot['invoice_date'] = $invoiceDate;
				$changedFields[]          = 'invoice_date';
			}
		}

		if ( array_key_exists( 'note', $changes ) ) {
			$note = sanitize_textarea_field( (string) $changes['note'] );
			if ( ( $snapshot['note'] ?? '' ) !== $note ) {
				$snapshot['note'] = $note;
				$changedFields[]  = 'note';
			}
		}

		$lines = $this->normalizeLines( (array) ( $changes['lines'] ?? $snapshot['lines'] ?? array() ) );
		if ( $this->linesFingerprint( (array) ( $snapshot['lines'] ?? array() ) ) !== $this->linesFingerprint( $lines ) ) {
			$changedFields[] = 'lines';
		}
		$snapshot['lines'] = $lines;

		$isCreditNote = (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note';

		[$subtotal, $vat, $total] = $this->calculateTotals( $lines );
		if ( $isCreditNote ) {
			$subtotal *= -1;
			$vat      *= -1;
			$total    *= -1;
		}

		/*
		 * A credit note has no due date. It is immediate - there is nothing to
		 * fall due - and the VAT rules ask a credit note for the same ten
		 * things they ask an invoice for, a due date among none of them. So an
		 * empty field here is the correct answer rather than a missing one,
		 * and anything stored earlier is cleared.
		 */
		$dueDate = array_key_exists( 'due_date', $changes )
			? $this->sanitizeDate( (string) $changes['due_date'] )
			: ( (string) ( $existing['due_date'] ?? '' ) ?: null );
		if ( $isCreditNote ) {
			$dueDate = null;
		} elseif ( array_key_exists( 'due_date', $changes ) && $dueDate === null ) {
			throw new RuntimeException( 'The due date is invalid.' );
		}

		/*
		 * Payment terms drive the due date: anything but 'custom' recalculates
		 * it from the invoice date, so the two can never disagree. 'custom'
		 * means the operator picked a date by hand and it is kept as given.
		 */
		$paymentTerms = CompanySettings::sanitizePaymentTerms(
			array_key_exists( 'payment_terms', $changes )
				? $changes['payment_terms']
				// A draft from before this feature has no terms; treat its due
				// date as hand-set rather than silently moving it.
				: ( $snapshot['payment_terms'] ?? 'custom' ),
			true
		);
		if ( ( $snapshot['payment_terms'] ?? '' ) !== $paymentTerms ) {
			$changedFields[] = 'payment_terms';
		}
		$snapshot['payment_terms'] = $paymentTerms;
		if ( $paymentTerms !== 'custom' && ! $isCreditNote ) {
			$derived = $this->dueDateFor(
				$paymentTerms,
				( (string) ( $snapshot['invoice_date'] ?? '' ) ) ?: current_time( 'Y-m-d', true ),
				(string) ( $dueDate ?? '' )
			);
			if ( $derived !== '' && $derived !== $dueDate ) {
				$dueDate = $derived;
				if ( ! in_array( 'due_date', $changedFields, true ) ) {
					$changedFields[] = 'due_date';
				}
			}
		}
		if ( $dueDate !== ( (string) ( $existing['due_date'] ?? '' ) ?: null ) ) {
			$changedFields[] = 'due_date';
		}

		$jobId = (int) ( $existing['job_id'] ?? 0 ) ?: null;
		if ( array_key_exists( 'job_id', $changes ) ) {
			$jobId = $this->relatedJobId( (string) $changes['job_id'], (int) $existing['contact_id'] );
			if ( $jobId !== ( (int) ( $existing['job_id'] ?? 0 ) ?: null ) ) {
				$changedFields[] = 'job_id';
			}
		}

		$result = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_invoices',
			array(
				'job_id'          => $jobId,
				'due_date'        => $dueDate,
				'subtotal_minor'  => $subtotal,
				'vat_minor'       => $vat,
				'total_minor'     => $total,
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'updated_at'      => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%d', '%s', '%d', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);

		if ( $result === false ) {
			throw new RuntimeException( 'The invoice draft could not be updated.' );
		}

		if ( $changedFields !== array() ) {
			$this->events->add(
				'invoice',
				(int) $existing['id'],
				'invoice_updated',
				array(
					'fields'         => array_values( array_unique( $changedFields ) ),
					'subtotal_minor' => $subtotal,
					'vat_minor'      => $vat,
					'total_minor'    => $total,
				),
				$userId
			);
		}

		return $this->getById( (int) $existing['id'] );
	}



	/**
	 * Reopens a finalised invoice for correction before it has left Lead to Cash.
	 *
	 * The invoice number is deliberately retained. Reopening is refused once the
	 * invoice has been sent, paid, or has reached an accounting system. Unsynced
	 * accounting queue rows with no external id are removed so a stale background
	 * job cannot export the old version after the invoice becomes a draft again.
	 *
	 * @return array<string,mixed>
	 */
	public function reopenForEditing( string $publicId, int $userId ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( $status !== 'finalized' ) {
			throw new RuntimeException( 'Only a finalised, unsent invoice can be reopened.' );
		}
		if ( trim( (string) ( $existing['sent_at'] ?? '' ) ) !== '' ) {
			throw new RuntimeException( 'The invoice has already been sent and cannot be reopened.' );
		}

		$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			throw new RuntimeException( 'Credit notes cannot be reopened.' );
		}

		$exportsTable = $wpdb->prefix . 'nimble_ltc_accounting_exports';
		if ( $this->tableExists( $exportsTable ) ) {
			$exports = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id,status,external_id FROM %i WHERE company_id = 1 AND invoice_id = %d',
					$exportsTable,
					(int) $existing['id']
				),
				ARRAY_A
			);
			foreach ( is_array( $exports ) ? $exports : array() as $export ) {
				$externalId = trim( (string) ( $export['external_id'] ?? '' ) );
				$exportStatus = sanitize_key( (string) ( $export['status'] ?? '' ) );
				if ( $externalId !== '' || in_array( $exportStatus, array( 'syncing', 'synced' ), true ) ) {
					throw new RuntimeException( 'The invoice has already been transferred to accounting and cannot be reopened.' );
				}
			}
			// Pending/failed rows with no external id are only local queue state.
			// Remove them before reopening so they cannot export stale data later.
			$cleared = $wpdb->delete(
				$exportsTable,
				array( 'invoice_id' => (int) $existing['id'], 'company_id' => 1 ),
				array( '%d', '%d' )
			);
			if ( $cleared === false ) {
				throw new RuntimeException( 'The invoice could not be reopened.' );
			}
		}

		$now = current_time( 'mysql', true );
		$updated = $wpdb->update(
			$table,
			array(
				'status'     => 'draft',
				'booked_at'  => null,
				'updated_at' => $now,
			),
			array(
				'id'         => (int) $existing['id'],
				'company_id' => 1,
				'status'     => (string) $existing['status'],
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%d', '%s' )
		);
		if ( $updated !== 1 ) {
			throw new RuntimeException( 'The invoice could not be reopened.' );
		}

		$this->events->add(
			'invoice',
			(int) $existing['id'],
			'invoice_reopened',
			array(
				'invoice_number' => (string) ( $existing['invoice_number'] ?? '' ),
				'reason'         => 'correction_before_delivery',
			),
			$userId
		);

		return $this->getById( (int) $existing['id'] );
	}

	/**
	 * Updates only the electronic-delivery metadata on an invoice.
	 *
	 * This is intentionally separate from update(): EAN/GLN, buyer order
	 * reference and the invoice customer name used as customer reference are delivery metadata, not
	 * accounting content. They may therefore be added after an invoice has been
	 * finalised or sent without reopening or changing the booked invoice.
	 *
	 * @param array<string,mixed> $metadata
	 * @return array<string,mixed>
	 */
	/**
	 * Correct the address a finalised invoice is delivered to.
	 *
	 * An invoice carries its own copy of the customer, taken when it was
	 * created, and that copy is frozen on purpose: the amounts, the lines and
	 * the recipient block on the PDF must say what was agreed, not what the
	 * customer card happens to say today.
	 *
	 * A wrong email address is not that. It is not booked content; it is where
	 * the document is sent. Freezing it meant an invoice typed with a mistyped
	 * address could never reach the customer at all - and correcting the
	 * customer card did not help, because the invoice reads its own copy. The
	 * only way out was to retype the address by hand in the send dialog, every
	 * single time, and hope whoever sent it noticed.
	 *
	 * So this changes the address and nothing else. Name, addresses, VAT
	 * number, lines and totals are untouched, and the change is written to the
	 * invoice's own history, so it can be seen afterwards who redirected it and
	 * from what.
	 */
	public function updateRecipientEmail( string $publicId, string $email, int $userId ): array {
		global $wpdb;

		$table    = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1', $table, $publicId ),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( ! in_array( $status, array( 'finalized', 'sent', 'paid' ), true ) ) {
			throw new RuntimeException( 'A draft invoice is edited through its own form.' );
		}

		$next = sanitize_email( $email );
		if ( $next === '' || ! is_email( $next ) ) {
			throw new RuntimeException( 'The recipient email address is invalid.' );
		}

		$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		$customer = is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array();
		$before   = (string) ( $customer['email'] ?? '' );
		if ( $before === $next ) {
			return $this->getByPublicId( $publicId );
		}

		$customer['email']    = $next;
		$snapshot['customer'] = $customer;

		$result = $wpdb->update(
			$table,
			array(
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'updated_at'      => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( $result === false ) {
			throw new RuntimeException( 'The recipient email address could not be updated.' );
		}

		$this->events->add(
			'invoice',
			(int) $existing['id'],
			'invoice_recipient_email_updated',
			array(
				'from' => $before,
				'to'   => $next,
			),
			$userId
		);

		return $this->getByPublicId( $publicId );
	}

	/**
	 * Link a finalised invoice to a job, or clear the link.
	 *
	 * Which job an invoice belongs to is bookkeeping about the invoice, not
	 * something the invoice says: the amount, the lines and the snapshot are
	 * untouched here. Without this, an invoice that was raised from the
	 * customer rather than from the job could never be attached afterwards,
	 * and the job kept showing no economy for work that had been paid for -
	 * a hole in the figures that nothing in the app could close.
	 *
	 * The job must belong to the same customer as the invoice. That is the
	 * one rule worth keeping: a link across customers would move money to a
	 * job that never earned it.
	 */
	public function updateLinkedJob( string $publicId, string $jobPublicId, int $userId ): array {
		global $wpdb;

		$table    = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1', $table, $publicId ),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( ! in_array( $status, array( 'finalized', 'sent', 'paid' ), true ) ) {
			throw new RuntimeException( 'A draft invoice is edited through its own form.' );
		}

		$jobPublicId = sanitize_text_field( $jobPublicId );
		$next        = $jobPublicId === ''
			? null
			: $this->relatedJobId( $jobPublicId, (int) $existing['contact_id'] );
		$before      = (int) ( $existing['job_id'] ?? 0 ) ?: null;
		if ( $before === $next ) {
			return $this->getByPublicId( $publicId );
		}

		$result = $wpdb->update(
			$table,
			array(
				'job_id'     => $next,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		if ( $result === false ) {
			throw new RuntimeException( 'The job link could not be updated.' );
		}

		/* The log holds the public ids, not the row ids: a reader of the audit
		   trail can look the job up, and the entry survives a restore. */
		$this->events->add(
			'invoice',
			(int) $existing['id'],
			'invoice_job_linked',
			array(
				'from' => $this->jobPublicIdById( $before ),
				'to'   => $next === null ? '' : $jobPublicId,
			),
			$userId
		);

		return $this->getByPublicId( $publicId );
	}

	private function jobPublicIdById( ?int $jobId ): string {
		if ( $jobId === null || $jobId < 1 ) {
			return '';
		}
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT public_id FROM {$wpdb->prefix}nimble_ltc_jobs WHERE id = %d AND company_id = 1 LIMIT 1",
				$jobId
			)
		);
	}

	public function updateElectronicDeliveryMetadata( string $publicId, array $metadata, int $userId ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( ! in_array( $status, array( 'finalized', 'sent' ), true ) ) {
			throw new RuntimeException( 'Electronic delivery details can only be updated on finalised or sent invoices.' );
		}

		$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			throw new RuntimeException( 'Electronic delivery of credit notes is not available yet.' );
		}

		$enabled = ! empty( $metadata['enabled'] );
		$ean = preg_replace( '/\D+/', '', (string) ( $metadata['ean'] ?? '' ) ) ?: '';
		$orderReference = sanitize_text_field( (string) ( $metadata['order_reference'] ?? '' ) );
		if ( $enabled && preg_match( '/^\d{13}$/', $ean ) !== 1 ) {
			throw new RuntimeException( 'EAN/GLN must contain exactly 13 digits.' );
		}

		$customer = is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array();
		$customerReference = trim( (string) ( $customer['name'] ?? '' ) );
		if ( $enabled && $customerReference === '' ) {
			throw new RuntimeException( 'The customer name is required.' );
		}

		$next = array(
			'enabled'         => $enabled,
			'ean'             => mb_substr( $ean, 0, 13 ),
			'att_person'      => $enabled ? mb_substr( $customerReference, 0, 100 ) : '',
			'order_reference' => mb_substr( $orderReference, 0, 100 ),
		);
		$before = is_array( $snapshot['e_invoice'] ?? null ) ? $snapshot['e_invoice'] : array();
		$snapshot['e_invoice'] = $next;

		$result = $wpdb->update(
			$table,
			array(
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'updated_at'      => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $existing['id'] ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		if ( $result === false ) {
			throw new RuntimeException( 'The E-invoice delivery details could not be updated.' );
		}

		if ( $before !== $next ) {
			$this->events->add(
				'invoice',
				(int) $existing['id'],
				'invoice_einvoice_metadata_updated',
				array(
					'ean'                => $next['ean'],
					'customer_reference' => $next['att_person'],
					'order_reference'    => $next['order_reference'],
				),
				$userId
			);
		}

		return $this->getById( (int) $existing['id'] );
	}

	/** @return array<string,mixed> */
	public function recordElectronicDelivery( string $publicId, int $userId ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( ! in_array( $status, array( 'finalized', 'sent' ), true ) ) {
			throw new RuntimeException( 'Only finalised or previously sent invoices can be sent as E-invoices.' );
		}
		$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		$eInvoice = is_array( $snapshot['e_invoice'] ?? null ) ? $snapshot['e_invoice'] : array();
		$now = current_time( 'mysql', true );
		$eventType = $status === 'sent' ? 'invoice_einvoice_resent' : 'invoice_einvoice_sent';
		$payload = array(
			'ean'                => (string) ( $eInvoice['ean'] ?? '' ),
			'customer_reference' => (string) ( $eInvoice['att_person'] ?? ( $snapshot['customer']['name'] ?? '' ) ),
			'order_reference'    => (string) ( $eInvoice['order_reference'] ?? '' ),
			'provider'           => 'dinero',
			'invoice_number'     => (string) ( $existing['invoice_number'] ?? '' ),
		);

		if ( $status === 'finalized' ) {
			$updated = $wpdb->update(
				$table,
				array(
					'status'     => 'sent',
					'sent_at'    => $now,
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing['id'] ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( $updated === false ) {
				throw new RuntimeException( 'The E-invoice was sent, but its status could not be updated.' );
			}
			$this->events->add(
				'invoice',
				(int) $existing['id'],
				'invoice_status_changed',
				array(
					'from'            => 'finalized',
					'to'              => 'sent',
					'delivery_method' => 'e_invoice',
					'ean'             => $payload['ean'],
					'invoice_number'  => $payload['invoice_number'],
				),
				$userId
			);
		}

		$this->events->add( 'invoice', (int) $existing['id'], $eventType, $payload, $userId );
		return $this->getById( (int) $existing['id'] );
	}

	/** @return array<string,mixed> */
	public function transition( string $publicId, string $targetStatus, int $userId, array $payment = array() ): array {
		global $wpdb;

		$targetStatus = $this->normalizeStatus( sanitize_key( $targetStatus ) );
		if ( ! in_array( $targetStatus, self::STATUSES, true ) ) {
			throw new RuntimeException( 'The selected invoice status is invalid.' );
		}

		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		// Do not allow a stale database transaction to make the browser wait for
		// the server's default 50-second InnoDB lock timeout. This connection is
		// request-scoped, so the setting is discarded when WordPress finishes.
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 3' );

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$currentRaw    = (string) ( $existing['status'] ?? 'draft' );
		$currentStatus = $this->normalizeStatus( $currentRaw );
		if ( $currentStatus === $targetStatus ) {
			return $this->getById( (int) $existing['id'] );
		}

		$expectedTarget = self::TRANSITIONS[ $currentStatus ] ?? null;
		if ( $expectedTarget !== $targetStatus ) {
			throw new RuntimeException( 'The invoice must follow the draft, finalised, sent and paid sequence.' );
		}

		$now          = current_time( 'mysql', true );
		$baseUpdate   = array(
			'status'     => $targetStatus,
			'updated_at' => $now,
		);
		$baseFormats  = array( '%s', '%s' );
		$eventPayload = array(
			'from' => $currentStatus,
			'to'   => $targetStatus,
		);

		if ( $targetStatus === 'finalized' ) {
			$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
			$this->validateForFinalization( $existing, $snapshot );
			$missingCompany = $this->companySettings->missingForInvoice();
			if ( $missingCompany !== array() ) {
				throw new RuntimeException(
					esc_html(
						sprintf(
							// translators: %s is a comma-separated list of required company settings that are still missing.
							__( 'Company settings are incomplete. Complete the following before finalising the invoice: %s.', 'nimble-lead-to-cash' ),
							implode( ', ', array_map( 'sanitize_text_field', $missingCompany ) )
						)
					)
				);
			}
			$snapshot['issuer'] = $this->companySettings->invoiceSnapshot();

			$updated        = false;
			$existingNumber = trim( (string) ( $existing['invoice_number'] ?? '' ) );
			$maxAttempts    = $existingNumber !== '' ? 1 : 4;
			for ( $attempt = 0; $attempt < $maxAttempts; ++$attempt ) {
				// A finalised invoice that was explicitly reopened before any
				// delivery keeps its reserved LTC number. This avoids creating a
				// second number merely because payment terms/EAN metadata needed
				// correction before the invoice left Lead to Cash.
				$invoiceNumber = $existingNumber !== ''
					? $existingNumber
					: ( ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' )
						? $this->nextCreditNoteNumber()
						: $this->nextInvoiceNumber() );
				$update        = array_merge(
					$baseUpdate,
					array(
						'invoice_number'  => $invoiceNumber,
						'booked_at'       => $now,
						'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
					)
				);
				$formats       = array_merge( $baseFormats, array( '%s', '%s', '%s' ) );
				$updated       = $wpdb->update(
					$table,
					$update,
					array(
						'id'         => (int) $existing['id'],
						'company_id' => 1,
						'status'     => $currentRaw,
					),
					$formats,
					array( '%d', '%d', '%s' )
				);

				if ( $updated === 1 ) {
					$eventPayload['invoice_number'] = $invoiceNumber;
					break;
				}

				if ( $updated === 0 ) {
					$latest = $wpdb->get_row(
						$wpdb->prepare( 'SELECT id,status FROM %i WHERE public_id=%s AND company_id=1 LIMIT 1', $table, $publicId ),
						ARRAY_A
					);
					if ( is_array( $latest ) && $this->normalizeStatus( (string) $latest['status'] ) === $targetStatus ) {
						return $this->getById( (int) $latest['id'] );
					}
					throw new RuntimeException( 'The invoice changed while it was being finalised. Reload it and try again.' );
				}

				$lastError = strtolower( (string) $wpdb->last_error );
				if ( ! str_contains( $lastError, 'duplicate' ) ) {
					throw new RuntimeException( 'The invoice status could not be updated.' );
				}
			}

			if ( $updated !== 1 ) {
				throw new RuntimeException( 'The invoice number could not be reserved. Try again.' );
			}
		} else {
			$update  = $baseUpdate;
			$formats = $baseFormats;
			if ( $targetStatus === 'sent' ) {
				if ( trim( (string) ( $existing['invoice_number'] ?? '' ) ) === '' ) {
					throw new RuntimeException( 'The invoice is missing an invoice number.' );
				}
				$update['sent_at'] = $now;
				$formats[]         = '%s';
			} elseif ( $targetStatus === 'paid' ) {
				$update['paid_at'] = $now;
				$formats[]         = '%s';
			}

			$updated = $wpdb->update(
				$table,
				$update,
				array(
					'id'         => (int) $existing['id'],
					'company_id' => 1,
					'status'     => $currentRaw,
				),
				$formats,
				array( '%d', '%d', '%s' )
			);
			if ( $updated === 0 ) {
				$latest = $wpdb->get_row(
					$wpdb->prepare( 'SELECT id,status FROM %i WHERE public_id=%s AND company_id=1 LIMIT 1', $table, $publicId ),
					ARRAY_A
				);
				if ( is_array( $latest ) && $this->normalizeStatus( (string) $latest['status'] ) === $targetStatus ) {
					return $this->getById( (int) $latest['id'] );
				}
			}
			if ( $updated !== 1 ) {
				throw new RuntimeException( 'The invoice status could not be updated.' );
			}
		}

		// Secondary writes happen after the atomic status change. They no longer
		// keep the invoice row locked while encryption and audit work is running.
		if ( $targetStatus === 'finalized' ) {
			$customerUpdated = $wpdb->update(
				$wpdb->prefix . 'nimble_ltc_contacts',
				array(
					'status'     => 'customer',
					'updated_at' => $now,
				),
				array(
					'id'         => (int) $existing['contact_id'],
					'company_id' => 1,
				),
				array( '%s', '%s' ),
				array( '%d', '%d' )
			);
			if ( $customerUpdated === false ) {
				throw new RuntimeException( 'The contact could not be activated as a customer.' );
			}
		}

		$this->events->add( 'invoice', (int) $existing['id'], 'invoice_status_changed', $eventPayload, $userId );
		if ( (int) ( $existing['lead_id'] ?? 0 ) > 0 ) {
			$this->events->add(
				'lead',
				(int) $existing['lead_id'],
				'invoice_status_changed',
				array(
					'invoice_public_id' => $publicId,
					'invoice_number'    => $eventPayload['invoice_number'] ?? (string) ( $existing['invoice_number'] ?? '' ),
					'from'              => $currentStatus,
					'to'                => $targetStatus,
				),
				$userId
			);
		}

		/*
		 * A credit note becoming issued is what makes an invoice credited, and
		 * the answer is memoised for the request. Without this, code that
		 * issues a credit note and then re-reads the invoices in the same
		 * request is told the invoice is still ordinary. Only a credit note can
		 * change the set, so an ordinary invoice's transitions do not pay for a
		 * reload - and there are two of those for every invoice the accounting
		 * sync marks paid.
		 */
		\NimblePlugins\LeadToCash\Services\OpenBalances::forget();
		$result = $this->getById( (int) $existing['id'] );
		if ( ! empty( $result['is_credit_note'] ) ) {
			CreditedInvoices::forget();
			if ( $targetStatus === 'finalized' ) {
				$this->closeIfSettledByCredit( (string) ( $result['original_invoice_public_id'] ?? '' ), $userId );
			}
		}
		if ( $targetStatus === 'paid' && empty( $result['is_credit_note'] ) ) {
			/*
			 * After part payments only the rest was paid now. Recording the
			 * full total again would count the earlier payments twice.
			 */
			$remaining = max( 0, (int) ( $result['total_minor'] ?? 0 ) - $this->paidSoFar( (int) $existing['id'], true ) - $this->creditedSoFar( $publicId ) );
			$payment = array_merge(
				array(
					'method' => 'unknown',
					'source' => $userId > 0 ? 'manual' : 'system',
					'gross_minor' => $remaining,
					'currency' => (string) ( $result['currency'] ?? 'EUR' ),
					'paid_at' => (string) ( $payment['paid_at'] ?? $result['paid_at'] ?? $now ),
				),
				$payment
			);
			try {
				// Nothing left to pay (settled by part payments and a credit
				// note): no payment row of zero for anyone to book.
				if ( (int) ( $payment['gross_minor'] ?? 0 ) > 0 ) {
					( new PaymentRepository() )->recordForInvoice( $publicId, $payment );
				}
			} catch ( \Throwable ) {
				// Payment metadata is analytical enrichment. Never roll back a valid
				// invoice state transition because an auxiliary write failed.
			}
		}
		return $result;
	}

	/**
	 * A credit note issued on a part-paid invoice can leave nothing owed: 5.000
	 * invoiced, 4.000 paid, 1.000 credited. The invoice is then finished and is
	 * marked paid, with no further payment recorded. An invoice nobody paid
	 * anything on stays as it was - fully credited is its own state, and it was
	 * never paid.
	 */
	private function closeIfSettledByCredit( string $invoicePublicId, int $userId ): void {
		if ( $invoicePublicId === '' ) {
			return;
		}
		try {
			$invoice = $this->getByPublicId( $invoicePublicId );
			if ( ! in_array( (string) ( $invoice['status'] ?? '' ), array( 'finalized', 'sent' ), true )
				|| (int) ( $invoice['paid_minor'] ?? 0 ) < 1
				|| empty( $invoice['partly_credited'] )
				|| (int) ( $invoice['outstanding_minor'] ?? 1 ) > 0 ) {
				return;
			}
			if ( (string) $invoice['status'] === 'finalized' ) {
				$this->transition( $invoicePublicId, 'sent', $userId );
			}
			$this->transition( $invoicePublicId, 'paid', $userId );
		} catch ( \Throwable ) {
			// The credit note is issued either way; the invoice can be marked
			// paid by hand.
		}
	}

	/**
	 * A part payment: the customer paid some of the invoice.
	 *
	 * The invoice stays open (a finalised invoice is moved to sent, since it
	 * has evidently reached the customer) and shows what is still owed. A
	 * payment that covers the rest completes the invoice through the ordinary
	 * paid transition, so everything that listens to "paid" still hears it.
	 *
	 * @param array<string,mixed> $payment method, fee_minor, gross_minor, paid_at
	 * @return array<string,mixed> The invoice after the payment.
	 */
	public function registerPartialPayment( string $publicId, array $payment, int $userId ): array {
		$invoice = $this->getByPublicId( $publicId );
		if ( $invoice === array() ) {
			return array();
		}
		if ( ! empty( $invoice['is_credit_note'] ) ) {
			throw new RuntimeException( 'A credit note cannot receive a payment.' );
		}
		$status = (string) ( $invoice['status'] ?? '' );
		if ( ! in_array( $status, array( 'finalized', 'sent' ), true ) ) {
			throw new RuntimeException( 'Only a finalised or sent invoice can receive a payment.' );
		}
		$outstanding = (int) ( $invoice['outstanding_minor'] ?? $invoice['total_minor'] ?? 0 );
		$amount      = (int) ( $payment['gross_minor'] ?? 0 );
		if ( $amount < 1 ) {
			throw new RuntimeException( 'Enter the amount that was paid.' );
		}
		if ( $amount > $outstanding ) {
			throw new RuntimeException( 'The amount is larger than what is still owed on the invoice.' );
		}
		if ( $status === 'finalized' ) {
			$this->transition( $publicId, 'sent', $userId );
		}
		if ( $amount === $outstanding ) {
			// The rest: the invoice is paid, with this as its last payment.
			return $this->transition( $publicId, 'paid', $userId, $payment + array( 'gross_minor' => $amount ) );
		}
		$recorded = ( new PaymentRepository() )->recordForInvoice(
			$publicId,
			array(
				'method'          => (string) ( $payment['method'] ?? 'unknown' ),
				'source'          => $userId > 0 ? 'manual' : 'system',
				'gross_minor'     => $amount,
				'fee_minor'       => $payment['fee_minor'] ?? null,
				'paid_at'         => (string) ( $payment['paid_at'] ?? current_time( 'mysql', true ) ),
				'idempotency_key' => 'invoice-part|' . $publicId . '|' . wp_generate_uuid4(),
			)
		);
		global $wpdb;
		$invoiceId = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id=%s AND company_id=1 LIMIT 1", $publicId ) );
		$this->events->add(
			'invoice',
			$invoiceId,
			'invoice_partial_payment',
			array(
				'amount_minor'      => $amount,
				'outstanding_minor' => $outstanding - $amount,
				'method'            => (string) ( $recorded['method'] ?? '' ),
				'payment_public_id' => (string) ( $recorded['public_id'] ?? '' ),
			),
			$userId
		);
		$this->paidSums = null;
		return $this->getByPublicId( $publicId );
	}

	/** @return array<string,mixed> */
	public function recordEmailDelivery( string $publicId, string $recipient, string $subject, int $userId, string $sender = '' ): array {
		global $wpdb;

		$table    = $wpdb->prefix . 'nimble_ltc_invoices';
		$existing = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$table,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? 'draft' ) );
		if ( ! in_array( $status, array( 'finalized', 'sent', 'paid' ), true ) ) {
			throw new RuntimeException( 'Only finalised invoices can be sent.' );
		}

		$now       = current_time( 'mysql', true );
		$eventType = 'invoice_email_resent';
		$payload   = array(
			'recipient'      => sanitize_email( $recipient ),
			'subject'        => sanitize_text_field( $subject ),
			'invoice_number' => (string) ( $existing['invoice_number'] ?? '' ),
			'sender'         => sanitize_email( $sender ),
		);

		if ( $status === 'finalized' ) {
			$updated = $wpdb->update(
				$table,
				array(
					'status'     => 'sent',
					'sent_at'    => $now,
					'updated_at' => $now,
				),
				array( 'id' => (int) $existing['id'] ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( $updated === false ) {
				throw new RuntimeException( 'The invoice was sent, but its status could not be updated.' );
			}
			$eventType = 'invoice_email_sent';
			$this->events->add(
				'invoice',
				(int) $existing['id'],
				'invoice_status_changed',
				array(
					'from'            => 'finalized',
					'to'              => 'sent',
					'delivery_method' => 'email',
					'recipient'       => $payload['recipient'],
					'invoice_number'  => $payload['invoice_number'],
				),
				$userId
			);
			if ( (int) ( $existing['lead_id'] ?? 0 ) > 0 ) {
				$this->events->add(
					'lead',
					(int) $existing['lead_id'],
					'invoice_status_changed',
					array(
						'invoice_public_id' => $publicId,
						'invoice_number'    => $payload['invoice_number'],
						'from'              => 'finalized',
						'to'                => 'sent',
						'delivery_method'   => 'email',
						'recipient'         => $payload['recipient'],
					),
					$userId
				);
			}
		}

		$this->events->add( 'invoice', (int) $existing['id'], $eventType, $payload, $userId );
		return $this->getById( (int) $existing['id'] );
	}


	/**
	 * Sent, unpaid invoices that are already past their due date and have not
	 * received a payment reminder yet. Credit notes are excluded after decrypting
	 * the snapshot because document_type intentionally is not stored as plaintext.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function paymentReminderCandidates( int $limit = 100 ): array {
		global $wpdb;
		$today       = current_time( 'Y-m-d' );
		$wanted      = max( 1, min( 500, $limit ) );
		$batchSize   = 200;
		$offset      = 0;
		$maxScanned  = 5000;
		$result      = array();

		// Reminder state and document_type live in the encrypted snapshot, so they
		// cannot safely be filtered in SQL. Page through overdue sent invoices
		// instead of taking only the first N rows; otherwise a large set of already
		// reminded invoices could permanently starve newer candidates.
		while ( count( $result ) < $wanted && $offset < $maxScanned ) {
			$sql = $this->selectSql() . " WHERE i.company_id=1 AND i.status='sent' AND i.due_date IS NOT NULL AND i.due_date < %s ORDER BY i.due_date ASC, i.id ASC LIMIT %d OFFSET %d";
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $today, $batchSize, $offset ), ARRAY_A );
			$rows = is_array( $rows ) ? $rows : array();
			if ( $rows === array() ) {
				break;
			}
			$offset += count( $rows );

			foreach ( $rows as $row ) {
				$invoice = $this->hydrate( $row, false );
				if ( ! empty( $invoice['is_credit_note'] ) ) {
					continue;
				}
				/*
				 * Cancelled in full by a credit note. It stays 'sent' with a due
				 * date in the past, so without this it would be chased forever -
				 * a dunning letter for an invoice the same system reports as
				 * credited and leaves out of every total.
				 */
				if ( ! empty( $invoice['credited'] ) ) {
					continue;
				}
				$reminder = is_array( $invoice['payment_reminder'] ?? null ) ? $invoice['payment_reminder'] : array();
				if ( trim( (string) ( $reminder['last_sent_at'] ?? '' ) ) !== '' ) {
					continue;
				}
				$result[] = $invoice;
				if ( count( $result ) >= $wanted ) {
					break;
				}
			}

			if ( count( $rows ) < $batchSize ) {
				break;
			}
		}

		return $result;
	}

	/** @return array<string,mixed> */
	public function recordPaymentReminder( string $publicId, string $recipient, string $subject, string $message, string $sender, bool $automatic, int $userId ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE public_id=%s AND company_id=1 LIMIT 1', $table, $publicId ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array();
		}
		if ( $this->normalizeStatus( (string) ( $row['status'] ?? '' ) ) !== 'sent' ) {
			throw new RuntimeException( 'Only sent, unpaid invoices can receive a payment reminder.' );
		}
		$snapshot = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			throw new RuntimeException( 'Credit notes cannot receive payment reminders.' );
		}
		$now = current_time( 'mysql', true );
		$existing = is_array( $snapshot['payment_reminder'] ?? null ) ? $snapshot['payment_reminder'] : array();
		$count = max( 0, (int) ( $existing['count'] ?? 0 ) ) + 1;
		$history = is_array( $existing['history'] ?? null ) ? array_values( $existing['history'] ) : array();
		$history[] = array(
			'sent_at'   => $now,
			'recipient' => sanitize_email( $recipient ),
			'sender'    => sanitize_email( $sender ),
			'subject'   => sanitize_text_field( $subject ),
			'message'   => sanitize_textarea_field( $message ),
			'automatic' => $automatic,
		);
		// Keep a bounded audit trail in the encrypted snapshot.
		if ( count( $history ) > 25 ) {
			$history = array_slice( $history, -25 );
		}
		$snapshot['payment_reminder'] = array(
			'count'         => $count,
			'first_sent_at' => (string) ( $existing['first_sent_at'] ?? '' ) !== '' ? (string) $existing['first_sent_at'] : $now,
			'last_sent_at'  => $now,
			'recipient'     => sanitize_email( $recipient ),
			'sender'        => sanitize_email( $sender ),
			'subject'       => sanitize_text_field( $subject ),
			'message'       => sanitize_textarea_field( $message ),
			'automatic'     => $automatic,
			'history'       => $history,
		);
		$updated = $wpdb->update(
			$table,
			array( 'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ), 'updated_at' => $now ),
			array( 'id' => (int) $row['id'], 'company_id' => 1 ),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
		if ( $updated === false ) {
			throw new RuntimeException( 'The payment reminder was sent, but its delivery could not be recorded.' );
		}
		$this->events->add(
			'invoice',
			(int) $row['id'],
			'payment_reminder_sent',
			array(
				'recipient'      => sanitize_email( $recipient ),
				'sender'         => sanitize_email( $sender ),
				'subject'        => sanitize_text_field( $subject ),
				'message'        => sanitize_textarea_field( $message ),
				'automatic'      => $automatic,
				'count'          => $count,
				'invoice_number' => (string) ( $row['invoice_number'] ?? '' ),
			),
			$userId
		);
		return $this->getById( (int) $row['id'] );
	}

	/** @return array<string,mixed> */
	public function createCreditNote( string $publicId, int $userId ): array {
		global $wpdb;

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id = %s AND company_id = 1 LIMIT 1",
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$status = $this->normalizeStatus( (string) ( $existing['status'] ?? '' ) );
		if ( ! in_array( $status, array( 'sent', 'paid' ), true ) ) {
			throw new RuntimeException( 'Only sent invoices can be credited.' );
		}

		$sourceSnapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		if ( (string) ( $sourceSnapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			throw new RuntimeException( 'A credit note cannot be credited again.' );
		}

		$today = current_time( 'Y-m-d', true );
		$snapshot = $sourceSnapshot;
		$snapshot['document_type'] = 'credit_note';
		$snapshot['original_invoice_public_id'] = $publicId;
		$snapshot['original_invoice_number'] = (string) ( $existing['invoice_number'] ?? '' );
		$snapshot['invoice_date'] = $today;
		$snapshot['payment_terms'] = 'cash';
		$snapshot['note'] = sanitize_textarea_field( (string) ( $sourceSnapshot['note'] ?? '' ) );
		$snapshot['lines'] = $this->normalizeLines( (array) ( $sourceSnapshot['lines'] ?? array() ) );
		unset( $snapshot['issuer'], $snapshot['draft_seed_fingerprint'] );
		$snapshot['draft_seed_fingerprint'] = $this->draftFingerprint( $snapshot, $today );

		return $this->insertDraft(
			(int) $existing['contact_id'],
			(int) ( $existing['lead_id'] ?? 0 ) ?: null,
			(int) ( $existing['job_id'] ?? 0 ) ?: null,
			(int) ( $existing['quote_id'] ?? 0 ) ?: null,
			$snapshot,
			null,
			$userId,
			'credit_note_created',
			$publicId
		);
	}

	/** @return array<string,mixed> */
	public function duplicate( string $publicId, int $userId ): array {
		global $wpdb;

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id = %s AND company_id = 1 LIMIT 1",
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return array();
		}

		$snapshot                 = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		$today                    = current_time( 'Y-m-d', true );
		$storedTerms              = $snapshot['payment_terms'] ?? null;
		$terms                    = ( $storedTerms === null || $storedTerms === 'custom' )
			? $this->defaultPaymentTerms()
			: CompanySettings::sanitizePaymentTerms( $storedTerms );
		$dueDate                  = $this->dueDateFor( $terms, $today, $today );
		$snapshot['payment_terms'] = $terms;
		$snapshot['invoice_date']  = $today;
		$snapshot['note']          = sanitize_textarea_field( (string) ( $snapshot['note'] ?? '' ) );
		$snapshot['lines']         = $this->normalizeLines( (array) ( $snapshot['lines'] ?? array() ) );
		unset( $snapshot['draft_seed_fingerprint'] );
		$snapshot['draft_seed_fingerprint'] = $this->draftFingerprint( $snapshot, $dueDate );

		return $this->insertDraft(
			(int) $existing['contact_id'],
			(int) ( $existing['lead_id'] ?? 0 ) ?: null,
			(int) ( $existing['job_id'] ?? 0 ) ?: null,
			(int) ( $existing['quote_id'] ?? 0 ) ?: null,
			$snapshot,
			$dueDate,
			$userId,
			'invoice_duplicated',
			$publicId
		);
	}

	public function discardPristineDraft( string $publicId, int $userId ): bool {
		global $wpdb;

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id = %s AND company_id = 1 LIMIT 1",
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $existing ) ) {
			return false;
		}

		$snapshot = $this->crypto->decryptArray( (string) $existing['snapshot_cipher'] );
		if ( ! $this->isPristine( $existing, $snapshot ) ) {
			throw new RuntimeException( 'Only an untouched invoice draft can be removed automatically.' );
		}

		$wpdb->query( 'START TRANSACTION' );
		try {
			$wpdb->delete(
				$wpdb->prefix . 'nimble_ltc_events',
				array(
					'entity_type' => 'invoice',
					'entity_id'   => (int) $existing['id'],
				),
				array( '%s', '%d' )
			);
			$deleted = $wpdb->delete(
				$wpdb->prefix . 'nimble_ltc_invoices',
				array(
					'id'         => (int) $existing['id'],
					'company_id' => 1,
				),
				array( '%d', '%d' )
			);
			if ( $deleted !== 1 ) {
				throw new RuntimeException( 'The invoice draft could not be removed.' );
			}

			if ( (int) ( $existing['lead_id'] ?? 0 ) > 0 ) {
				$this->events->add(
					'lead',
					(int) $existing['lead_id'],
					'invoice_draft_discarded',
					array(
						'invoice_public_id' => $publicId,
					),
					$userId
				);
			}
			$wpdb->query( 'COMMIT' );
			return true;
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' );
			throw $exception;
		}
	}

	/** @return array<string,mixed> */
	private function createDraft(
		int $contactId,
		?int $leadId,
		?string $leadPublicId,
		string $subject,
		int $userId,
		?int $jobId = null,
		?int $quoteId = null,
		?string $jobPublicId = null,
		?string $jobNumber = null
	): array {
		global $wpdb;

		$contact = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, public_id, pii_cipher FROM {$wpdb->prefix}nimble_ltc_contacts WHERE id = %d AND company_id = 1 LIMIT 1",
				$contactId
			),
			ARRAY_A
		);
		if ( ! is_array( $contact ) ) {
			throw new RuntimeException( 'The customer could not be found.' );
		}

		/*
		 * Ingen faktura paa en afsluttet eller annulleret opgave.
		 *
		 * Er opgaven lukket, er dens vaerdi gjort op: kun det der allerede er
		 * faktureret taeller. En regning mere bagefter ville aendre et tal, der
		 * var lagt fast, uden at nogen kunne se det paa opgaven. Skal der
		 * faktureres, aabnes opgaven igen foerst - saa staar det i dens
		 * historik, at der kom mere arbejde.
		 *
		 * Kontrollen ligger her og ikke i de enkelte indgange, fordi det er
		 * her de alle fire moedes. En ny indgang arver spaerringen.
		 */
		if ( $jobId !== null && $jobId > 0 ) {
			$jobStatus = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT status FROM {$wpdb->prefix}nimble_ltc_jobs WHERE id = %d AND company_id = 1 LIMIT 1",
					$jobId
				)
			);
			if ( in_array( $jobStatus, array( 'completed', 'cancelled' ), true ) ) {
				throw new RuntimeException( 'The job is closed. Reopen it before invoicing.' );
			}
		}

		$contactPii                         = $this->crypto->decryptArray( (string) $contact['pii_cipher'] );
		$today                              = current_time( 'Y-m-d', true );
		$paymentTerms                       = $this->defaultPaymentTerms();
		$dueDate                            = $this->dueDateFor( $paymentTerms, $today, $today );
		$snapshot                           = array(
			'customer'     => $this->customerSnapshot( $contactPii ),
			'origin'       => array(
				'lead_public_id' => $leadPublicId,
				'job_public_id'  => $jobPublicId,
				'job_number'     => $jobNumber,
				'subject'        => ( $leadPublicId !== null || $jobPublicId !== null ) ? $subject : '',
			),
			'invoice_date'  => $today,
			'payment_terms' => $paymentTerms,
			'note'          => '',
			'lines'         => array(
				array(
					'description'         => $subject,
					'quantity_milli'      => 1000,
					'quantity'            => '1',
					'unit'                => 'hours',
					'unit_price_minor'    => 0,
					'vat_rate'            => $this->defaultVatRate(),
					'line_subtotal_minor' => 0,
					'line_vat_minor'      => 0,
					'line_total_minor'    => 0,
				),
			),
		);
		$snapshot['draft_seed_fingerprint'] = $this->draftFingerprint( $snapshot, $dueDate );

		return $this->insertDraft(
			$contactId,
			$leadId,
			$jobId,
			$quoteId,
			$snapshot,
			$dueDate,
			$userId,
			'invoice_created',
			null,
			(string) $contact['public_id'],
			$leadPublicId,
			$jobPublicId
		);
	}

	/** @param array<string,mixed> $snapshot @return array<string,mixed> */
	private function insertDraft(
		int $contactId,
		?int $leadId,
		?int $jobId,
		?int $quoteId,
		array $snapshot,
		?string $dueDate,
		int $userId,
		string $eventType,
		?string $sourceInvoicePublicId = null,
		?string $contactPublicId = null,
		?string $leadPublicId = null,
		?string $jobPublicId = null
	): array {
		global $wpdb;

		[$subtotal, $vat, $total] = $this->calculateTotals( (array) ( $snapshot['lines'] ?? array() ) );
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			$subtotal *= -1;
			$vat      *= -1;
			$total    *= -1;
		}
		$now                      = current_time( 'mysql', true );
		$publicId                 = wp_generate_uuid4();
		$idempotencyKey           = hash( 'sha256', $publicId . '|' . bin2hex( random_bytes( 16 ) ) );
		$ok                       = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_invoices',
			array(
				'public_id'       => $publicId,
				'company_id'      => 1,
				'contact_id'      => $contactId,
				'lead_id'         => $leadId,
				'job_id'          => $jobId,
				'quote_id'        => $quoteId,
				'idempotency_key' => $idempotencyKey,
				'status'          => 'draft',
				'currency'        => $this->currency(),
				'subtotal_minor'  => $subtotal,
				'vat_minor'       => $vat,
				'total_minor'     => $total,
				'due_date'        => $dueDate,
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'created_by'      => $userId,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The invoice draft could not be created.' );
		}

		$invoiceId = (int) $wpdb->insert_id;
		$this->events->add(
			'invoice',
			$invoiceId,
			$eventType,
			array(
				'contact_public_id'        => $contactPublicId,
				'lead_public_id'           => $leadPublicId,
				'source_invoice_public_id' => $sourceInvoicePublicId,
				'status'                   => 'draft',
			),
			$userId
		);
		if ( $leadId !== null ) {
			$this->events->add(
				'lead',
				$leadId,
				$eventType === 'invoice_duplicated' ? 'invoice_draft_duplicated' : 'invoice_draft_created',
				array(
					'invoice_public_id'        => $publicId,
					'source_invoice_public_id' => $sourceInvoicePublicId,
					'contact_public_id'        => $contactPublicId,
				),
				$userId
			);
		}

		if ( $jobId !== null ) {
			$this->events->add(
				'job',
				$jobId,
				$eventType === 'invoice_duplicated' ? 'invoice_draft_duplicated' : 'invoice_draft_created',
				array(
					'invoice_public_id'        => $publicId,
					'source_invoice_public_id' => $sourceInvoicePublicId,
					'contact_public_id'        => $contactPublicId,
				),
				$userId
			);
		}

		return $this->getById( $invoiceId );
	}

	/** @return array<string,mixed> */
	private function getById( int $id ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT i.*, c.public_id AS contact_public_id, l.public_id AS lead_public_id,
                       j.public_id AS job_public_id, j.job_number AS job_number
                 FROM %i i
                 INNER JOIN %i c ON c.id = i.contact_id AND c.company_id = i.company_id
                 LEFT JOIN %i l ON l.id = i.lead_id AND l.company_id = i.company_id
                 LEFT JOIN %i j ON j.id = i.job_id AND j.company_id = i.company_id
                 WHERE i.id = %d AND i.company_id = 1 LIMIT 1',
				$wpdb->prefix . 'nimble_ltc_invoices',
				$wpdb->prefix . 'nimble_ltc_contacts',
				$wpdb->prefix . 'nimble_ltc_leads',
				$wpdb->prefix . 'nimble_ltc_jobs',
				$id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array();
		}
		$hydrated = $this->withStatusNotes( array( $this->hydrate( $row, true ) ) );
		return $hydrated[0];
	}

	private function selectSql(): string {
		global $wpdb;
		return "SELECT i.*, c.public_id AS contact_public_id, l.public_id AS lead_public_id,
                       j.public_id AS job_public_id, j.job_number AS job_number
                FROM {$wpdb->prefix}nimble_ltc_invoices i
                INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id = i.contact_id AND c.company_id = i.company_id
                LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l ON l.id = i.lead_id AND l.company_id = i.company_id
                LEFT JOIN {$wpdb->prefix}nimble_ltc_jobs j ON j.id = i.job_id AND j.company_id = i.company_id";
	}

	/** @var array<int,int>|null Paid so far per invoice id, read once per request. */
	private ?array $paidSums = null;

	/** Paid so far on one invoice, in minor units. */
	private function creditedSoFar( string $invoicePublicId ): int {
		return (int) ( ( new CreditedInvoices( $this->crypto ) )->amounts()[ $invoicePublicId ] ?? 0 );
	}

	private function paidSoFar( int $invoiceId, bool $fresh = false ): int {
		if ( $fresh || $this->paidSums === null ) {
			$this->paidSums = ( new PaymentRepository() )->paidByInvoice();
		}
		return (int) ( $this->paidSums[ $invoiceId ] ?? 0 );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row, bool $withTimeline ): array {
		$status                   = $this->normalizeStatus( (string) ( $row['status'] ?? 'draft' ) );
		$snapshot                 = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		$isCreditNote             = (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note';
		$customer                 = is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array();
		$eInvoice                 = is_array( $snapshot['e_invoice'] ?? null ) ? $snapshot['e_invoice'] : array( 'enabled' => false, 'ean' => '', 'att_person' => '', 'order_reference' => '' );
		if ( ! empty( $eInvoice['enabled'] ) ) {
			$eInvoice['att_person'] = trim( (string) ( $customer['name'] ?? '' ) );
		}
		$origin                   = is_array( $snapshot['origin'] ?? null ) ? $snapshot['origin'] : array();
		$origin['lead_public_id'] = $row['lead_public_id'] ?: ( $origin['lead_public_id'] ?? null );

		$result = array(
			'public_id'         => (string) $row['public_id'],
			'invoice_number'    => $row['invoice_number'] ?: null,
			'document_type'     => (string) ( $snapshot['document_type'] ?? 'invoice' ),
			'is_credit_note'    => $isCreditNote,
			// Filled in by list(); a single document is looked up on demand.
			'credited'          => ! $isCreditNote
				&& in_array( (int) ( $row['id'] ?? 0 ), ( new CreditedInvoices( $this->crypto ) )->ids(), true ),
			'original_invoice_public_id' => (string) ( $snapshot['original_invoice_public_id'] ?? '' ),
			'original_invoice_number' => (string) ( $snapshot['original_invoice_number'] ?? '' ),
			'status'            => $status,
			'currency'          => (string) $row['currency'],
			'subtotal_minor'    => (int) $row['subtotal_minor'],
			'vat_minor'         => (int) $row['vat_minor'],
			'total_minor'       => (int) $row['total_minor'],
			'due_date'          => $isCreditNote ? null : ( $row['due_date'] ?: null ),
			'invoice_date'      => (string) ( $snapshot['invoice_date'] ?? '' ),
			'customer'          => $customer,
			'owner'             => array(
				'type'              => 'customer',
				'contact_public_id' => (string) $row['contact_public_id'],
			),
			'contact_public_id' => (string) $row['contact_public_id'],
			'lead_public_id'    => $row['lead_public_id'] ?: null,
			'job_id'            => $row['job_public_id'] ?: '',
			'job_number'        => $row['job_number'] ?: '',
			'origin'            => $origin,
			'issuer'            => is_array( $snapshot['issuer'] ?? null ) ? $snapshot['issuer'] : null,
			'note'              => (string) ( $snapshot['note'] ?? '' ),
			'e_invoice'         => $eInvoice,
			'payment_reminder'  => is_array( $snapshot['payment_reminder'] ?? null ) ? $snapshot['payment_reminder'] : array( 'count' => 0, 'first_sent_at' => '', 'last_sent_at' => '', 'recipient' => '', 'sender' => '', 'subject' => '', 'message' => '', 'automatic' => false, 'history' => array() ),
			// Invoices created before payment terms existed keep none: their due
			// date was set by another rule and must not be relabelled.
			'payment_terms'     => array_key_exists( 'payment_terms', $snapshot )
				? CompanySettings::sanitizePaymentTerms( $snapshot['payment_terms'], true )
				: '',
			'lines'             => is_array( $snapshot['lines'] ?? null ) ? $snapshot['lines'] : array(),
			'is_pristine'       => $this->isPristine( $row, $snapshot ),
			'is_editable'       => $status === 'draft',
			'can_reopen'        => false,
			'reopen_block_reason' => '',
			'next_status'       => (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' && $status === 'sent'
				? null
				: ( self::TRANSITIONS[ $status ] ?? null ),
			'lifecycle'         => $this->lifecycle( $status, $row ),
			'finalized_at'      => $row['booked_at'] ?: null,
			'sent_at'           => $row['sent_at'] ?: null,
			'paid_at'           => $row['paid_at'] ?: null,
			'created_at'        => (string) $row['created_at'],
			'updated_at'        => (string) $row['updated_at'],
		);
		/*
		 * What is still owed. A paid invoice owes nothing whatever its payment
		 * rows say (older invoices were marked paid without recording one).
		 * Only an issued, unpaid invoice can be partly paid.
		 */
		if ( ! $isCreditNote ) {
			/*
			 * Issued credit notes come off what is owed too: a customer credited
			 * 1.000 of 5.000 owes 4.000, and paying that settles the invoice.
			 */
			$total                       = (int) $row['total_minor'];
			$creditedMinor               = min( $total, $this->creditedSoFar( (string) $row['public_id'] ) );
			$paidSoFar                   = $status === 'paid'
				? max( $total - $creditedMinor, min( $total, $this->paidSoFar( (int) $row['id'], $withTimeline ) ) )
				: min( $total, $this->paidSoFar( (int) $row['id'], $withTimeline ) );
			$result['paid_minor']        = max( 0, $paidSoFar );
			$result['credited_minor']    = max( 0, $creditedMinor );
			$result['outstanding_minor'] = $status === 'paid' ? 0 : max( 0, $total - $result['paid_minor'] - $result['credited_minor'] );
			$result['partly_paid']       = $status !== 'paid' && $result['paid_minor'] > 0 && $result['outstanding_minor'] > 0;
			$result['partly_credited']   = $result['credited_minor'] > 0 && $result['credited_minor'] < $total;
			if ( $withTimeline ) {
				$result['payments'] = ( new PaymentRepository() )->forInvoice( (int) $row['id'] );
			}
		}

		if ( $withTimeline ) {
			$result['timeline'] = $this->events->timeline( 'invoice', (int) $row['id'] );
			$eligibility = $this->reopenEligibility( $row, $snapshot );
			$result['can_reopen'] = $eligibility['allowed'];
			$result['reopen_block_reason'] = $eligibility['reason'];
		}

		return $result;
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $snapshot @return array{allowed:bool,reason:string} */
	private function reopenEligibility( array $row, array $snapshot ): array {
		global $wpdb;
		$status = $this->normalizeStatus( (string) ( $row['status'] ?? 'draft' ) );
		if ( $status !== 'finalized' ) {
			return array( 'allowed' => false, 'reason' => '' );
		}
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			return array( 'allowed' => false, 'reason' => 'Credit notes cannot be reopened.' );
		}
		if ( trim( (string) ( $row['sent_at'] ?? '' ) ) !== '' ) {
			return array( 'allowed' => false, 'reason' => 'The invoice has already been sent.' );
		}

		$exportsTable = $wpdb->prefix . 'nimble_ltc_accounting_exports';
		if ( $this->tableExists( $exportsTable ) ) {
			$blocked = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE company_id = 1 AND invoice_id = %d AND (external_id <> '' OR status IN ('syncing','synced'))",
					$exportsTable,
					(int) ( $row['id'] ?? 0 )
				)
			);
			if ( $blocked > 0 ) {
				return array( 'allowed' => false, 'reason' => 'The invoice has already been transferred to accounting.' );
			}
		}
		return array( 'allowed' => true, 'reason' => '' );
	}

	private function tableExists( string $table ): bool {
		global $wpdb;
		static $cache = array();
		if ( array_key_exists( $table, $cache ) ) {
			return $cache[ $table ];
		}
		$cache[ $table ] = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
		return $cache[ $table ];
	}


	private function relatedId( string $table, string $publicId, int $contactId, string $errorMessage ): ?int {
		if ( $publicId === '' ) {
			return null;
		}
		if ( ! in_array( $table, array( 'leads', 'quotes', 'jobs' ), true ) || ! preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			throw new RuntimeException( esc_html( $errorMessage ) );
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		$id        = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE public_id=%s AND contact_id=%d AND company_id=1 LIMIT 1',
				$tableName,
				$publicId,
				$contactId
			)
		);
		if ( $id < 1 ) {
			throw new RuntimeException( esc_html( $errorMessage ) );
		}
		return $id;
	}

	private function publicIdForInternal( string $table, int $id ): string {
		if ( $id < 1 || ! in_array( $table, array( 'leads', 'quotes' ), true ) ) {
			return '';
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT public_id FROM %i WHERE id=%d AND company_id=1 LIMIT 1',
				$tableName,
				$id
			)
		);
	}

	private function relatedJobId( string $publicId, int $contactId ): ?int {
		if ( $publicId === '' ) {
			return null;
		}
		global $wpdb;
		$jobId = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}nimble_ltc_jobs WHERE public_id = %s AND contact_id = %d AND company_id = 1 LIMIT 1",
				$publicId,
				$contactId
			)
		);
		if ( $jobId < 1 ) {
			throw new RuntimeException( 'The selected job does not belong to this customer.' );
		}
		return $jobId;
	}

	/** @param array<string,mixed> $row @return list<array<string,mixed>> */
	private function lifecycle( string $status, array $row ): array {
		$keys         = self::STATUSES;
		$labels       = array(
			'draft'     => 'Draft',
			'finalized' => 'Finalised',
			'sent'      => 'Sent',
			'paid'      => 'Paid',
		);
		$timestamps   = array(
			'draft'     => (string) ( $row['created_at'] ?? '' ),
			'finalized' => (string) ( $row['booked_at'] ?? '' ),
			'sent'      => (string) ( $row['sent_at'] ?? '' ),
			'paid'      => (string) ( $row['paid_at'] ?? '' ),
		);
		$currentIndex = array_search( $status, $keys, true );
		$currentIndex = $currentIndex === false ? 0 : $currentIndex;

		$result = array();
		foreach ( $keys as $index => $key ) {
			$state    = $index < $currentIndex ? 'complete' : ( $index === $currentIndex ? 'current' : 'upcoming' );
			$result[] = array(
				'key'     => $key,
				'label'   => $labels[ $key ],
				'state'   => $state,
				'reached' => $index <= $currentIndex,
				'at'      => $timestamps[ $key ] !== '' ? $timestamps[ $key ] : null,
			);
		}
		return $result;
	}

	/**
	 * The customer as stored on an invoice.
	 *
	 * An invoice keeps its own copy so that later edits to the customer record
	 * never rewrite an issued document. Billing falls back to the work address
	 * when the customer has only one on file.
	 *
	 * @param array<string,mixed> $contactPii
	 * @return array<string,string>
	 */
	private function customerSnapshot( array $contactPii ): array {
		$pii = ContactPii::normalize( $contactPii );
		if ( trim( $pii['billing_address'] ) === '' && trim( $pii['work_address'] ) !== '' ) {
			foreach ( array( '_address', '_street', '_postcode', '_city', '_country' ) as $suffix ) {
				$pii[ 'billing' . $suffix ] = $pii[ 'work' . $suffix ];
			}
		}

		return $pii;
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $snapshot */
	private function validateForFinalization( array $row, array $snapshot ): void {
		$customer = is_array( $snapshot['customer'] ?? null ) ? $snapshot['customer'] : array();
		if ( trim( (string) ( $customer['name'] ?? '' ) ) === '' ) {
			throw new RuntimeException( 'The customer name is required.' );
		}
		if ( trim( (string) ( $customer['billing_address'] ?? '' ) ) === '' ) {
			throw new RuntimeException( 'The billing address is required before finalising.' );
		}
		$invoiceDate = $this->sanitizeDate( (string) ( $snapshot['invoice_date'] ?? '' ) );
		$dueDate     = $this->sanitizeDate( (string) ( $row['due_date'] ?? '' ) );
		if ( $invoiceDate === null ) {
			throw new RuntimeException( 'The invoice date is invalid.' );
		}
		// A credit note carries no due date, so there is none to check. An
		// invoice still must have one, and it still cannot precede its own date.
		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) !== 'credit_note' ) {
			if ( $dueDate === null ) {
				throw new RuntimeException( 'The due date is invalid.' );
			}
			if ( $dueDate < $invoiceDate ) {
				throw new RuntimeException( 'The due date cannot be earlier than the invoice date.' );
			}
		}
		$lines       = $this->normalizeLines( (array) ( $snapshot['lines'] ?? array() ) );
		[, , $total] = $this->calculateTotals( $lines );
		if ( $total <= 0 ) {
			throw new RuntimeException( 'The invoice total must be greater than zero.' );
		}

		if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) === 'credit_note' ) {
			$sourcePublicId = (string) ( $snapshot['original_invoice_public_id'] ?? '' );
			if ( $sourcePublicId === '' ) {
				throw new RuntimeException( 'The original invoice is missing from the credit note.' );
			}
			global $wpdb;
			$sourceTotal = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT total_minor FROM {$wpdb->prefix}nimble_ltc_invoices WHERE public_id=%s AND company_id=1 LIMIT 1",
					$sourcePublicId
				)
			);
			if ( $sourceTotal <= 0 ) {
				throw new RuntimeException( 'The original invoice is missing from the credit note.' );
			}

			$credited = 0;
			$rows = $wpdb->get_results(
				"SELECT id,total_minor,snapshot_cipher FROM {$wpdb->prefix}nimble_ltc_invoices WHERE company_id=1 AND status IN ('finalized','sent','paid') AND id<>" . (int) ( $row['id'] ?? 0 ),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $candidate ) {
				$candidateSnapshot = $this->crypto->decryptArray( (string) ( $candidate['snapshot_cipher'] ?? '' ) );
				if ( (string) ( $candidateSnapshot['document_type'] ?? '' ) !== 'credit_note' ) { continue; }
				if ( (string) ( $candidateSnapshot['original_invoice_public_id'] ?? '' ) !== $sourcePublicId ) { continue; }
				$credited += abs( (int) ( $candidate['total_minor'] ?? 0 ) );
			}
			if ( $credited + $total > $sourceTotal ) {
				throw new RuntimeException( 'The credit note exceeds the remaining invoice amount.' );
			}
		}
	}

	private function nextInvoiceNumber(): string {
		global $wpdb;
		$year   = current_time( 'Y', true );
		$prefix = $this->invoicePrefix() . '-' . $year . '-';
		$start  = strlen( $prefix ) + 1;
		$table  = $wpdb->prefix . 'nimble_ltc_invoices';
		$max    = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(CAST(SUBSTRING(invoice_number, %d) AS UNSIGNED)) FROM %i WHERE company_id = 1 AND invoice_number LIKE %s',
				$start,
				$table,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		/*
		 * The configured start number is a floor, not a fixed value: it applies
		 * until an invoice with a higher number exists, after which numbering
		 * simply continues. That lets a business carry on from the numbering it
		 * arrived with, without ever reusing a number.
		 */
		$startNumber = CompanySettings::sanitizeStartNumber( $this->companySettings->get()['invoice_start_number'] ?? 1 );
		/*
		 * A purged invoice is gone from the table but its number is not free: two
		 * documents under one number is worse than a gap in the series.
		 */
		$purged = ( new PurgeLog() )->highestNumberFor( $prefix );
		$next   = max( $max + 1, $purged + 1, $startNumber );

		return $prefix . str_pad( (string) $next, 4, '0', STR_PAD_LEFT );
	}

	private function nextCreditNoteNumber(): string {
		global $wpdb;
		$year   = current_time( 'Y', true );
		$prefix = 'KN-' . $year . '-';
		$start  = strlen( $prefix ) + 1;
		$table  = $wpdb->prefix . 'nimble_ltc_invoices';
		$max    = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(CAST(SUBSTRING(invoice_number, %d) AS UNSIGNED)) FROM %i WHERE company_id = 1 AND invoice_number LIKE %s',
				$start,
				$table,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		return $prefix . str_pad( (string) ( $max + 1 ), 4, '0', STR_PAD_LEFT );
	}

	/** @param array<string,mixed> $row @param array<string,mixed> $snapshot */
	private function isPristine( array $row, array $snapshot ): bool {
		if ( $this->normalizeStatus( (string) ( $row['status'] ?? '' ) ) !== 'draft' ) {
			return false;
		}
		$seed = (string) ( $snapshot['draft_seed_fingerprint'] ?? '' );
		if ( $seed === '' ) {
			return false;
		}
		return hash_equals( $seed, $this->draftFingerprint( $snapshot, (string) ( $row['due_date'] ?? '' ) ) );
	}

	/** @param array<string,mixed> $snapshot */
	/** Payment terms for a new invoice: the company default. */
	private function defaultPaymentTerms(): string {
		return CompanySettings::sanitizePaymentTerms( $this->companySettings->get()['payment_terms'] ?? null );
	}

	/** Due date implied by payment terms; 'custom' keeps whatever was given. */
	private function dueDateFor( string $terms, string $invoiceDate, string $fallback ): string {
		if ( $terms === 'custom' ) {
			return $fallback;
		}
		$days      = CompanySettings::paymentTermsDays( $terms );
		$timestamp = strtotime( $invoiceDate . ' +' . $days . ' days' );
		return $timestamp === false ? $fallback : gmdate( 'Y-m-d', $timestamp );
	}

	/** @param array<string,mixed> $snapshot */
	private function draftFingerprint( array $snapshot, string $dueDate ): string {
		unset( $snapshot['draft_seed_fingerprint'] );
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'customer'     => $snapshot['customer'] ?? array(),
					'origin'       => $snapshot['origin'] ?? array(),
					'invoice_date' => $snapshot['invoice_date'] ?? '',
					'due_date'     => $dueDate,
					'note'         => $snapshot['note'] ?? '',
					'lines'        => $snapshot['lines'] ?? array(),
				),
				JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
			)
		);
	}

	/** @param list<mixed> $rawLines @return list<array<string,mixed>> */
	private function normalizeLines( array $rawLines ): array {
		if ( $rawLines === array() || count( $rawLines ) > 50 ) {
			throw new RuntimeException( 'The invoice must have between 1 and 50 lines.' );
		}

		$lines = array();
		foreach ( $rawLines as $rawLine ) {
			if ( ! is_array( $rawLine ) ) {
				throw new RuntimeException( 'An invoice line is invalid.' );
			}

			$lineType = sanitize_key( (string) ( $rawLine['type'] ?? $rawLine['line_type'] ?? 'item' ) );
			$lineType = $lineType === 'text' ? 'text' : 'item';
			$description = $lineType === 'text'
				? sanitize_textarea_field( (string) ( $rawLine['description'] ?? '' ) )
				: sanitize_text_field( (string) ( $rawLine['description'] ?? '' ) );
			if ( $description === '' ) {
				throw new RuntimeException( 'All invoice lines must have a description.' );
			}

			if ( $lineType === 'text' ) {
				$lines[] = array(
					'type'                => 'text',
					'description'         => $description,
					'quantity_milli'      => 0,
					'quantity'            => '',
					'unit'                => '',
					'unit_price_minor'    => 0,
					'vat_rate'            => 0,
					'line_subtotal_minor' => 0,
					'line_vat_minor'      => 0,
					'line_total_minor'    => 0,
				);
				continue;
			}

			$quantityMilli = $this->parseQuantity( $rawLine['quantity'] ?? $rawLine['quantity_milli'] ?? 1000 );
			// A canonical key; the PDF and the preview turn it into a word in the document locale.
			$unit          = sanitize_text_field( (string) ( $rawLine['unit'] ?? 'hours' ) );
			if ( $unit === '' || mb_strlen( $unit ) > 30 ) {
				throw new RuntimeException( 'The unit is invalid.' );
			}
			$unitPriceMinor = (int) ( $rawLine['unit_price_minor'] ?? 0 );
			if ( $unitPriceMinor < 0 || $unitPriceMinor > 1000000000 ) {
				throw new RuntimeException( 'The unit price is invalid.' );
			}

			$vatRate = (int) ( $rawLine['vat_rate'] ?? $this->defaultVatRate() );
			if ( ! in_array( $vatRate, $this->vatRates(), true ) ) {
				throw new RuntimeException( 'The VAT rate is invalid.' );
			}

			$lineSubtotal = intdiv( ( $unitPriceMinor * $quantityMilli ) + 500, 1000 );
			$lineVat      = intdiv( ( $lineSubtotal * $vatRate ) + 50, 100 );

			$lines[] = array(
				'type'                => 'item',
				'description'         => $description,
				'quantity_milli'      => $quantityMilli,
				'quantity'            => $this->formatQuantity( $quantityMilli ),
				'unit'                => $unit,
				'unit_price_minor'    => $unitPriceMinor,
				'vat_rate'            => $vatRate,
				'line_subtotal_minor' => $lineSubtotal,
				'line_vat_minor'      => $lineVat,
				'line_total_minor'    => $lineSubtotal + $lineVat,
			);
		}

		return $lines;
	}

	private function currency(): string {
		$currency = strtoupper( (string) ( $this->companySettings->get()['currency'] ?? 'EUR' ) );
		return preg_match( '/^[A-Z]{3}$/', $currency ) === 1 ? $currency : 'EUR';
	}

	/** @return list<int> */
	private function vatRates(): array {
		$rates = $this->companySettings->get()['vat_rates'] ?? array( 0 );
		return is_array( $rates ) ? array_map( 'intval', $rates ) : array( 0 );
	}

	private function defaultVatRate(): int {
		return (int) ( $this->companySettings->get()['default_vat_rate'] ?? 0 );
	}

	private function invoicePrefix(): string {
		return (string) ( $this->companySettings->get()['invoice_prefix'] ?? 'INV' );
	}

	/** @param list<array<string,mixed>> $lines @return array{0:int,1:int,2:int} */
	private function calculateTotals( array $lines ): array {
		$subtotal = 0;
		$vat      = 0;
		foreach ( $lines as $line ) {
			$subtotal += (int) ( $line['line_subtotal_minor'] ?? 0 );
			$vat      += (int) ( $line['line_vat_minor'] ?? 0 );
		}
		return array( $subtotal, $vat, $subtotal + $vat );
	}

	private function parseQuantity( mixed $value ): int {
		if ( is_int( $value ) && $value >= 1000 ) {
			return $value;
		}

		$normalized = str_replace( ',', '.', trim( (string) $value ) );
		if ( ! preg_match( '/^(\d{1,7})(?:\.(\d{1,3}))?$/', $normalized, $matches ) ) {
			throw new RuntimeException( 'The quantity is invalid.' );
		}

		$whole    = (int) $matches[1];
		$fraction = isset( $matches[2] ) ? (int) str_pad( $matches[2], 3, '0' ) : 0;
		$milli    = ( $whole * 1000 ) + $fraction;
		if ( $milli <= 0 ) {
			throw new RuntimeException( 'The quantity must be greater than zero.' );
		}
		if ( $milli > 1000000000 ) {
			throw new RuntimeException( 'The quantity is too large.' );
		}
		return $milli;
	}

	private function formatQuantity( int $milli ): string {
		$whole    = intdiv( $milli, 1000 );
		$fraction = $milli % 1000;
		return $fraction === 0 ? (string) $whole : $whole . ',' . rtrim( str_pad( (string) $fraction, 3, '0', STR_PAD_LEFT ), '0' );
	}

	private function sanitizeDate( string $value ): ?string {
		$value = trim( $value );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}
		[$year, $month, $day] = array_map( 'intval', explode( '-', $value ) );
		return checkdate( $month, $day, $year ) ? $value : null;
	}

	private function normalizeStatus( string $status ): string {
		return $status === 'booked' ? 'finalized' : $status;
	}

	/** @param list<mixed> $lines */
	private function linesFingerprint( array $lines ): string {
		return hash( 'sha256', (string) wp_json_encode( $lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}
}
