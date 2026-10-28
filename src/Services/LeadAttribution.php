<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Hvilken henvendelse et bilag hører til.
 *
 * Reglen har hidtil ligget som en privat metode inde i rapporten. Den skal nu
 * også bruges af diagnostikken, og to kopier af den samme regel ville før eller
 * siden give to forskellige svar paa det samme spoergsmaal. Derfor ét sted.
 *
 * Rækkefølgen er:
 *
 *   1. Bilagets eget henvendelses-id, naar det har et.
 *   2. Henvendelsen paa den opgave bilaget peger paa.
 *   3. Kundens senest vundne henvendelse foer bilagets dato.
 *
 * De to foerste er dokumenterede relationer. Den tredje er et kvalificeret gæt,
 * og den er markeret som saadan i METHOD_FALLBACK, saa en rapport kan vise hvor
 * mange af dens tal der hviler paa gæt frem for paa koblinger.
 *
 * Navne, e-mail og telefon indgaar ikke. En oekonomisk relation maa ikke opstaa
 * af at to kunder hedder det samme.
 */
final class LeadAttribution {

	public const METHOD_DIRECT   = 'direct';
	public const METHOD_VIA_JOB  = 'via_job';
	public const METHOD_FALLBACK = 'fallback';
	public const METHOD_NONE     = 'none';

	/**
	 * Kundens senest vundne henvendelse foer bilagets dato.
	 *
	 * Intet valg er bedre end et forkert. Findes der ingen henvendelse, der var
	 * vundet da bilaget blev udstedt, henfoeres bilaget ikke - og tælles som
	 * ikke henfoert, hvor det kan ses.
	 *
	 * Det er rettelsen. Tidligere blev $chosen sat til den aeldste vundne
	 * henvendelse, foer loekken var begyndt. Var alle kundens henvendelser
	 * vundet efter bilaget, brodes loekken paa foerste gennemloeb, og metoden
	 * returnerede alligevel den foerste: en faktura fra marts kunne saaledes
	 * blive krediteret en henvendelse, der foerst blev vundet i maj. Omsætningen
	 * forsvandt ikke, men den laa paa det forkerte arbejde, og gennemsnittet pr.
	 * henvendelse blev regnet paa en sag, der endnu ikke fandtes.
	 *
	 * @param list<array{id:int|string,won_at:string}> $wonLeads Kundens vundne
	 *        henvendelser, sorteret stigende paa won_at.
	 * @param string $documentAt Bilagets dato.
	 */
	public static function leadForDocument( array $wonLeads, string $documentAt ): int {
		$chosen = 0;
		foreach ( $wonLeads as $lead ) {
			if ( $lead['won_at'] <= $documentAt ) {
				$chosen = (int) $lead['id'];
				continue;
			}
			break;
		}

		return $chosen;
	}

	/**
	 * Om et valg truffet af leadForDocument() hviler paa en henvendelse, der
	 * faktisk var vundet da bilaget blev udstedt.
	 *
	 * Diagnostikken bruger den til at skelne et sikkert fallback-valg fra et
	 * usikkert, uden at aendre hvad rapporten regner med. Et usikkert valg er
	 * præcis det, rettelsen vil lave om til "ikke henfoert".
	 *
	 * @param list<array{id:int|string,won_at:string}> $wonLeads
	 */
	public static function fallbackIsTimely( array $wonLeads, string $documentAt ): bool {
		foreach ( $wonLeads as $lead ) {
			if ( $lead['won_at'] <= $documentAt ) {
				return true;
			}
		}

		return false;
	}
}
