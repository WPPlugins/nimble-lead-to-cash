<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * Kunder, der ikke skal tælles med i tallene.
 *
 * En testkunde er en rigtig kunde for regnskabet: fakturaen er udstedt,
 * betalt og bogført, og den må ikke forsvinde derfra. Men i omsætning,
 * konverteringsrate og antal betalinger siger den ingenting - den siger kun,
 * at nogen prøvede systemet af. To sandheder, ikke én, og det er derfor det
 * her findes som et filter på tallene frem for som en sletning.
 *
 * Bygget som SalesScope: der gives et AND-fragment, aldrig SQL udefra. Er
 * ingen kunde markeret, er fragmentet tomt, og hver eneste forespørgsel ser
 * ud præcis som før. Det er med vilje - de fleste installationer kommer
 * aldrig til at bruge det her.
 *
 * Bevidst IKKE brugt til:
 * - regnskabssynkronisering og afstemning mod Dinero. Bilagene findes i
 *   regnskabet, og skjules de i den ene ende af sammenligningen, opstår der
 *   en difference, ingen kan lukke.
 * - arbejdstællere: antal åbne henvendelser, forfaldne opfølgninger, ubetalte
 *   fakturaer. Arbejdet er udført, og at skjule det ville være en dyrere
 *   slags løgn.
 */
final class FiguresScope {

	/** @var list<int>|null Slås op én gang pr. request. */
	private static ?array $memo = null;

	/**
	 * Et AND-fragment til en WHERE, eller en tom streng når intet er undtaget.
	 *
	 * Fragmentet bærer ingen pladsholdere, så det er sikkert i en sætning, der
	 * prepares bagefter. Ids kommer fra databasen som heltal og kan ikke bære
	 * andet.
	 *
	 * @param string $alias Tabelalias, fx 'i'. Tom for en forespørgsel uden alias.
	 * @param string $column Kolonnen med kontaktens id. Næsten altid contact_id.
	 */
	/**
	 * Samme invariant som AccessScope::sqlIn(): kun heltal kommer med.
	 *
	 * excluded() henter id'er fra databasen, kører dem gennem intval() og
	 * kasserer alt, der ikke er større end nul. Alias og kolonne er konstanter
	 * i koden på hvert kaldested. Derfor er der intet at binde, og derfor
	 * melder kodetjekket den som ubeskyttet, uden at den er det.
	 */
	public static function clause( string $alias = '', string $column = 'contact_id' ): string {
		$ids = self::excluded();
		if ( $ids === array() ) {
			return '';
		}
		$prefix = '' === $alias ? '' : $alias . '.';
		return ' AND ( ' . $prefix . $column . ' IS NULL OR ' . $prefix . $column . ' NOT IN (' . implode( ',', $ids ) . ') )';
	}

	/** Om en enkelt kunde er undtaget. Til PHP-siden, hvor der ikke er SQL. */
	public static function excludes( int $contactId ): bool {
		return $contactId > 0 && in_array( $contactId, self::excluded(), true );
	}

	/** @return list<int> */
	public static function excluded(): array {
		if ( self::$memo !== null ) {
			return self::$memo;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_contacts';
		$rows  = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i WHERE company_id=1 AND excluded_from_figures=1', $table )
		);
		self::$memo = array_values(
			array_filter(
				array_map( 'intval', is_array( $rows ) ? $rows : array() ),
				static fn ( int $id ): bool => $id > 0
			)
		);
		return self::$memo;
	}

	/** Efter en ændring af flaget. Ellers ville resten af requesten se det gamle. */
	public static function forget(): void {
		self::$memo = null;
	}
}
