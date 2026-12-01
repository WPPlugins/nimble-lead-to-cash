<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Repositories\LeadRepository;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dette lag laeser pluginnets egne tabeller; der findes ingen kerne-API til dem.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- De eneste interpolerede fragmenter er afgraensnings-klausuler bygget af heltal samt tabelnavne fra $wpdb->prefix; alle vaerdier udefra bindes.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

/**
 * Fire tal, rapporten ikke kunne svare paa.
 *
 * Soejlerne sagde hvor mange henvendelser hver kanal gav. De sagde ikke hvad
 * de var vaerd, hvor laenge de var om at blive til noget, hvor laenge de laa
 * uroert - og heller ikke hvor meget af forretningen der kommer fra kunder,
 * der har koebt foer.
 *
 * 1. **Vaerdi pr. kanal.** En kanal blev bedoemt paa antal. Giver den ene otte
 *    smaa opgaver og den anden seks store, vender rangeringen, og det var der
 *    ikke ét felt i rapporten der kunne vise.
 * 2. **Salgstid.** Hele rapporten havde ét tidstal: betalingstid. Intet om
 *    hvor laenge et salg tager, og dermed intet om hvornaar pengene lander.
 * 3. **Svartid.** Hvor laenge en ny henvendelse ligger, foer nogen roerer den.
 * 4. **Gentagne kunder.** Hvor stor en del af det vundne der kommer fra nogen,
 *    der har koebt foer.
 *
 * Alle fire regnes paa de samme henvendelser som resten af rapporten: samme
 * salgsafgraensning, samme figur-afgraensning, samme adgangsafgraensning. En
 * ny opgoerelse, der talte et andet udsnit, ville give en uenighed mere.
 *
 * Medianer, ikke gennemsnit. Én sag, der laa et halvt aar, traekker et
 * gennemsnit helt skaevt, og det er ikke den typiske sag.
 */
final class BusinessInsights {

	/** Haendelsen ved oprettelsen taeller ikke som at nogen har roert den. */
	private const CREATED_EVENT = 'lead_created';

	/**
	 * @param array<int,array{ex_vat_minor:int,tier:string}> $wonValuePerLead Vaerdien pr. vundet henvendelse, som rapporten selv regnede den.
	 * @return array<string,mixed>
	 */
	public function get( string $start, string $end, array $wonValuePerLead ): array {
		$won = $this->wonLeads( $start, $end );

		return array(
			'channels' => $this->channels( $won, $wonValuePerLead ),
			'cycle'    => $this->cycle( $won ),
			'response' => $this->response( $start, $end ),
			'repeat'   => $this->repeatBusiness( $won, $wonValuePerLead ),
		);
	}

