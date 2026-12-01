<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dette lag laeser pluginnets egne tabeller; der findes ingen kerne-API til dem.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tabelnavne kommer fra $wpdb->prefix; der indgaar ingen vaerdier udefra.

/**
 * Hvad kunden har liggende, som der endnu ikke er sendt en regning paa.
 *
 * Reglerne er besluttet 16-11-2026, efter at "Samlet opgavevaerdi" paa
 * rapporten ikke kunne afstemmes med nogen anden skaerm i appen:
 *
 *   1. Afsluttet opgave  -> kun fakturaen. Budgettet taeller ingenting.
 *   2. Aaben opgave      -> det stoerste af budget og faktureret.
 *   3. Annulleret opgave -> nul. Arbejdet bliver ikke til noget.
 *   4. Ingen opgave      -> estimatet paa henvendelsen, samme regel som 2.
 *   5. Afsluttet kunde   -> kun det fakturerede, uanset alt ovenstaaende.
 *
 * Det der returneres er **resten** - det der skal laegges til det fakturerede
 * for at naa kundens samlede vaerdi. Selve regnereglen staar i ReportMath, saa
 * den kan proeves uden en database under sig.
 *
 * Aldrig baade budget og estimat paa samme henvendelse. Et estimat og et
 * opgavebudget er to gaet paa det samme arbejde, ikke to stykker arbejde.
 *
 * Og det er gaet: ingen af tallene er en pris, kunden har skrevet under paa.
 * Derfor hedder feltet "estimeret" og ikke "aftalt".
 *
 * Kontakter, der er holdt ude af tallene, er ogsaa holdt ude her. Ellers kunne
 * proevebilag paa en testkontakt staa i en total, rapporten ikke taeller med -
 * og to skaerme, der skulle vise det samme, viste to tal.
 */
final class UninvoicedValue {

	/** Opgavestatusser der ikke laengere er arbejde. Samme liste som JobRepository::openJobsForContact(). */
	private const LUKKET = "'completed','cancelled'";

	/** Bilagsstatusser der taeller som faktureret. Samme som kundelistens "Faktureret netto". */
	private const BOGFOERT = "'finalized','booked','sent','paid'";

	/** @var array<int,array{budget:int,estimate:int,total:int}>|null Memoiseret for requesten. */
	private static ?array $memo = null;

	public function __construct( private readonly Crypto $crypto ) {}

	/**
	 * Beloeb i oere pr. kontakt-id.
	 *
	 * @return array<int,int>
	 */
	public function byContact(): array {
		return array_map(
			static fn ( array $post ): int => $post['total'],
			$this->detailsByContact()
		);
	}

	/**
	 * Aftalt arbejde, der ikke er faktureret: beloeb og antal opgaver.
	 *
	 * Budget-delen alene, uden estimaterne. Et budget staar paa en opgave, der
	 * findes, og det er dét, der er aftalt; et estimat er et tal, nogen skoennede
	 * paa en henvendelse, og hoerer ikke under et kort, der hedder "aftalt".
	 *
	 * Det afgoerende: opgaverne grupperes paa COALESCE(lead_id,0), saa en opgave
	 * UDEN henvendelse taeller med. Rapportens egen restopgoerelse gjorde det
	 * ikke - den byggede paa henvendelser vundet i perioden, og en opgave til
	 * 20.400 kr. uden henvendelse bag sig var derfor usynlig. Staar der et aftalt
	 * beloeb paa en opgave, taeller det, og der skal ikke en henvendelse til.
	 *
	 * @return array{minor:int,jobs:int}
	 */
	public function agreedJobWork(): array {
		global $wpdb;

		/*
		 * Beloeb og antal skal komme fra den samme opgoerelse.
		 *
		 * Foerst taltes opgaver med et budget over nul i en forespoergsel for
		 * sig. Det gav 8, mens beloebet daekkede 9: én opgave har intet
		 * budget og faar sin vaerdi af registreret tid gange timeprisen, saa
		 * den var med i summen og ude af taellingen. To tal om det samme, og
		 * kun det ene kunne efterproeves.
		 */
		$minor = 0;
		$count = 0;
		foreach ( $this->detailsByContact() as $post ) {
			$minor += (int) $post['budget'];
			$count += (int) ( $post['jobs'] ?? 0 );
		}

		return array( 'minor' => max( 0, $minor ), 'jobs' => $count );
	}

