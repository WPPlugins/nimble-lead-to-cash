<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Looks a company up by its VAT number.
 *
 * Uses the European Commission's VIES service, which covers every EU member
 * state including Denmark, is free, and needs no account or API key — so it
 * works the same on a customer's site as it does here. Danish records come back
 * with the company name and a "street / postcode city" address, which is
 * exactly the shape {@see ContactPii::parseAddress()} expects.
 *
 * Some member states (Germany and Spain among them) deliberately withhold the
 * name and address and confirm only that the number is valid. That is a
 * successful lookup with nothing to fill in, not an error, and is reported as
 * such so the UI can say so instead of looking broken.
 */
final class VatRegistryLookup {

	private const ENDPOINT     = 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/%s/vat/%s';
	private const CACHE_PREFIX = 'nimble_ltc_vat_';
	private const CACHE_TTL          = 12 * HOUR_IN_SECONDS;
	/** A number can be registered at any time, so a "no" is held briefly. */
	private const NEGATIVE_CACHE_TTL = 10 * MINUTE_IN_SECONDS;
	private const TIMEOUT      = 8;

	/** Member states VIES can be asked about. */
	private const MEMBER_STATES = array(
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR',
		'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO',
		'SE', 'SI', 'SK', 'XI',
	);

	/**
	 * @return array{
	 *     found:bool,
	 *     valid:bool,
	 *     details_withheld:bool,
	 *     company_name:string,
	 *     street:string,
	 *     postcode:string,
	 *     city:string,
	 *     country:string,
	 *     vat_number:string,
	 *     error:string
	 * }
	 */
	public function lookup( string $vatNumber, string $countryHint = '' ): array {
		$split   = self::split( $vatNumber, $countryHint );
		$country = $split['country'];
		$number  = $split['number'];

		if ( $country === '' || $number === '' ) {
			return self::failure( __( 'Enter a country and a VAT number.', 'nimble-lead-to-cash' ), 'missing' );
		}

		if ( ! in_array( $country, self::MEMBER_STATES, true ) ) {
			return self::failure(
				sprintf(
					/* translators: %s: two-letter country code. */
					__( 'Automatic lookup is only available for EU VAT numbers, so %s has to be filled in by hand.', 'nimble-lead-to-cash' ),
					$country
				),
				'not_supported'
			);
		}

		$cacheKey = self::CACHE_PREFIX . md5( $country . $number );
		$cached   = get_transient( $cacheKey );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			sprintf( self::ENDPOINT, rawurlencode( $country ), rawurlencode( $number ) ),
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			// Not cached: the service being briefly unreachable should not stop
			// the next attempt a minute later.
			return self::failure( __( 'The VAT register could not be reached. Try again, or fill the fields in by hand.', 'nimble-lead-to-cash' ), 'unreachable' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status !== 200 ) {
			return self::failure( __( 'The VAT register returned an unexpected response. Try again later.', 'nimble-lead-to-cash' ), 'http_error' );
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return self::failure( __( 'The VAT register returned an unreadable response.', 'nimble-lead-to-cash' ), 'unreadable' );
		}

		$result = self::fromViesBody( $body, $country, $number );
		$result = self::suppleMedCvr( $result, $country, $number );
		set_transient( $cacheKey, $result, $result['valid'] ? self::CACHE_TTL : self::NEGATIVE_CACHE_TTL );

		return $result;
	}

