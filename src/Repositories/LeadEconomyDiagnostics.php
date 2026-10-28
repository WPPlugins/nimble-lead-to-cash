<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

use NimblePlugins\LeadToCash\Services\CreditedInvoices;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\FiguresScope;
use NimblePlugins\LeadToCash\Services\LeadAttribution;
use NimblePlugins\LeadToCash\Services\SalesScope;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dette lag laeser pluginnets egne tabeller; der findes ingen kerne-API til dem.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- De eneste interpolerede fragmenter er heltals-klausuler fra CreditedInvoices og FiguresScope; alle vaerdier udefra bindes.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * Hvorfor en vundet henvendelse fik den vaerdi den fik.
 *
 * Rapporten svarer "elleve henvendelser uden kendt vaerdi". Det er et rigtigt
 * tal, men det kan ikke efterproeves: man kan ikke se hvilke elleve, hvad der
 * blev ledt efter, eller hvorfor der ikke blev fundet noget. Denne diagnose
 * svarer paa det, og paa intet andet - den regner ingen vaerdier ud paa egen
 * haand og skriver ingenting.
 *
 * Den deler regel med rapporten gennem LeadAttribution. Et diagnoseværktøj der
 * forklarer noget andet end det tal det skal forklare, er værre end intet.
 *
 * Persondata indgaar ikke. Henvendelser og kunder optraeder som deres public
 * id, aldrig som navn, e-mail, telefon eller adresse: det er nok til at slaa op
 * i appen, og for lidt til at vaere en kundeliste.
 */
final class LeadEconomyDiagnostics {

	public function __construct( private readonly Crypto $crypto ) {}

