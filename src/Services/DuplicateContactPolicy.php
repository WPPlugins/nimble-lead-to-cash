<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Hvornår en ny henvendelse på en kendt kontakt skal stoppes og bekræftes.
 *
 * Advarslen fandtes i forvejen, men den kiggede kun efter en etableret
 * **kunde**. En prospect - en kontakt, der har henvendt sig, men endnu ikke er
 * vundet - gik lige igennem. Det er præcis dér, dubletten opstår: to ens
 * henvendelser med et døgn imellem, oprettet af den samme person, der ikke kan
 * huske den første. Den gik ubemærket ind, og først da nogen talte de vundne
 * henvendelser op, stod navnet to gange.
 *
 * Reglen er derfor to ting, ikke én:
 *
 *   kunde          som før. En manuel henvendelse på en etableret kunde er
 *                  næsten altid et uheld, uanset hvad kunden ellers har.
 *   åben opgave    kontakten har en henvendelse, der ikke er lukket. Så er der
 *                  noget i gang, og nummer to er sandsynligvis den samme sag
 *                  skrevet ind igen.
 *
 * Og lige så vigtigt: en kontakt, hvis henvendelser alle er tabt eller
 * afvist, giver **ingen** advarsel. Der er en ny sag, og at spørge hver gang
 * ville gøre bekræftelsen til noget man klikker væk uden at læse - og så
 * fanger den heller ikke den dublet, den er sat i verden for.
 *
 * Beslutningen står her alene, uden SQL, så den kan prøves for sig.
 */
final class DuplicateContactPolicy {

	/** Kontakten er allerede en etableret kunde. */
	public const KIND_CUSTOMER = 'customer';

	/** Kontakten har en henvendelse, der stadig er i gang. */
	public const KIND_OPEN_ENQUIRY = 'open_enquiry';

	/**
	 * De statusser, der lukker en henvendelse.
	 *
	 * Bemærk at 'won' ikke står her. En vundet henvendelse er ikke lukket i
	 * denne forstand - den er blevet til arbejde, og endnu en henvendelse på
	 * den samme kontakt er stadig værd at standse op ved.
	 */
	public const CLOSED_STATUSES = array( 'lost', 'not_relevant' );

	/**
	 * @param string             $contactStatus Kontaktens egen status, fx 'customer' eller 'prospect'.
	 * @param list<string>       $leadStatuses  Statussen på kontaktens henvendelser, de arkiverede udeladt.
	 * @return string|null Arten af dublet, eller null når der intet er at advare om.
	 */
	public static function kindFor( string $contactStatus, array $leadStatuses ): ?string {
		if ( 'customer' === $contactStatus ) {
			return self::KIND_CUSTOMER;
		}
		foreach ( $leadStatuses as $status ) {
			if ( ! in_array( (string) $status, self::CLOSED_STATUSES, true ) ) {
				return self::KIND_OPEN_ENQUIRY;
			}
		}
		return null;
	}
}