	/**
	 * Henvendelser vundet i perioden, med kanal og de to datoer.
	 *
	 * Samme udsnit som vaerdi-blokken: vundet i perioden efter won_at, ikke
	 * modtaget i den. Et salg hoerer til den maaned, det blev lukket.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function wonLeads( string $start, string $end ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, contact_id, source, medium, won_at, ' . LeadRepository::RECEIVED_AT_SQL . ' received
				   FROM %i
				  WHERE company_id = 1 AND status = \'won\' AND won_at IS NOT NULL
				    AND won_at BETWEEN %s AND %s'
				. AccessScope::clauseFor( 'leads' ) . SalesScope::leadClause() . FiguresScope::clause(),
				$wpdb->prefix . 'nimble_ltc_leads',
				$start,
				$end
			),
			ARRAY_A
		) ?: array();
	}

	/**
	 * Vaerdi og salgstid pr. kanal, paa noeglen kilde|medie.
	 *
	 * Noeglen er den samme, soejlerne bruger, saa skaermen kan laegge de to
	 * sammen til de samme kategorier. Regnede den her sine egne kategorier,
	 * kunne tabellen og soejlerne komme til at gruppere forskelligt.
	 *
	 * @param list<array<string,mixed>> $won
	 * @param array<int,array{ex_vat_minor:int,tier:string}> $values
	 * @return array<string,array{won:int,ex_vat_minor:int,cycle_days:float|null,cycle_count:int}>
	 */
	private function channels( array $won, array $values ): array {
		$ud = array();
		foreach ( $won as $row ) {
			$key = (string) $row['source'] . ( '' !== (string) ( $row['medium'] ?? '' ) ? '|' . (string) $row['medium'] : '' );
			$ud[ $key ] ??= array( 'won' => 0, 'ex_vat_minor' => 0, 'days' => array() );
			++$ud[ $key ]['won'];
			$ud[ $key ]['ex_vat_minor'] += (int) ( $values[ (int) $row['id'] ]['ex_vat_minor'] ?? 0 );

			$days = $this->daysBetween( (string) $row['received'], (string) $row['won_at'] );
			if ( null !== $days ) {
				$ud[ $key ]['days'][] = $days;
			}
		}

		foreach ( $ud as $key => $post ) {
			$days = $post['days'];
			sort( $days );
			$ud[ $key ]['cycle_days']  = $days === array() ? null : round( ReportMath::median( $days ), 1 );
			$ud[ $key ]['cycle_count'] = count( $days );
			unset( $ud[ $key ]['days'] );
		}

		return $ud;
	}

	/**
	 * Salgstiden for hele perioden.
	 *
	 * @param list<array<string,mixed>> $won
	 * @return array{median_days:float|null,count:int,longest_days:float|null}
	 */
	private function cycle( array $won ): array {
		$days = array();
		foreach ( $won as $row ) {
			$d = $this->daysBetween( (string) $row['received'], (string) $row['won_at'] );
			if ( null !== $d ) {
				$days[] = $d;
			}
		}
		sort( $days );

		return array(
			'median_days'  => $days === array() ? null : round( ReportMath::median( $days ), 1 ),
			'count'        => count( $days ),
			'longest_days' => $days === array() ? null : round( (float) end( $days ), 1 ),
		);
	}