	/**
	 * Det samme, delt op efter hvor tallet kommer fra.
	 *
	 * Kundelisten viser de to hver for sig, fordi de ikke er lige meget vaerd:
	 * et budget er skrevet paa en opgave, der findes, og et estimat er et tal
	 * nogen skoennede paa en henvendelse. Et kort, der lagde dem sammen uden at
	 * sige hvad der var hvad, kunne ikke efterproeves.
	 *
	 * `jobs` er antallet af opgaver bag beloebet, saa et kort kan vise de to
	 * sammen uden at de kan komme til at sige hver sit.
	 *
	 * @return array<int,array{budget:int,estimate:int,total:int,jobs:int}>
	 */
	public function detailsByContact(): array {
		if ( self::$memo !== null ) {
			return self::$memo;
		}

		global $wpdb;

		$jobs     = $wpdb->prefix . 'nimble_ltc_jobs';
		$leads    = $wpdb->prefix . 'nimble_ltc_leads';
		$contacts = $wpdb->prefix . 'nimble_ltc_contacts';

		$lukket = self::LUKKET;

		/*
		 * Kun kunder, der stadig er i gang.
		 *
		 * At lukke en kunde betyder "der kommer ikke mere", og saa er budgetter
		 * og estimater paa hende historie. Reglen staar her og ikke kun som en
		 * spaerring ved lukningen, fordi der ligger kunder i basen fra foer
		 * spaerringen fandtes.
		 */
		$aktive = "c.excluded_from_figures = 0 AND c.engagement_status <> 'completed'";

		/* Opgavebudgetter pr. henvendelse. Afsluttede og annullerede taeller nul,
		   men opgaven taelles stadig med i job_count: den har afloest estimatet
		   paa henvendelsen, og et lukket stykke arbejde maa ikke faa estimatet
		   til at dukke op igen. */
		$jobRows = $wpdb->get_results(
			"SELECT j.contact_id, COALESCE(j.lead_id,0) AS lead_id,
			        /*
			         * Samme regel som ReportMath::jobValueMinor(): budgettet
			         * vinder, og timeprisen gange den registrerede tid traeder
			         * til, hvor der ikke er noget budget. Skrevet i SQL her,
			         * fordi summen laegges i databasen - proeven paa reglen
			         * staar paa ReportMath, hvor den kan koeres uden en.
			         */
			        SUM(CASE WHEN j.status NOT IN ({$lukket})
			                 THEN (CASE WHEN j.budget_minor > 0 THEN j.budget_minor
			                            ELSE ROUND(j.actual_minutes * j.hourly_rate_minor / 60) END)
			                 ELSE 0 END) AS open_budget,
			        COUNT(*) AS job_count
			   FROM {$jobs} j
			   JOIN {$contacts} c ON c.id = j.contact_id AND c.company_id = j.company_id
			  WHERE j.company_id = 1 AND {$aktive}
			  GROUP BY j.contact_id, COALESCE(j.lead_id,0)",
			ARRAY_A
		) ?: array();

		/* Vundne henvendelser med deres estimat. Kun vundne: et estimat paa noget
		   der endnu ikke er vundet, er et tilbud, ikke noget kunden har liggende. */
		$leadRows = $wpdb->get_results(
			"SELECT l.id, l.contact_id, l.details_cipher
			   FROM {$leads} l
			   JOIN {$contacts} c ON c.id = l.contact_id AND c.company_id = l.company_id
			  WHERE l.company_id = 1 AND l.status = 'won' AND {$aktive}",
			ARRAY_A
		) ?: array();

		$billed = $this->billedAgainstOpenWork();

		/** @var array<int,array<int,array{budget:int,jobs:int,estimate:int}>> $grupper */
		$grupper = array();
		foreach ( $jobRows as $row ) {
			$grupper[ (int) $row['contact_id'] ][ (int) $row['lead_id'] ] = array(
				'budget'   => max( 0, (int) $row['open_budget'] ),
				'jobs'     => (int) $row['job_count'],
				'estimate' => 0,
			);
		}
		foreach ( $leadRows as $row ) {
			$contactId = (int) $row['contact_id'];
			$leadId    = (int) $row['id'];
			$grupper[ $contactId ][ $leadId ] ??= array( 'budget' => 0, 'jobs' => 0, 'estimate' => 0 );
			$grupper[ $contactId ][ $leadId ]['estimate'] = $this->estimate( (string) $row['details_cipher'] );
		}

		$byContact = array();
		foreach ( $grupper as $contactId => $leadGrupper ) {
			foreach ( $leadGrupper as $leadId => $gruppe ) {
				$post = ReportMath::uninvoicedForLead(
					$gruppe['budget'],
					$gruppe['jobs'] > 0,
					$gruppe['estimate'],
					(int) ( $billed[ $leadId ] ?? 0 )
				);
				if ( $post['total'] <= 0 ) {
					continue;
				}
				$byContact[ $contactId ] ??= array( 'budget' => 0, 'estimate' => 0, 'total' => 0, 'jobs' => 0 );
				$byContact[ $contactId ]['budget']   += $post['budget'];
				$byContact[ $contactId ]['estimate'] += $post['estimate'];
				$byContact[ $contactId ]['total']    += $post['total'];
				/* Kun opgaver, der faktisk baerer noget af beloebet. */
				$byContact[ $contactId ]['jobs']     += $post['budget'] > 0 ? (int) $gruppe['jobs'] : 0;
			}
		}

		self::$memo = $byContact;

		return $byContact;
	}

