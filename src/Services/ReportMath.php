<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * The report's arithmetic, with no database under it.
 *
 * It lives apart from ReportRepository for one reason: the repository cannot be
 * run without WordPress and a populated schema, so every sum inside it was
 * only ever checked by looking at a finished CSV. That is how a figure can be
 * wrong for months - it looks plausible, and nothing ever disagrees with it.
 *
 * Everything here is a pure function of its arguments. tools/check/report-math.php
 * runs them against fixed inputs, including the awkward ones: empty sets,
 * single days, and rows sitting exactly on the first and last day of a period.
 */
final class ReportMath {

	/**
	 * How many days a period covers, counting both ends.
	 *
	 * Both ends, because a report from the first to the last of January covers
	 * January - not January minus a day. An enquiry on either date is inside
	 * the period, so both dates are days the period was there for.
	 */
	public static function inclusiveDays( string $from, string $to ): int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ) {
			return 0;
		}
		$a = strtotime( $from . ' 12:00:00 UTC' );
		$b = strtotime( $to . ' 12:00:00 UTC' );
		if ( false === $a || false === $b || $b < $a ) {
			return 0;
		}

		return (int) round( ( $b - $a ) / 86400 ) + 1;
	}

	/**
	 * A count per month and per week over a given number of days.
	 *
	 * 30.437 is the mean length of a month across a four-year cycle. A month is
	 * not a unit of time, so a monthly rate is always a convention; this is the
	 * convention, stated once here rather than spelled out at each call site.
	 *
	 * Nothing is reported for a period shorter than four weeks. Three days of
	 * enquiries multiplied up to a month is arithmetic, not information, and a
	 * confident-looking number is worse than an absent one.
	 *
	 * @return array{days:int,per_day:float,per_month:float,per_week:float,reliable:bool}
	 */
	public static function rate( int $count, int $days ): array {
		$perDay = $days > 0 ? $count / $days : 0.0;

		return array(
			'days'      => $days,
			'per_day'   => $perDay,
			'per_month' => round( $perDay * 30.437, 1 ),
			'per_week'  => round( $perDay * 7, 1 ),
			'reliable'  => $days >= 28,
		);
	}

	/**
	 * The three groups a won enquiry can be in, and only one of them.
	 *
	 * The old report had no such split. It showed "invoiced", "won but not yet
	 * invoiced" and "no invoice and no quote", and the middle one counted any
	 * enquiry whose agreed amount exceeded what had been billed - including the
	 * invoiced ones that were only billed in part. Three groups summing to more
	 * than the whole is not a rounding problem; it is two different questions
	 * printed as if they were one.
	 *
	 * What is left to bill is a real figure and it is still reported - as an
	 * amount, on its own line, where it cannot be read as a fourth group.
	 *
	 * @param array<int,array{billed:int,agreed:int,has_invoice:bool}> $leads Keyed by lead id.
	 * @return array{invoiced:list<int>,priced:list<int>,unpriced:list<int>,backlog_minor:int,backlog_lead_ids:list<int>}
	 */
	public static function wonGroups( array $leads ): array {
		$invoiced = array();
		$priced   = array();
		$unpriced = array();
		$backlog  = 0;
		$backlogIds = array();

		foreach ( $leads as $id => $lead ) {
			$billed = (int) $lead['billed'];
			$agreed = (int) $lead['agreed'];
			$hasBill = (bool) $lead['has_invoice'];

			// Only enquiries with no invoice at all. What has been realised
			// always wins: once an invoice exists it IS the value, and what
			// was agreed beforehand stops counting - higher or lower. An
			// invoiced enquiry therefore never appears here, however much of
			// the agreed amount is still unbilled. The rest shows up as what
			// it is the day it is invoiced.
			if ( ! $hasBill && $agreed > 0 ) {
				$backlog   += $agreed;
				$backlogIds[] = (int) $id;
			}

			if ( $hasBill ) {
				$invoiced[] = (int) $id;
			} elseif ( $agreed > 0 ) {
				$priced[] = (int) $id;
			} else {
				$unpriced[] = (int) $id;
			}
		}

		return array(
			'invoiced'         => $invoiced,
			'priced'           => $priced,
			'unpriced'         => $unpriced,
			'backlog_minor'    => $backlog,
			'backlog_lead_ids' => $backlogIds,
		);
	}

	/**
	 * What the won enquiries that have a known value are worth.
	 *
	 * Known means billed, or agreed in a quote, or budgeted on a job. An
	 * enquiry with none of those has no value here and is counted as such
	 * rather than being given an average to stand in for it: a guess entered
	 * into a total stops being visible as a guess.
	 *
	 * Per enquiry: the invoiced amount when there is an invoice, and the
	 * agreed amount only when there is none. What has been realised always
	 * wins. Taking the larger of the two - as this did - let a budget nobody
	 * ever billed outrank the invoice that settled the job, and that is a
	 * guess beating a fact.
	 *
	 * @param array<int,array{billed:int,agreed:int,has_invoice:bool}> $leads
	 * @return array{known_count:int,unknown_count:int,total_minor:int,average_minor:int,median_minor:int}
	 */
	public static function knownValue( array $leads ): array {
		$values = array();
		$unknown = 0;
		foreach ( $leads as $lead ) {
			$billed = (int) $lead['billed'];
			$agreed = (int) $lead['agreed'];
			/*
			 * Samme regel som vundet værdi: det aftalte tæller, og fakturaen
			 * kun når der er faktureret mere end aftalt.
			 *
			 * Stod der noget andet her, ville de to tal være uenige om den
			 * samme population - og det var netop dét, der sendte to
			 * forskellige beløb på skærmen for den samme måned.
			 */
			if ( $agreed > 0 && $agreed >= $billed ) {
				$values[] = $agreed;
				continue;
			}
			if ( (bool) $lead['has_invoice'] && $billed > 0 ) {
				$values[] = $billed;
				continue;
			}
			if ( $agreed > 0 ) {
				$values[] = $agreed;
				continue;
			}
			$unknown++;
		}
		sort( $values );
		$count = count( $values );
		$total = array_sum( $values );

		return array(
			'known_count'   => $count,
			'unknown_count' => $unknown,
			'total_minor'   => $total,
			'average_minor' => $count > 0 ? (int) round( $total / $count ) : 0,
			'median_minor'  => (int) round( self::median( $values ) ),
		);
	}

	/**
	 * Hvad en opgave er vaerd, foer nogen har sendt en regning.
	 *
	 * Budgettet vinder. Er der sat et, er det den pris, der er talt om, og et
	 * regnestykke paa forbrugt tid skal ikke skubbe den til side - heller ikke
	 * naar det bliver stoerre. Tim, 26-11-2026.
	 *
	 * Timeprisen traeder til, hvor der ikke er noget budget. Der er ellers
	 * ingenting: opgaven staar med en streg i oekonomikolonnen, selvom nogen
	 * har brugt to en halv time paa den.
	 *
	 * Regnestykket er oere pr. time gange minutter delt med tres, rundet til
	 * naermeste oere. Det staar her og ikke i SQL, fordi det er den slags, der
	 * skal kunne proeves uden en database under sig - og fordi
	 * opgavelisten og rapportens total skal laese det samme sted. To kopier af
	 * den samme regel er praecis det, der lod dem sige hver sit.
	 */
	public static function jobValueMinor( int $budgetMinor, int $actualMinutes, int $hourlyRateMinor ): int {
		if ( $budgetMinor > 0 ) {
			return $budgetMinor;
		}
		if ( $actualMinutes <= 0 || $hourlyRateMinor <= 0 ) {
			return 0;
		}

		return (int) round( $actualMinutes * $hourlyRateMinor / 60 );
	}

	/** Hvad den registrerede tid er vaerd i sig selv, uanset budgettet. */
	public static function timeValueMinor( int $actualMinutes, int $hourlyRateMinor ): int {
		if ( $actualMinutes <= 0 || $hourlyRateMinor <= 0 ) {
			return 0;
		}

		return (int) round( $actualMinutes * $hourlyRateMinor / 60 );
	}

	/**
	 * Hvad der staar paa en henvendelse uden at vaere faktureret.
	 *
	 * Reglerne er Tims, besluttet 16-11-2026, og de staar her fordi de er ren
	 * regning: en afsluttet opgave er kun sin faktura vaerd, en aaben opgave er
	 * det stoerste af sit budget og det fakturerede, en annulleret er nul, og
	 * har henvendelsen slet ingen opgave, gaelder estimatet paa samme maade.
	 *
	 * Det der returneres er **resten** - det der skal laegges til det
	 * fakturerede, ikke vaerdien selv. Det fakturerede staar allerede i sin
	 * egen kolonne, og "det stoerste af budget og faktureret" bliver derfor
	 * max(0, budget - faktureret). Ellers taelles den samme regning to gange.
	 *
	 * Kun bilag **uden** opgave traekker fra. Peger fakturaen paa en bestemt
	 * opgave, har den betalt for den opgave - ikke for kundens andre. Én kunde
	 * her har to opgaver paa samme henvendelse, en vaskehal og et salgskontor;
	 * lod man salgskontorets faktura traekke fra begge, forsvandt vaskehallens
	 * planlagte arbejde ud af tallene.
	 *
	 * Budget og estimat udelukker hinanden. De er to gaet paa det samme
	 * arbejde, ikke to stykker arbejde, og opgaven er det bedste af dem.
	 *
	 * @param int  $openBudget  Budgetter paa opgaver der hverken er afsluttede eller annullerede.
	 * @param bool $hasJob      Har henvendelsen overhovedet en opgave, uanset status.
	 * @param int  $estimate    Estimatet skrevet paa henvendelsen. Kun vundne henvendelser.
	 * @param int  $billedFree  Faktureret paa henvendelsen uden at bilaget naevner en opgave.
	 *
	 * @return array{budget:int,estimate:int,total:int}
	 */
	public static function uninvoicedForLead( int $openBudget, bool $hasJob, int $estimate, int $billedFree ): array {
		$budget = 0;
		$left   = 0;
		if ( $openBudget > 0 ) {
			$budget = max( 0, $openBudget - max( 0, $billedFree ) );
		} elseif ( ! $hasJob && $estimate > 0 ) {
			$left = max( 0, $estimate - max( 0, $billedFree ) );
		}

		return array( 'budget' => $budget, 'estimate' => $left, 'total' => $budget + $left );
	}

	/** @param list<int> $sorted Ascending. */
	public static function median( array $sorted ): float {
		$count = count( $sorted );
		if ( 0 === $count ) {
			return 0.0;
		}
		$middle = intdiv( $count, 2 );

		return 0 === $count % 2 ? ( $sorted[ $middle - 1 ] + $sorted[ $middle ] ) / 2 : (float) $sorted[ $middle ];
	}
}
