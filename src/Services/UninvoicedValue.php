<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dette lag laeser pluginnets egne tabeller; der findes ingen kerne-API til dem.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabelnavne kommer fra $wpdb->prefix; der indgaar ingen vaerdier udefra.

/**
 * Hvad kunden har liggende, som der endnu ikke er sendt en regning paa.
 *
 * Kundeoversigten kunne vise 0 kr. for en kunde med 20.000 paa en opgave, og
 * senere 0 kr. for en kunde med 41.907 i estimat paa selve henvendelsen. Begge
 * tal var rigtige om fakturering, og begge gange saa listen ud, som om der ikke
 * laa noget arbejde paa kunden.
 *
 * Vaerdien tages fra den bedste kilde, henvendelsen har - samme raekkefoelge
 * som rapporten bruger, saa de to ikke kan give hvert sit svar:
 *
 *   1. Er der faktureret, taeller intet her. Det staar i fakturerings-kolonnen.
 *   2. Ellers budgettet paa kundens opgaver.
 *   3. Ellers estimatet skrevet paa henvendelsen.
 *
 * Aldrig to af dem paa samme henvendelse. Et estimat og et opgavebudget er to
 * gaet paa det samme arbejde, ikke to stykker arbejde.
 *
 * Og det er gaet: ingen af tallene er en pris, kunden har skrevet under paa.
 * Derfor hedder feltet "estimeret" og ikke "aftalt".
 *
 * Kontakter, der er holdt ude af tallene, er ogsaa holdt ude her. Ellers
 * kunne proevebilag paa en testkontakt staa i en total, rapporten ikke
 * taeller med - og to skaerme, der skulle vise det samme, viste to tal.
 */
final class UninvoicedValue {

	/** @var array<int,int>|null Memoiseret for requesten. */
	private static ?array $memo = null;

	public function __construct( private readonly Crypto $crypto ) {}

	/** @return array<int,int> Beloeb i oere, pr. kontakt-id. */
	public function byContact(): array {
		if ( self::$memo !== null ) {
			return self::$memo;
		}

		global $wpdb;

		$jobs     = $wpdb->prefix . 'nimble_ltc_jobs';
		$leads    = $wpdb->prefix . 'nimble_ltc_leads';
		$invoices = $wpdb->prefix . 'nimble_ltc_invoices';
		$contacts = $wpdb->prefix . 'nimble_ltc_contacts';

		$byContact = array();
		$leadsWithJobValue = array();

		/*
		 * Hvilke henvendelser der er faktureret, afgjort med samme regel som
		 * rapporten - direkte, via opgaven, ellers kundens senest vundne
		 * henvendelse foer bilaget.
		 *
		 * Det er ikke nok at spoerge, om fakturaen baerer et lead_id. De
		 * fleste bilag her goer ikke, og en forsimplet udgave af reglen lod
		 * en faktureret henvendelse se ufaktureret ud - saa stod dens estimat
		 * ved siden af det beloeb, der allerede var faktureret paa den.
		 */
		$invoiced = $this->invoicedLeads();

		/*
		 * Opgaver uden faktura. Fakturaen haenger ikke altid paa opgaven - den
		 * kan vaere skrevet paa henvendelsen - saa begge veje skal lukkes,
		 * ellers staar en delvist faktureret opgave med hele sit budget ved
		 * siden af det, der allerede er faktureret.
		 */
		$jobRows = $wpdb->get_results(
			"SELECT j.contact_id, j.lead_id, SUM(j.budget_minor) AS amount
			   FROM {$jobs} j
			   JOIN {$contacts} c ON c.id = j.contact_id AND c.company_id = j.company_id
			  WHERE j.company_id = 1
			    AND j.budget_minor > 0
			    AND c.excluded_from_figures = 0
			    AND NOT EXISTS (
			        SELECT 1 FROM {$invoices} i
			         WHERE i.company_id = 1
			           AND i.status IN ('finalized','booked','sent','paid')
			           AND ( i.job_id = j.id OR ( j.lead_id IS NOT NULL AND i.lead_id = j.lead_id ) )
			    )
			  GROUP BY j.contact_id, j.lead_id",
			ARRAY_A
		) ?: array();

		foreach ( $jobRows as $row ) {
			$leadId = (int) ( $row['lead_id'] ?? 0 );
			if ( $leadId > 0 && isset( $invoiced['jobless'][ $leadId ] ) ) {
				continue;
			}
			$contactId = (int) $row['contact_id'];
			$byContact[ $contactId ] = ( $byContact[ $contactId ] ?? 0 ) + (int) $row['amount'];
			if ( $leadId > 0 ) {
				$leadsWithJobValue[ $leadId ] = true;
			}
		}

		/*
		 * Estimatet staar i henvendelsens krypterede felter og kan derfor ikke
		 * laegges sammen i SQL - raekkerne aabnes én ad gangen. Kun vundne
		 * henvendelser: et estimat paa noget, der endnu ikke er vundet, er et
		 * tilbud, ikke noget kunden har liggende.
		 */
		$leadRows = $wpdb->get_results(
			"SELECT l.id, l.contact_id, l.details_cipher
			   FROM {$leads} l
			   JOIN {$contacts} c ON c.id = l.contact_id AND c.company_id = l.company_id
			  WHERE l.company_id = 1
			    AND l.status = 'won'
			    AND c.excluded_from_figures = 0
			    AND NOT EXISTS (
			        SELECT 1 FROM {$invoices} i
			         WHERE i.company_id = 1
			           AND i.status IN ('finalized','booked','sent','paid')
			           AND i.lead_id = l.id
			    )",
			ARRAY_A
		) ?: array();

		foreach ( $leadRows as $row ) {
			$leadId = (int) $row['id'];
			if ( isset( $leadsWithJobValue[ $leadId ] ) || isset( $invoiced['any'][ $leadId ] ) ) {
				continue;
			}
			$estimate = $this->estimate( (string) $row['details_cipher'] );
			if ( $estimate <= 0 ) {
				continue;
			}
			$contactId = (int) $row['contact_id'];
			$byContact[ $contactId ] = ( $byContact[ $contactId ] ?? 0 ) + $estimate;
		}

		self::$memo = $byContact;

		return $byContact;
	}