	/**
	 * @return array<string,mixed>
	 */
	public function get( string $from, string $to ): array {
		global $wpdb;

		$start = $from . ' 00:00:00';
		$end   = $to . ' 23:59:59';

		$credited    = new CreditedInvoices( $this->crypto );
		$notCredited = $credited->sqlExclusion( 'i.id' );

		$leadsTable    = $wpdb->prefix . 'nimble_ltc_leads';
		$invoicesTable = $wpdb->prefix . 'nimble_ltc_invoices';
		$jobsTable     = $wpdb->prefix . 'nimble_ltc_jobs';
		$contactsTable = $wpdb->prefix . 'nimble_ltc_contacts';

		/*
		 * Vundet i perioden. Samme afgraensning som rapporten bruger, saa de to
		 * taeller paa den samme population - ellers forklarer diagnosen en
		 * anden virkelighed end den den er sat til at forklare.
		 */
		$won = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id,l.public_id,l.contact_id,l.won_at,l.created_at,l.details_cipher,c.public_id AS contact_public_id
				   FROM {$leadsTable} l
				   LEFT JOIN {$contactsTable} c ON c.id=l.contact_id
				  WHERE l.company_id=1 AND l.status='won' AND l.won_at IS NOT NULL
				    AND l.won_at BETWEEN %s AND %s" . SalesScope::leadClause( 'l' ) . FiguresScope::clause( 'l' ) . '
				  ORDER BY l.won_at,l.id',
				$start,
				$end
			),
			ARRAY_A
		) ?: array();

		if ( $won === array() ) {
			return array(
				'period'    => array( 'from' => $from, 'to' => $to ),
				'leads'     => array(),
				'documents' => array(),
				'totals'    => $this->emptyTotals(),
			);
		}

		$leadById     = array();
		$contactIds   = array();
		$wonByContact = array();
		foreach ( $won as $row ) {
			$id              = (int) $row['id'];
			$leadById[ $id ] = $row;
			$contactIds[]    = (int) $row['contact_id'];
		}
		$contactIds = array_values( array_unique( array_filter( $contactIds ) ) );

		/*
		 * Kundens vundne henvendelser, ogsaa dem uden for perioden. Et bilag fra
		 * september kan hoere til en henvendelse vundet i august, og reglen
		 * vaelger den seneste foer bilaget - den liste skal vaere hel, ellers
		 * vaelges der mellem for faa.
		 */
		if ( $contactIds !== array() ) {
			$ph  = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
			$all = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,contact_id,public_id,won_at FROM {$leadsTable}
					  WHERE company_id=1 AND status='won' AND won_at IS NOT NULL AND contact_id IN ($ph)"
					. SalesScope::leadClause() . FiguresScope::clause() . ' ORDER BY won_at,id',
					...$contactIds
				),
				ARRAY_A
			) ?: array();
			foreach ( $all as $row ) {
				$wonByContact[ (int) $row['contact_id'] ][] = $row;
			}
		}

		$documents = array();
		$perLead   = array();
		foreach ( array_keys( $leadById ) as $id ) {
			$perLead[ $id ] = array(
				'invoiced_net_ex_vat_minor' => 0,
				'methods'                   => array(),
			);
		}

		// --- Fakturaer ------------------------------------------------------

		$invoiceRows = array();
		if ( $contactIds !== array() ) {
			$ph          = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
			$invoiceRows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.id,i.public_id,i.invoice_number,i.contact_id,i.lead_id,i.job_id,i.subtotal_minor,i.status,
					        COALESCE(i.booked_at,i.created_at) doc_at,j.lead_id job_lead_id
					   FROM {$invoicesTable} i
					   LEFT JOIN {$jobsTable} j ON j.id=i.job_id AND j.company_id=1
					  WHERE i.company_id=1 AND i.status IN ('finalized','booked','sent','paid')
					    AND i.contact_id IN ($ph)" . $notCredited . FiguresScope::clause( 'i' ),
					...$contactIds
				),
				ARRAY_A
			) ?: array();
		}

		foreach ( $invoiceRows as $row ) {
			$document = $this->attribute(
				'invoice',
				(string) $row['public_id'],
				(string) ( $row['invoice_number'] ?? '' ),
				(string) $row['doc_at'],
				(int) $row['subtotal_minor'],
				(int) ( $row['lead_id'] ?? 0 ),
				(int) ( $row['job_lead_id'] ?? 0 ),
				$wonByContact[ (int) $row['contact_id'] ] ?? array(),
				$leadById
			);
			$documents[] = $document;

			$leadId = $document['chosen_lead_id'];
			if ( $leadId > 0 && isset( $perLead[ $leadId ] ) ) {
				$perLead[ $leadId ]['invoiced_net_ex_vat_minor'] += (int) $row['subtotal_minor'];
				$perLead[ $leadId ]['methods'][]                  = $document['method'];
			}
		}

		// --- Opgaver --------------------------------------------------------

		$jobRows = array();
		if ( $contactIds !== array() ) {
			$ph      = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
			$jobRows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,public_id,job_number,contact_id,lead_id,budget_minor,status,created_at
					   FROM {$jobsTable}
					  WHERE company_id=1 AND contact_id IN ($ph)" . FiguresScope::clause(),
					...$contactIds
				),
				ARRAY_A
			) ?: array();
		}

		$budgeted = array();
		foreach ( $jobRows as $row ) {
			$document = $this->attribute(
				'job',
				(string) $row['public_id'],
				(string) ( $row['job_number'] ?? '' ),
				(string) $row['created_at'],
				(int) $row['budget_minor'],
				(int) ( $row['lead_id'] ?? 0 ),
				0,
				$wonByContact[ (int) $row['contact_id'] ] ?? array(),
				$leadById
			);
			$document['job_status'] = (string) $row['status'];
			$documents[]            = $document;

			$leadId = $document['chosen_lead_id'];
			if ( $leadId > 0 && (int) $row['budget_minor'] !== 0 && isset( $perLead[ $leadId ] ) ) {
				$budgeted[ $leadId ] = ( $budgeted[ $leadId ] ?? 0 ) + (int) $row['budget_minor'];
			}
		}

		// --- Én raekke pr. vundet henvendelse -------------------------------

		$leads  = array();
		$totals = $this->emptyTotals();
		foreach ( $leadById as $id => $row ) {
			$invoiced = (int) $perLead[ $id ]['invoiced_net_ex_vat_minor'];
			$hasInvoice = $invoiced !== 0 || in_array( $id, $this->leadsWithInvoice( $documents ), true );
			$agreed   = (int) ( $budgeted[ $id ] ?? 0 );
			$estimate = $this->estimate( (string) $row['details_cipher'] );

			if ( $hasInvoice ) {
				$source = 'invoice';
				$reason = '';
			} elseif ( $agreed > 0 ) {
				$source = 'job';
				$reason = '';
			} elseif ( $estimate > 0 ) {
				$source = 'estimate';
				$reason = 'Kun et estimat paa henvendelsen; ingen aftalt pris og ingen faktura.';
			} else {
				$source = 'none';
				$reason = 'Hverken faktura, vundet tilbud, opgavebudget eller estimat kunne findes.';
			}

			++$totals[ 'source_' . $source ];
			$totals['invoiced_net_ex_vat_minor'] += $invoiced;
			if ( ! $hasInvoice ) {
				$totals['agreed_not_invoiced_ex_vat_minor'] += $agreed;
			}

			$leads[] = array(
				'public_id'                        => (string) $row['public_id'],
				'contact_public_id'                => (string) ( $row['contact_public_id'] ?? '' ),
				'won_at'                           => (string) $row['won_at'],
				'created_at'                       => (string) $row['created_at'],
				'value_source'                     => $source,
				'invoiced_net_ex_vat_minor'        => $invoiced,
				'agreed_not_invoiced_ex_vat_minor' => $hasInvoice ? 0 : $agreed,
				'estimate_ex_vat_minor'            => $estimate,
				'reason'                           => $reason,
			);
		}

		foreach ( $documents as $document ) {
			if ( $document['method'] === LeadAttribution::METHOD_FALLBACK ) {
				++$totals['fallback_documents'];
				if ( ! $document['certain'] ) {
					++$totals['fallback_untimely'];
				}
			}
			if ( $document['method'] === LeadAttribution::METHOD_NONE ) {
				++$totals['unattributed_documents'];
			}
		}

		return array(
			'period'    => array( 'from' => $from, 'to' => $to ),
			'leads'     => $leads,
			'documents' => $documents,
			'excluded'  => $this->excluded( $credited ),
			'totals'    => $totals,
		);
	}

	/**
	 * Bilag, som rapporten slet ikke ser - og hvorfor.
	 *
	 * Et tal, der ikke taeller noget med, forklarer sjaeldent sig selv. To
	 * slags bilag staar uden for rapportens population, og begge med rette:
	 *
	 *   - En faktura til en kunde, der aldrig har haft en vundet henvendelse.
	 *     Rapporten handler om vundne henvendelser, og der er ingen at haenge
	 *     den paa. Det er ikke det samme som at den er glemt.
	 *   - Et fuldt krediteret par. Fakturaen og kreditnotaen forlader tallene
	 *     sammen, fordi de tilsammen er nul - ikke fordi de er forsvundet.
	 *
	 * Forskellen betyder noget, naar nogen spoerger hvorfor summen i rapporten
	 * ikke er summen i regnskabet. Derfor taelles de her i stedet for at vaere
	 * en stilhed, man selv skal gennemskue.
	 *
	 * @return array<string,mixed>
	 */
	private function excluded( CreditedInvoices $credited ): array {
		global $wpdb;

		$invoices = $wpdb->prefix . 'nimble_ltc_invoices';
		$leads    = $wpdb->prefix . 'nimble_ltc_leads';

		$utenVundet = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$invoices} i
			  WHERE i.company_id=1 AND i.status IN ('finalized','booked','sent','paid')
			    AND i.contact_id NOT IN (
			        SELECT contact_id FROM {$leads} WHERE company_id=1 AND status='won' AND won_at IS NOT NULL
			    )"
		);

		$creditedIds = $credited->ids();

		return array(
			'no_won_enquiry'          => $utenVundet,
			'fully_credited_documents' => count( $creditedIds ),
			'note'                    => 'Bilag uden for rapportens population. Ikke mangler - henfoeringen har ingen vundet henvendelse at pege paa, eller bilaget indgaar i et fuldt krediteret par.',
		);
	}

	/**
	 * Hvilken henvendelse et enkelt bilag hoerer til, og hvor sikkert det er.
	 *
	 * @param list<array{id:int|string,won_at:string,public_id?:string}> $wonLeads
	 * @param array<int,array<string,mixed>> $leadById
	 * @return array<string,mixed>
	 */
	private function attribute(
		string $type,
		string $publicId,
		string $number,
		string $documentAt,
		int $amountMinor,
		int $directLeadId,
		int $jobLeadId,
		array $wonLeads,
		array $leadById
	): array {
		if ( $directLeadId > 0 ) {
			$method  = LeadAttribution::METHOD_DIRECT;
			$chosen  = $directLeadId;
			$certain = true;
		} elseif ( $jobLeadId > 0 ) {
			$method  = LeadAttribution::METHOD_VIA_JOB;
			$chosen  = $jobLeadId;
			$certain = true;
		} else {
			$chosen = LeadAttribution::leadForDocument( $wonLeads, $documentAt );
			if ( $chosen > 0 ) {
				$method  = LeadAttribution::METHOD_FALLBACK;
				$certain = LeadAttribution::fallbackIsTimely( $wonLeads, $documentAt );
			} else {
				$method  = LeadAttribution::METHOD_NONE;
				$certain = false;
			}
		}

		$candidates = array();
		foreach ( $wonLeads as $lead ) {
			$candidates[] = array(
				'lead_public_id' => (string) ( $lead['public_id'] ?? '' ),
				'won_at'         => (string) $lead['won_at'],
				'before_document' => (string) $lead['won_at'] <= $documentAt,
			);
		}

		return array(
			'type'                   => $type,
			'public_id'              => $publicId,
			'number'                 => $number,
			'document_at'            => $documentAt,
			'amount_ex_vat_minor'    => $amountMinor,
			'method'                 => $method,
			'certain'                => $certain,
			'chosen_lead_id'         => $chosen,
			'chosen_lead_public_id'  => (string) ( $leadById[ $chosen ]['public_id'] ?? '' ),
			'chosen_lead_won_at'     => (string) ( $leadById[ $chosen ]['won_at'] ?? '' ),
			'in_period'              => isset( $leadById[ $chosen ] ),
			'candidates'             => $candidates,
		);
	}

	/** @param list<array<string,mixed>> $documents @return list<int> */
	private function leadsWithInvoice( array $documents ): array {
		$ids = array();
		foreach ( $documents as $document ) {
			if ( $document['type'] === 'invoice' && (int) $document['chosen_lead_id'] > 0 ) {
				$ids[] = (int) $document['chosen_lead_id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	private function estimate( string $cipher ): int {
		if ( trim( $cipher ) === '' ) {
			return 0;
		}
		try {
			$details = $this->crypto->decryptArray( $cipher );
		} catch ( \Throwable ) {
			return 0;
		}
		return is_array( $details ) ? max( 0, (int) ( $details['estimated_value_minor'] ?? 0 ) ) : 0;
	}

	/** @return array<string,int> */
	private function emptyTotals(): array {
		return array(
			'source_invoice'                   => 0,
			'source_job'                       => 0,
			'source_estimate'                  => 0,
			'source_none'                      => 0,
			'invoiced_net_ex_vat_minor'        => 0,
			'agreed_not_invoiced_ex_vat_minor' => 0,
			'fallback_documents'               => 0,
			'fallback_untimely'                => 0,
			'unattributed_documents'           => 0,
		);
	}
}
