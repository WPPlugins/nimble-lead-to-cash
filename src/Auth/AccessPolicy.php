<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Auth;

use WP_User;

/**
 * Hvad en rolle må se — som data, ikke som if-sætninger.
 *
 * Indtil nu spurgte koden "er du konsulent?" og udledte resten. Det holder,
 * så længe der er tre indbyggede roller, og kun så længe. Skal en virksomhed
 * kunne lave sine egne roller, kan svaret ikke være et rollenavn spredt ud
 * over tredive filer: det skal være et sæt tilladelser, man kan slå op.
 *
 * Derfor spørger koden herfra og frem **hvad du må**, ikke **hvem du er**.
 * De tre indbyggede roller er de eneste, der svarer i dag. En egen rolle
 * bliver senere en række mere i tabellen nedenfor — ikke en ny gren.
 *
 * ## De to akser
 *
 * De er ikke det samme, og det er den hyppigste fejl at tro, at de er:
 *
 *  - **reach** — *hvilke poster* du kan nå. Enten hele virksomhedens arbejde
 *    eller kun det, der udtrykkeligt er tildelt dig. Håndhæves af
 *    {@see AccessScope}, der har gjort det siden konsulenten kom til.
 *  - **delete_records** — om du må *fjerne* en post, du kan nå. Ikke det
 *    samme som at måtte rette den: en tildelt bruger skal kunne arbejde på
 *    sine sager, og Tims regel 27-11-2026 er, at administratorens overblik
 *    altid er sandheden — så hun kan rette sit arbejde, men ikke fjerne
 *    det, overblikket er regnet på.
 *  - **depth** — *hvor meget af en post* du må se. Den findes endnu ikke i
 *    håndhævelsen, og alle tre roller står derfor på FULL. Den er med her,
 *    fordi den er på vej: en håndværker skal kunne se opgaven, adressen og
 *    sin egen tidsregistrering uden at se budgettet, timeprisen og fakturaen.
 *    Lægges aksen først ind, når den rolle skal bruges, skal alt det, der
 *    bygges indtil da, skrives om.
 *
 * ## Fail closed
 *
 * En ukendt rolle får det mest lukkede sæt, ikke det mest åbne. Det er samme
 * regel som {@see AccessScope::clauseFor()}, der svarer `1=0` på en enhed,
 * den ikke kender: et spørgsmål om adgang, man ikke kan besvare, besvares med
 * nej. Når roller en dag kommer fra en tabel, er det den regel, der afgør
 * hvad en halvt udfyldt række kan.
 */
final class AccessPolicy {

	/** Hele virksomhedens arbejde. */
	public const REACH_ALL = 'all';

	/** Kun det, der udtrykkeligt er tildelt. */
	public const REACH_GRANTED = 'granted';

	/** Hele posten, beløb og det hele. */
	public const DEPTH_FULL = 'full';

	/**
	 * Posten uden dens penge. Endnu ikke håndhævet nogen steder - ingen
	 * indbygget rolle bruger den. Se klassens hoved.
	 */
	public const DEPTH_NO_MONEY = 'no_money';

	/**
	 * Sættet pr. rolle.
	 *
	 * @return array<string,array{reach:string,depth:string,company_figures:bool,company_settings:bool,manage_access:bool,delete_records:bool}>
	 */
	private static function table(): array {
		return array(
			AccessRole::ADMIN      => array(
				'reach'            => self::REACH_ALL,
				'depth'            => self::DEPTH_FULL,
				'company_figures'  => true,
				'company_settings' => true,
				'manage_access'    => true,
				'delete_records'   => true,
			),
			AccessRole::USER       => array(
				'reach'            => self::REACH_ALL,
				'depth'            => self::DEPTH_FULL,
				'company_figures'  => true,
				'company_settings' => true,
				'manage_access'    => false,
				'delete_records'   => true,
			),
			/*
			 * Konsulenten ser virksomhedens tal - men kun sine egne. Det er
			 * ikke en modsigelse: company_figures siger, om rapporten
			 * overhovedet er hans, og reach afgør hvad der taelles med i den.
			 * Foer 27-11-2026 afviste rapportruten ham helt; en snaevret
			 * rapport er mere brugbar end en laast doer, og lige saa lukket.
			 */
			AccessRole::CONSULTANT => array(
				'reach'            => self::REACH_GRANTED,
				'depth'            => self::DEPTH_FULL,
				'company_figures'  => true,
				'company_settings' => false,
				'manage_access'    => false,
				'delete_records'   => false,
			),
		);
	}

	/** Det mest lukkede sæt. Svaret på en rolle, vi ikke kender. */
	private static function closed(): array {
		return array(
			'reach'            => self::REACH_GRANTED,
			'depth'            => self::DEPTH_NO_MONEY,
			'company_figures'  => false,
			'company_settings' => false,
			'manage_access'    => false,
			'delete_records'   => false,
		);
	}

	/**
	 * Tilladelserne for én bruger.
	 *
	 * @return array{reach:string,depth:string,company_figures:bool,company_settings:bool,manage_access:bool,delete_records:bool}
	 */
	public static function forUser( WP_User|int|null $user ): array {
		if ( null === $user ) {
			return self::closed();
		}

		return self::table()[ AccessRole::forUser( $user ) ] ?? self::closed();
	}

	/** Er denne brugers læsninger snævret til det, der er tildelt? */
	public static function reachIsNarrowed( WP_User|int|null $user ): bool {
		return self::REACH_GRANTED === self::forUser( $user )['reach'];
	}

	/** Må denne bruger se beløb på de poster, hun kan nå? */
	public static function seesMoney( WP_User|int|null $user ): bool {
		return self::DEPTH_FULL === self::forUser( $user )['depth'];
	}

	/** Må denne bruger åbne rapporten overhovedet - snævret eller ej? */
	public static function seesFigures( WP_User|int|null $user ): bool {
		return (bool) self::forUser( $user )['company_figures'];
	}

	/** Må denne bruger læse og skrive virksomhedens indstillinger? */
	public static function seesCompanySettings( WP_User|int|null $user ): bool {
		return (bool) self::forUser( $user )['company_settings'];
	}

	/**
	 * Må denne bruger fjerne poster, hun kan nå?
	 *
	 * Spørges af hver DELETE-rute. Det vigtige er, at svaret ikke afhænger af,
	 * om ruten *fandt* posten: to af ruterne sletter på et offentligt id alene,
	 * uden at efterprøve tildelingen, så den, der ikke må slette, skal afvises,
	 * før håndteringen får id'et at se.
	 */
	public static function deletesRecords( WP_User|int|null $user ): bool {
		return (bool) self::forUser( $user )['delete_records'];
	}

	/** Må denne bruger tildele adgang til andre? */
	public static function managesAccess( WP_User|int|null $user ): bool {
		return (bool) self::forUser( $user )['manage_access'];
	}

	/** Rollenavnene, som de kan vælges i dag. */
	public static function roles(): array {
		return array_keys( self::table() );
	}
}
