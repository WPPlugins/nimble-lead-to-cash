<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * The same telephone number, written the several ways people write it.
 *
 * A blind index is a hash, so it matches the exact characters it was built
 * from. "30266782" and "+4530266782" are the same telephone and two different
 * hashes, and a customer entered one way was invisible to a lookup made the
 * other way: the register grew a second card for somebody who was already in
 * it, and neither card knew about the other.
 *
 * What is stored does not change - existing indexes keep working and nothing
 * has to be rebuilt. Only the lookup widens: it asks for every spelling of the
 * number that means the same telephone, and takes whichever one is on file.
 *
 * The company's own country decides what a national number looks like. Without
 * a country, or with one this map does not know, nothing is added and matching
 * behaves exactly as it did before: a widening that cannot guess is a widening
 * that does nothing, which is the safe way round.
 */
final class PhoneIndex {

	/**
	 * Calling codes for the countries a self-hosted European business is
	 * plausibly in. Extend it with the nimble_ltc_country_calling_code filter
	 * rather than editing this list.
	 *
	 * @var array<string,string>
	 */
	private const CALLING_CODES = array(
		'AT' => '43',  'BE' => '32',  'BG' => '359', 'CH' => '41',  'CY' => '357',
		'CZ' => '420', 'DE' => '49',  'DK' => '45',  'EE' => '372', 'ES' => '34',
		'FI' => '358', 'FO' => '298', 'FR' => '33',  'GB' => '44',  'GL' => '299',
		'GR' => '30',  'HR' => '385', 'HU' => '36',  'IE' => '353', 'IS' => '354',
		'IT' => '39',  'LT' => '370', 'LU' => '352', 'LV' => '371', 'MT' => '356',
		'NL' => '31',  'NO' => '47',  'PL' => '48',  'PT' => '351', 'RO' => '40',
		'SE' => '46',  'SI' => '386', 'SK' => '421', 'TR' => '90',  'UA' => '380',
		'AU' => '61',  'CA' => '1',   'NZ' => '64',  'US' => '1',
	);

	private const MAX_SPELLINGS = 8;

	/**
	 * Every blind index worth asking for, for one telephone number.
	 *
	 * @return list<string>
	 */
	public static function candidates( Crypto $crypto, string $phone, string $country ): array {
		$indexes = array();
		foreach ( self::spellings( $phone, $country ) as $spelling ) {
			$index = $crypto->blindIndex( $spelling, 'phone' );
			if ( $index !== null ) {
				$indexes[] = $index;
			}
		}

		return array_values( array_unique( $indexes ) );
	}

	/**
	 * The spellings themselves, for a test to look at.
	 *
	 * @return list<string>
	 */
	public static function spellings( string $phone, string $country ): array {
		$raw = (string) preg_replace( '/[^0-9+]/', '', trim( $phone ) );
		if ( '' === $raw ) {
			return array();
		}

		$out    = array( $raw );
		$digits = ltrim( $raw, '+' );

		if ( $digits !== $raw && '' !== $digits ) {
			$out[] = $digits;
		}

		// 0045… is the same number as +45…
		if ( str_starts_with( $digits, '00' ) && strlen( $digits ) > 2 ) {
			$rest  = substr( $digits, 2 );
			$out[] = '+' . $rest;
			$out[] = $rest;
		}

		$code = self::callingCode( $country );
		if ( '' !== $code ) {
			foreach ( array( '+' . $code, '00' . $code, $code ) as $prefix ) {
				if ( str_starts_with( $raw, $prefix ) && strlen( $raw ) > strlen( $prefix ) ) {
					$national = substr( $raw, strlen( $prefix ) );
					$out[]    = $national;
					$out[]    = '+' . $code . $national;
					break;
				}
			}

			/*
			 * A number with no country code at all is read as a local one and
			 * also asked for with the company's own code in front. A number
			 * that already begins with the code is left alone here - the loop
			 * above has already produced its national form.
			 */
			if ( ! str_starts_with( $raw, '+' ) && ! str_starts_with( $digits, '00' ) && ! str_starts_with( $digits, $code ) ) {
				$out[] = '+' . $code . $digits;
				$out[] = $code . $digits;
			}
		}

		$out = array_values( array_unique( array_filter( $out, static fn ( string $v ): bool => '' !== $v && '+' !== $v ) ) );

		return array_slice( $out, 0, self::MAX_SPELLINGS );
	}

	private static function callingCode( string $country ): string {
		$country = strtoupper( trim( $country ) );
		if ( '' === $country ) {
			return '';
		}

		$code = (string) apply_filters(
			'nimble_ltc_country_calling_code',
			self::CALLING_CODES[ $country ] ?? '',
			$country
		);

		return (string) preg_replace( '/\D/', '', $code );
	}
}