	/**
	 * Henvendelser, der har en faktura paa sig - i to udgaver.
	 *
	 * Samme tre trin som rapporten: bilagets eget henvendelses-id, henvendelsen
	 * paa dets opgave, og ellers kundens senest vundne henvendelse foer
	 * bilagets dato. Reglen selv ligger i LeadAttribution, saa der er ét sted
	 * at rette den.
	 *
	 * "any" er alle bilag. Den bruges til estimatet paa henvendelsen: er der
	 * sendt en regning paa henvendelsen, er dens estimat ikke laengere noget,
	 * kunden har liggende.
	 *
	 * "jobless" er kun de bilag, der ikke selv naevner en opgave. Den bruges
	 * til opgavebudgetterne, og forskellen er hele pointen: naevner fakturaen
	 * en opgave, har den betalt for den opgave - ikke for kundens andre. Én
	 * kunde her har to opgaver paa samme henvendelse, en vaskehal og et
	 * salgskontor; fakturaen for salgskontoret lukkede ogsaa vaskehallen, og
	 * 43.250 kr. planlagt arbejde forsvandt ud af tallene. Et bilag uden
	 * opgave kan derimod godt vaere regningen for henvendelsens opgave - der
	 * er ingen anden maade at naa den - og skal stadig lukke den.
	 *
	 * @return array{any:array<int,true>,jobless:array<int,true>}
	 */
	private function invoicedLeads(): array {
		global $wpdb;

		$leads    = $wpdb->prefix . 'nimble_ltc_leads';
		$invoices = $wpdb->prefix . 'nimble_ltc_invoices';
		$jobs     = $wpdb->prefix . 'nimble_ltc_jobs';

		$wonByContact = array();
		$won = $wpdb->get_results(
			"SELECT id,contact_id,won_at FROM {$leads}
			  WHERE company_id=1 AND status='won' AND won_at IS NOT NULL
			  ORDER BY won_at,id",
			ARRAY_A
		) ?: array();
		foreach ( $won as $row ) {
			$wonByContact[ (int) $row['contact_id'] ][] = $row;
		}

		$rows = $wpdb->get_results(
			"SELECT i.contact_id, i.lead_id, i.job_id, j.lead_id AS job_lead_id,
			        COALESCE(i.booked_at,i.created_at) AS doc_at
			   FROM {$invoices} i
			   LEFT JOIN {$jobs} j ON j.id = i.job_id AND j.company_id = 1
			  WHERE i.company_id = 1 AND i.status IN ('finalized','booked','sent','paid')",
			ARRAY_A
		) ?: array();

		$invoiced = array( 'any' => array(), 'jobless' => array() );
		foreach ( $rows as $row ) {
			$leadId = (int) ( $row['lead_id'] ?? 0 ) ?: (int) ( $row['job_lead_id'] ?? 0 );
			if ( $leadId <= 0 ) {
				$leadId = LeadAttribution::leadForDocument(
					$wonByContact[ (int) $row['contact_id'] ] ?? array(),
					(string) $row['doc_at']
				);
			}
			if ( $leadId <= 0 ) {
				continue;
			}
			$invoiced['any'][ $leadId ] = true;
			if ( (int) ( $row['job_id'] ?? 0 ) < 1 ) {
				$invoiced['jobless'][ $leadId ] = true;
			}
		}

		return $invoiced;
	}

	/**
	 * Estimatet paa en henvendelse.
	 *
	 * En blob, der ikke kan laeses, er nul vaerd her. En kundeliste maa ikke
	 * fejle, fordi én raekkes noegle er flyttet.
	 */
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

	/** Efter en opgave, henvendelse eller faktura har aendret sig i denne request. */
	public static function forget(): void {
		self::$memo = null;
	}
}