	/**
	 * For danske numre: spørg CVR, når VIES ikke kender dem.
	 *
	 * "Ikke i EU's momsregister" er sandt om momsnummeret og siger intet om
	 * selskabet. Et ejendomsselskab med boligudlejning er momsfritaget og har
	 * aldrig haft et momsnummer, men står i CVR med navn og adresse som alle
	 * andre. Den forskel skal frem, for den afgør om der overhovedet er en
	 * kunde at skrive til - og om fakturaen skal have moms på.
	 *
	 * Navn og adresse udfyldes også fra CVR, så opslaget er lige så nyttigt
	 * for et momsfrit selskab som for et momsregistreret.
	 *
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private static function suppleMedCvr( array $result, string $country, string $number ): array {
		if ( 'DK' !== $country || ! empty( $result['valid'] ) ) {
			return $result;
		}

		$cvr = ( new CvrLookup() )->lookup( $number );
		if ( empty( $cvr['found'] ) ) {
			return $result;
		}

		$result['found']            = true;
		$result['cvr_found']        = true;
		$result['company_name']     = $cvr['company_name'];
		$result['street']           = $cvr['street'];
		$result['postcode']         = $cvr['postcode'];
		$result['city']             = $cvr['city'];
		$result['details_withheld'] = false;
		$result['vat_registered']   = false;
		$result['cvr']              = $cvr['cvr'];
		$result['error_code']       = $cvr['ceased'] ? 'cvr_ceased' : 'cvr_only';
		$result['error']            = $cvr['ceased']
			? __( 'The company is in the Danish CVR register but has ceased trading. Check before invoicing.', 'nimble-lead-to-cash' )
			: __( 'The company is in the Danish CVR register but is not registered for VAT. Name and address have been filled in; invoice without VAT only if that is actually agreed.', 'nimble-lead-to-cash' );

		return $result;
	}

	/**
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	private static function fromViesBody( array $body, string $country, string $number ): array {
		if ( ( $body['isValid'] ?? false ) !== true ) {
			return array(
				'found'            => true,
				'valid'            => false,
				'details_withheld' => false,
				'company_name'     => '',
				'street'           => '',
				'postcode'         => '',
				'city'             => '',
				'country'          => $country,
				'vat_number'       => $country . $number,
				'error'            => __( 'That VAT number is not registered in the EU VAT register.', 'nimble-lead-to-cash' ),
				'error_code'       => 'not_registered',
			);
		}

		$name    = self::cleanValue( (string) ( $body['name'] ?? '' ) );
		$address = self::cleanValue( (string) ( $body['address'] ?? '' ) );
		$parts   = ContactPii::parseAddress( $address );

		return array(
			'found'            => true,
			'valid'            => true,
			'details_withheld' => $name === '' && $address === '',
			'company_name'     => $name,
			'street'           => $parts['street'],
			'postcode'         => $parts['postcode'],
			'city'             => $parts['city'],
			'country'          => $country,
			'vat_number'       => $country . $number,
			'error'            => '',
			'error_code'       => '',
		);
	}

	/** VIES fills withheld fields with dashes rather than leaving them empty. */
	private static function cleanValue( string $value ): string {
		$value = trim( $value );
		return preg_match( '/^-+$/', $value ) === 1 ? '' : $value;
	}

	/**
	 * Separates the country prefix from the number itself.
	 *
	 * A Dane typing "46691849" means DK, so the hint fills in what the number
	 * does not say. Greece is EL in VIES but GR in ISO 3166, and Northern
	 * Ireland uses XI.
	 *
	 * @return array{country:string,number:string}
	 */
	public static function split( string $vatNumber, string $countryHint = '' ): array {
		$clean = ContactPii::sanitizeVatNumber( $vatNumber );
		$hint  = ContactPii::sanitizeCountry( $countryHint );
		$hint  = $hint === 'GR' ? 'EL' : $hint;

		$country = '';
		if ( preg_match( '/^([A-Z]{2})(.+)$/', $clean, $m ) === 1 && in_array( $m[1], self::MEMBER_STATES, true ) ) {
			$country = $m[1];
			$clean   = $m[2];
		} elseif ( $hint !== '' ) {
			$country = $hint;
		}

		return array(
			'country' => $country,
			'number'  => $clean,
		);
	}

	/** @return array<string,mixed> */
	private static function failure( string $message, string $code = 'error' ): array {
		return array(
			'found'            => false,
			'valid'            => false,
			'details_withheld' => false,
			'company_name'     => '',
			'street'           => '',
			'postcode'         => '',
			'city'             => '',
			'country'          => '',
			'vat_number'       => '',
			'error'            => $message,
			'error_code'       => $code,
		);
	}
}