	/**
	 * Hvad der allerede er faktureret af det arbejde, der stadig er aabent.
	 *
	 * To slags bilag taeller med, og ét goer ikke.
	 *
	 * Med: bilag uden opgave. De kan godt vaere regningen for henvendelsens
	 * arbejde - der er ingen anden maade at naa det - og skal traekke fra.
	 *
	 * Med: bilag der peger paa en opgave, der stadig er aaben. En delbetaling
	 * paa en opgave, der koerer, er betalt af netop det budget. Uden den her
	 * blev arbejdet talt to gange - én gang som omsaetning og én gang som
	 * forventning - og det var en fejl, jeg selv lagde ind, da jeg skrev
	 * reglen om.
	 *
	 * Ikke med: bilag der peger paa en afsluttet eller annulleret opgave. De
	 * har betalt for den opgave, og en lukket opgave er kun sin faktura vaerd.
	 * Lod man dem traekke fra, aad de et andet, aabent budget paa samme
	 * henvendelse. Én kunde her har to opgaver paa samme henvendelse, en
	 * vaskehal og et salgskontor; lod man salgskontorets faktura traekke fra
	 * begge, forsvandt 43.250 kr. planlagt arbejde.
	 *
	 * Gruppen et bilag traekker fra i, er den opgaven hoerer til - og har det
	 * ingen opgave, den henvendelse bilaget hoerer til. Henvendelsen findes med
	 * samme trin som rapporten: bilagets eget henvendelses-id, og ellers
	 * kundens senest vundne henvendelse foer bilagets dato. Reglen selv ligger
	 * i LeadAttribution, saa der er ét sted at rette den.
	 *
	 * Kreditnotaer er negative raekker i den samme tabel og traekker fra af sig
	 * selv - praecis som kundelistens "Faktureret netto" goer det.
	 *
	 * @return array<int,int>
	 */
	private function billedAgainstOpenWork(): array {
		global $wpdb;

		$leads    = $wpdb->prefix . 'nimble_ltc_leads';
		$invoices = $wpdb->prefix . 'nimble_ltc_invoices';
		$bogfoert = self::BOGFOERT;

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

		$jobs   = $wpdb->prefix . 'nimble_ltc_jobs';
		$lukket = self::LUKKET;

		$rows = $wpdb->get_results(
			"SELECT i.contact_id, i.lead_id, i.subtotal_minor,
			        COALESCE(i.booked_at,i.created_at) AS doc_at,
			        COALESCE(i.job_id,0) AS job_id,
			        COALESCE(j.lead_id,0) AS job_lead_id
			   FROM {$invoices} i
			   LEFT JOIN {$jobs} j ON j.id = i.job_id AND j.company_id = i.company_id
			  WHERE i.company_id = 1 AND i.status IN ({$bogfoert})
			    AND ( COALESCE(i.job_id,0) < 1 OR j.status NOT IN ({$lukket}) )",
			ARRAY_A
		) ?: array();

		$billed = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['job_id'] > 0 ) {
				/* Bilaget peger paa en aaben opgave: det traekker fra i den
				   gruppe, opgaven selv hoerer til - ogsaa hvis opgaven slet
				   ingen henvendelse har, hvor gruppen er noeglen nul. */
				$billed[ (int) $row['job_lead_id'] ] = ( $billed[ (int) $row['job_lead_id'] ] ?? 0 ) + (int) $row['subtotal_minor'];
				continue;
			}
			$leadId = (int) ( $row['lead_id'] ?? 0 );
			if ( $leadId <= 0 ) {
				$leadId = LeadAttribution::leadForDocument(
					$wonByContact[ (int) $row['contact_id'] ] ?? array(),
					(string) $row['doc_at']
				);
			}
			if ( $leadId <= 0 ) {
				continue;
			}
			$billed[ $leadId ] = ( $billed[ $leadId ] ?? 0 ) + (int) $row['subtotal_minor'];
		}

		return $billed;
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
