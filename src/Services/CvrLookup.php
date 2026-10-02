<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Slår et dansk selskab op i CVR.
 *
 * VIES kender kun momsregistrerede selskaber, og det er ikke det samme som at
 * findes. Et ejendomsselskab med boligudlejning er momsfritaget: det har et
 * CVR-nummer fra stiftelsen og får aldrig et momsnummer. Spørger man VIES om
 * det, får man "findes ikke" - hvilket er sandt om momsnummeret og forkert om
 * selskabet, og de to ting ligner hinanden til forveksling for den, der sidder
 * og skal skrive en faktura.
 *
 * CVR er registret over selskaberne og svarer på dem alle. Derfor spørges det
 * først for danske numre, og VIES bagefter om momsstatus.
 *
 * cvrapi.dk er valgt frem for Virks eget API, fordi det hverken koster noget
 * eller kræver en konto - samme krav som resten af opslagene her. Til gengæld
 * beder det om en User-Agent der siger hvem der spørger, og det er rimeligt.
 */
final class CvrLookup {

	private const ENDPOINT     = 'https://cvrapi.dk/api';
	private const CACHE_PREFIX = 'nimble_ltc_cvr_';
	private const CACHE_TTL    = 12 * HOUR_IN_SECONDS;
	private const MISS_TTL     = 10 * MINUTE_IN_SECONDS;
	private const TIMEOUT      = 8;

	/**
	 * @return array{
	 *     found:bool,company_name:string,street:string,postcode:string,
	 *     city:string,cvr:string,vat_registered:bool,ceased:bool,error:string
	 * }
	 */
	public function lookup( string $number ): array {
		$cvr = preg_replace( '/\D+/', '', $number ) ?? '';
		if ( strlen( $cvr ) !== 8 ) {
			return self::intet( __( 'A Danish CVR number has eight digits.', 'nimble-lead-to-cash' ) );
		}

		$cacheKey = self::CACHE_PREFIX . $cvr;
		$cached   = get_transient( $cacheKey );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'search'  => $cvr,
					'country' => 'dk',
				),
				self::ENDPOINT
			),
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array(
					'Accept' => 'application/json',
					// cvrapi.dk beder om at vide hvem der spørger, og afviser
					// anonyme kald. Værtsnavnet er det ærlige svar.
					'User-Agent' => 'Lead to Cash by NimblePlugins - ' . wp_parse_url( home_url(), PHP_URL_HOST ),
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::intet( __( 'The CVR register could not be reached.', 'nimble-lead-to-cash' ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) {
			$miss = self::intet( '' );
			set_transient( $cacheKey, $miss, self::MISS_TTL );
			return $miss;
		}
		if ( $status < 200 || $status > 299 ) {
			return self::intet( __( 'The CVR register returned an unexpected response.', 'nimble-lead-to-cash' ) );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || '' === trim( (string) ( $body['name'] ?? '' ) ) ) {
			return self::intet( '' );
		}

		$result = array(
			'found'          => true,
			'company_name'   => trim( (string) $body['name'] ),
			'street'         => trim( (string) ( $body['address'] ?? '' ) ),
			'postcode'       => trim( (string) ( $body['zipcode'] ?? '' ) ),
			'city'           => trim( (string) ( $body['city'] ?? '' ) ),
			'cvr'            => $cvr,
			// Feltet hedder vat og er nummeret, ikke et ja/nej. Er det tomt,
			// er selskabet ikke momsregistreret.
			'vat_registered' => '' !== trim( (string) ( $body['vat'] ?? '' ) ),
			'ceased'         => '' !== trim( (string) ( $body['enddate'] ?? '' ) ),
			'error'          => '',
		);
		set_transient( $cacheKey, $result, self::CACHE_TTL );

		return $result;
	}

	/** @return array<string,mixed> */
	private static function intet( string $error ): array {
		return array(
			'found'          => false,
			'company_name'   => '',
			'street'         => '',
			'postcode'       => '',
			'city'           => '',
			'cvr'            => '',
			'vat_registered' => false,
			'ceased'         => false,
			'error'          => $error,
		);
	}
}
