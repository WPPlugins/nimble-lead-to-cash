<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Localization;

/**
 * Keeps language and economic defaults together.
 *
 * English is the product's source language. Selecting Danish deliberately
 * switches the full Danish economic profile, not merely the visible labels.
 */
final class EconomicProfile {

	public const ENGLISH = 'en_US';
	public const DANISH  = 'da_DK';

	/** @return list<string> */
	public static function supportedLocales(): array {
		return array( self::ENGLISH, self::DANISH );
	}

	public static function sanitizeLocale( mixed $locale ): string {
		$locale = (string) $locale;
		return in_array( $locale, self::supportedLocales(), true ) ? $locale : self::ENGLISH;
	}

	/** @return array<string,mixed> */
	public static function defaults( string $locale ): array {
		$locale = self::sanitizeLocale( $locale );
		if ( $locale === self::DANISH ) {
			return array(
				'locale'           => self::DANISH,
				'currency'         => 'DKK',
				'vat_rates'        => array( 0, 25 ),
				'default_vat_rate' => 25,
				'tax_id_label'     => 'CVR',
				'country'          => 'DK',
				'quote_prefix'     => 'TIL',
				'invoice_prefix'   => 'FAK',
				'date_locale'      => 'da-DK',
			);
		}

		return array(
			'locale'           => self::ENGLISH,
			'currency'         => 'EUR',
			'vat_rates'        => array( 0, 5, 10, 20, 25 ),
			'default_vat_rate' => 0,
			'tax_id_label'     => 'Tax ID',
			'country'          => '',
			'quote_prefix'     => 'QUO',
			'invoice_prefix'   => 'INV',
			'date_locale'      => 'en-GB',
		);
	}

	/** @return list<int> */
	public static function sanitizeVatRates( mixed $rates, string $locale ): array {
		if ( ! is_array( $rates ) ) {
			return self::defaults( $locale )['vat_rates'];
		}
		$clean = array();
		foreach ( $rates as $rate ) {
			$rate = (int) $rate;
			if ( $rate >= 0 && $rate <= 100 && ! in_array( $rate, $clean, true ) ) {
				$clean[] = $rate;
			}
		}
		sort( $clean );
		return $clean !== array() ? $clean : self::defaults( $locale )['vat_rates'];
	}
}