	/**
	 * Hvor laenge en ny henvendelse laa, foer nogen roerte den.
	 *
	 * Den foerste haendelse paa henvendelsen, der ikke er oprettelsen selv.
	 * En statusaendring, en handling, en rettelse - alt taeller som at nogen
	 * har taget fat i den.
	 *
	 * Modtaget i perioden, ikke vundet: spoergsmaalet er hvor hurtigt der
	 * bliver svaret paa det, der kommer ind.
	 *
	 * `untouched` er dem, der stadig ligger uroert. De indgaar ikke i
	 * medianen - vi ved endnu ikke hvor laenge de kommer til at ligge - men
	 * et tal uden dem ville se for paent ud, saa de staar ved siden af.
	 *
	 * @return array{median_hours:float|null,count:int,untouched:int,within_day:int}
	 */
	private function response( string $start, string $end ): array {
		global $wpdb;

		$events   = $wpdb->prefix . 'nimble_ltc_events';
		$received = LeadRepository::RECEIVED_AT_SQL;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$received} received,
				        ( SELECT MIN( e.created_at ) FROM {$events} e
				           WHERE e.company_id = 1 AND e.entity_type = 'lead'
				             AND e.entity_id = l.id AND e.event_type <> %s ) touched
				   FROM %i l
				  WHERE l.company_id = 1 AND {$received} BETWEEN %s AND %s"
				. AccessScope::clauseFor( 'leads', 'l' ) . SalesScope::leadClause( 'l' ) . FiguresScope::clause( 'l' ),
				self::CREATED_EVENT,
				$wpdb->prefix . 'nimble_ltc_leads',
				$start,
				$end
			),
			ARRAY_A
		) ?: array();

		$hours     = array();
		$untouched = 0;
		$withinDay = 0;
		foreach ( $rows as $row ) {
			if ( null === $row['touched'] || '' === (string) $row['touched'] ) {
				++$untouched;
				continue;
			}
			$h = $this->hoursBetween( (string) $row['received'], (string) $row['touched'] );
			if ( null === $h ) {
				continue;
			}
			$hours[] = $h;
			if ( $h <= 24.0 ) {
				++$withinDay;
			}
		}
		sort( $hours );

		return array(
			'median_hours' => $hours === array() ? null : round( ReportMath::median( $hours ), 1 ),
			'count'        => count( $hours ),
			'untouched'    => $untouched,
			'within_day'   => $withinDay,
		);
	}

	/**
	 * Hvor meget af det vundne der kommer fra en kunde, der har koebt foer.
	 *
	 * "Foer" maales paa kunden, ikke paa perioden: en henvendelse er et
	 * gensalg, naar den samme kunde har en tidligere vundet henvendelse -
	 * ogsaa selv om den ligger aaret foer. Ellers ville en kunde, der koeber
	 * hvert efteraar, se ny ud hver gang.
	 *
	 * @param list<array<string,mixed>> $won
	 * @param array<int,array{ex_vat_minor:int,tier:string}> $values
	 * @return array{won:int,repeat_won:int,ex_vat_minor:int,repeat_ex_vat_minor:int,customers:int}
	 */
	private function repeatBusiness( array $won, array $values ): array {
		global $wpdb;

		$ids = array_map( static fn ( array $r ): int => (int) $r['id'], $won );
		if ( $ids === array() ) {
			return array( 'won' => 0, 'repeat_won' => 0, 'ex_vat_minor' => 0, 'repeat_ex_vat_minor' => 0, 'customers' => 0 );
		}

		$leads = $wpdb->prefix . 'nimble_ltc_leads';
		$ph    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		/* Tidligere vundne paa den samme kunde, foer denne blev vundet. */
		$tidligere = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id,
				        ( SELECT COUNT(*) FROM {$leads} p
				           WHERE p.company_id = 1 AND p.contact_id = l.contact_id
				             AND p.status = 'won' AND p.won_at IS NOT NULL AND p.won_at < l.won_at ) earlier
				   FROM {$leads} l
				  WHERE l.company_id = 1 AND l.id IN ({$ph})",
				...$ids
			),
			ARRAY_A
		) ?: array();

		$earlier = array();
		foreach ( $tidligere as $row ) {
			$earlier[ (int) $row['id'] ] = (int) $row['earlier'];
		}

		$total      = 0;
		$repeat     = 0;
		$totalMinor = 0;
		$repeatMinor = 0;
		$customers  = array();
		foreach ( $won as $row ) {
			$id    = (int) $row['id'];
			$minor = (int) ( $values[ $id ]['ex_vat_minor'] ?? 0 );
			++$total;
			$totalMinor += $minor;
			if ( ( $earlier[ $id ] ?? 0 ) > 0 ) {
				++$repeat;
				$repeatMinor              += $minor;
				$customers[ (int) $row['contact_id'] ] = true;
			}
		}

		return array(
			'won'                 => $total,
			'repeat_won'          => $repeat,
			'ex_vat_minor'        => $totalMinor,
			'repeat_ex_vat_minor' => $repeatMinor,
			'customers'           => count( $customers ),
		);
	}

	/** Hele dage mellem to tidspunkter, eller null naar de ikke kan laeses. */
	private function daysBetween( string $from, string $to ): ?float {
		$hours = $this->hoursBetween( $from, $to );

		return null === $hours ? null : round( $hours / 24, 2 );
	}

	/** Timer mellem to tidspunkter, aldrig negativt, eller null naar de ikke kan laeses. */
	private function hoursBetween( string $from, string $to ): ?float {
		$a = strtotime( $from . ' UTC' );
		$b = strtotime( $to . ' UTC' );
		if ( false === $a || false === $b ) {
			return null;
		}

		return max( 0.0, ( $b - $a ) / 3600 );
	}
}
