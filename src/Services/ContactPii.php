<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Normalises the encrypted contact payload.
 *
 * Contact details live as a JSON blob inside `pii_cipher`, so new fields need
 * no schema change. The trade-off is that nothing in the database enforces
 * shape, which is what this class is for: every read and every write passes
 * through {@see self::normalize()}, so callers can rely on the full field set
 * being present and consistent no matter how old the stored record is.
 *
 * Two derivations matter:
 *
 * - `name` is the display name used by the customer list, invoices and PDFs.
 *   For a company it is the company name, so renaming a company renames it
 *   everywhere. Records written before customer types existed keep their
 *   original `name`, and the company name is back-filled from it.
 * - Addresses are stored both split (street/postcode/city/country) and as the
 *   composed free-text field the older code paths still read. Whichever side
 *   the caller supplies, the other is derived, so no data is lost while both
 *   representations are in use.
 */
final class ContactPii {

	public const TYPE_PRIVATE = 'private';
	public const TYPE_COMPANY = 'company';

	/** Address field groups: prefix => composed field name. */
	private const ADDRESS_GROUPS = array(
		'work'    => 'work_address',
		'billing' => 'billing_address',
	);

	/**
	 * Every field the encrypted payload may carry, in a stable order.
	 *
	 * @return list<string>
	 */
	public static function fields(): array {
		$fields = array( 'customer_type', 'name', 'company_name', 'cvr', 'contact_person', 'email', 'phone', 'sms_consent', 'sms_consent_at' );
		foreach ( self::ADDRESS_GROUPS as $prefix => $composed ) {
			$fields[] = $composed;
			$fields[] = $prefix . '_street';
			$fields[] = $prefix . '_postcode';
			$fields[] = $prefix . '_city';
			$fields[] = $prefix . '_country';
		}
		return $fields;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,string>
	 */
	public static function normalize( array $data ): array {
		if ( ! isset( $data['phone'] ) && isset( $data['Phone'] ) ) {
			$data['phone'] = $data['Phone'];
		}

		$companyName   = sanitize_text_field( (string) ( $data['company_name'] ?? '' ) );
		$name          = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		$contactPerson = sanitize_text_field( (string) ( $data['contact_person'] ?? '' ) );
		$vatNumber     = self::sanitizeVatNumber( (string) ( $data['cvr'] ?? '' ) );
		$type          = self::resolveType( $data, $companyName, $vatNumber, $name );

		if ( $type === self::TYPE_COMPANY ) {
			// A record written before company fields existed carries the
			// company in `name`; adopt it rather than leaving the field blank.
			if ( $companyName === '' ) {
				$companyName = $name;
			}
			$name = $companyName;
		} elseif ( $name === '' && $contactPerson !== '' ) {
			$name = $contactPerson;
		}

		$clean = array(
			'customer_type'  => $type,
			'name'           => $name,
			'company_name'   => $type === self::TYPE_COMPANY ? $companyName : '',
			'cvr'            => $type === self::TYPE_COMPANY ? $vatNumber : '',
			'contact_person' => $type === self::TYPE_COMPANY ? $contactPerson : '',
			'email'          => sanitize_email( (string) ( $data['email'] ?? '' ) ),
			'phone'          => self::joinPhoneDigits( (string) ( $data['phone'] ?? '' ) ),
			'sms_consent'    => self::normalizeSmsConsent( $data['sms_consent'] ?? null ),
			'sms_consent_at' => sanitize_text_field( (string) ( $data['sms_consent_at'] ?? '' ) ),
		);

		foreach ( self::ADDRESS_GROUPS as $prefix => $composed ) {
			$clean += self::normalizeAddress( $data, $prefix, $composed );
		}

		return $clean;
	}

	/**
	 * Decides whether a record is a company.
	 *
	 * An explicit choice always wins. Without one — every record written before
	 * the field existed — the presence of company data decides, and failing
	 * that the legal-form suffix in the name, so an existing "… ApS" is not
	 * silently demoted to a private individual.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function resolveType( array $data, string $companyName, string $vatNumber, string $name ): string {
		$explicit = strtolower( trim( (string) ( $data['customer_type'] ?? '' ) ) );
		if ( $explicit === self::TYPE_COMPANY || $explicit === self::TYPE_PRIVATE ) {
			return $explicit;
		}
		if ( $companyName !== '' || $vatNumber !== '' ) {
			return self::TYPE_COMPANY;
		}
		return self::looksLikeCompany( $name ) ? self::TYPE_COMPANY : self::TYPE_PRIVATE;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,string>
	 */
	public const SMS_CONSENT_NONE          = 'none';
	public const SMS_CONSENT_TRANSACTIONAL = 'transactional';
	public const SMS_CONSENT_ALL           = 'all';

	/**
	 * What this contact has agreed to receive by text message.
	 *
	 * A record written before the field existed has no value. It is read as
	 * transactional, which is the decision taken on 14-10-2026: a reminder or a
	 * status message about work the customer asked for is part of the agreement,
	 * not marketing. Anything unrecognised reads as none, so a typo withdraws
	 * permission rather than granting it.
	 */
	public static function normalizeSmsConsent( mixed $raw ): string {
		if ( $raw === null || $raw === '' ) {
			return self::SMS_CONSENT_TRANSACTIONAL;
		}
		$value = sanitize_key( (string) $raw );

		return in_array( $value, array( self::SMS_CONSENT_NONE, self::SMS_CONSENT_TRANSACTIONAL, self::SMS_CONSENT_ALL ), true )
			? $value
			: self::SMS_CONSENT_NONE;
	}

	/**
	 * The telephone number as one run of digits.
	 *
	 * The numbers were written the way they are read aloud: "60 21 31 65",
	 * "6021-3165", "+45 60 21 31 65". Three of the 43 contacts on the first
	 * account stand that way, and nothing that compares text can find them
	 * from the bare digits - neither the search field nor another system the
	 * number is handed to.
	 *
	 * normalizePhone() below says it deliberately does not write the number
	 * back, because rewriting somebody's own spelling on an unrelated save is
	 * a change nobody asked for. That was right until the owner asked for it:
	 * the field now takes digits only, and the spelling is no longer the
	 * customer's to keep. Normalising here rather than in a migration means
	 * the stored numbers read as joined digits from the first page load,
	 * because every read passes through this class too.
	 *
	 * A leading + survives. It is not punctuation: normalizePhone() reads it
	 * to tell a foreign number from a Danish one, and without it a Dutch
	 * number would be read as a national one and never reach the gateway.
	 */
	private static function joinPhoneDigits( string $raw ): string {
		$trimmed = trim( sanitize_text_field( $raw ) );
		if ( $trimmed === '' ) {
			return '';
		}

		$international = str_starts_with( $trimmed, '+' );
		$digits        = (string) preg_replace( '/[^0-9]/', '', $trimmed );
		if ( $digits === '' ) {
			return '';
		}

		return ( $international ? '+' : '' ) . $digits;
	}

	/**
	 * A telephone number as a gateway needs it, or null when it cannot be read.
	 *
	 * The stored numbers are whatever someone typed: "12 34 56 78",
	 * "0045 12345678", "+45 12 34 56 78" and "12345678" all sit in the same
	 * column. This reads them; it deliberately does not write them back, because
	 * rewriting a customer's own spelling on an unrelated save is a change
	 * nobody asked for.
	 *
	 * Only the Danish default is implemented. A number that already carries a
	 * country code is kept as it is, so a foreign number survives untouched.
	 */
	public static function normalizePhone( string $raw, string $defaultRegion = 'DK' ): ?string {
		$trimmed = trim( $raw );
		if ( $trimmed === '' ) {
			return null;
		}

		$international = str_starts_with( $trimmed, '+' ) || str_starts_with( preg_replace( '/\D/', '', $trimmed ) ?? '', '00' );
		$digits        = preg_replace( '/\D/', '', $trimmed ) ?? '';

		if ( $digits === '' ) {
			return null;
		}
		if ( str_starts_with( $digits, '00' ) ) {
			$digits        = substr( $digits, 2 );
			$international = true;
		}

		if ( $international ) {
			// Between the shortest and longest numbers E.164 allows.
			return strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ? '+' . $digits : null;
		}

		if ( strtoupper( $defaultRegion ) !== 'DK' ) {
			return null;
		}

		// A Danish number is eight digits. Ten beginning 45 is the country code
		// written without a plus, which is common enough to accept.
		if ( strlen( $digits ) === 10 && str_starts_with( $digits, '45' ) ) {
			$digits = substr( $digits, 2 );
		}

		return strlen( $digits ) === 8 && $digits[0] !== '0' ? '+45' . $digits : null;
	}

	private static function normalizeAddress( array $data, string $prefix, string $composedKey ): array {
		$street   = sanitize_text_field( (string) ( $data[ $prefix . '_street' ] ?? '' ) );
		$postcode = sanitize_text_field( (string) ( $data[ $prefix . '_postcode' ] ?? '' ) );
		$city     = sanitize_text_field( (string) ( $data[ $prefix . '_city' ] ?? '' ) );
		$country  = self::sanitizeCountry( (string) ( $data[ $prefix . '_country' ] ?? '' ) );
		$composed = sanitize_textarea_field( (string) ( $data[ $composedKey ] ?? '' ) );

		$hasParts = $street !== '' || $postcode !== '' || $city !== '';

		if ( $hasParts ) {
			/*
			 * Rebuild the free text only when the parts actually say something
			 * different. Normalising happens on read as well as on write, and an
			 * address carries lines this class cannot place — a c/o line, a floor,
			 * a country — which end up in the street. Rebuilding unconditionally
			 * would reorder them on the first save after the upgrade.
			 */
			$fromComposed = $composed !== '' ? self::parseAddress( $composed ) : null;
			$unchanged    = $fromComposed !== null
				&& $fromComposed['street'] === $street
				&& $fromComposed['postcode'] === $postcode
				&& $fromComposed['city'] === $city;
			if ( ! $unchanged ) {
				$composed = self::composeAddress( $street, $postcode, $city );
			}
		} elseif ( $composed !== '' ) {
			// Only free text survives on records written before the split. Split
			// it on read so the new fields are populated without a migration.
			$parsed   = self::parseAddress( $composed );
			$street   = $parsed['street'];
			$postcode = $parsed['postcode'];
			$city     = $parsed['city'];
		}

		return array(
			$composedKey             => $composed,
			$prefix . '_street'      => $street,
			$prefix . '_postcode'    => $postcode,
			$prefix . '_city'        => $city,
			$prefix . '_country'     => $country,
		);
	}

	public static function composeAddress( string $street, string $postcode, string $city ): string {
		$locality = trim( $postcode . ' ' . $city );
		$lines    = array_values( array_filter( array( trim( $street ), $locality ), static fn( string $line ): bool => $line !== '' ) );
		return implode( "\n", $lines );
	}

	/**
	 * Splits a free-text address into street, postcode and city.
	 *
	 * Recognises the postcode/city line by shape rather than by position, so it
	 * copes with the orders in use across Europe: a leading numeric postcode
	 * ("2000 Frederiksberg", "DK-2000 Frederiksberg", "75008 Paris"), a trailing
	 * one ("London EC1A 1BB", "Stockholm 111 20") and alphanumeric formats.
	 * Everything it cannot place stays in the street, so nothing is dropped.
	 *
	 * @return array{street:string,postcode:string,city:string}
	 */
	public static function parseAddress( string $address ): array {
		$lines = array_values(
			array_filter(
				array_map( 'trim', preg_split( '/\r\n|\r|\n|,/', $address ) ?: array() ),
				static fn( string $line ): bool => $line !== ''
			)
		);

		$postcode = '';
		$city     = '';

		// Two passes, because a leading numeric postcode is unambiguous while a
		// trailing one is not: "Keizersgracht 100" would otherwise be read as
		// city + postcode before "1015 CX Amsterdam" is ever considered.
		foreach ( $lines as $index => $line ) {
			$candidate = preg_replace( '/^[A-Z]{1,2}-(?=\d)/u', '', $line ) ?? $line;

			// "2000 Frederiksberg" / "75008 Paris" / "1015 CX Amsterdam"
			if ( preg_match( '/^(\d{3,6}(?:\s?[A-Z]{2})?)\s+(\D.*)$/u', $candidate, $m ) === 1 ) {
				$postcode = trim( $m[1] );
				$city     = trim( $m[2] );
				unset( $lines[ $index ] );
				break;
			}
		}

		if ( $postcode === '' ) {
			foreach ( $lines as $index => $line ) {
				// "Stockholm 111 20" / "London EC1A 1BB". The postcode half must
				// be at least five characters or carry a space, so a house
				// number ("Keizersgracht 100") is not mistaken for one.
				if ( preg_match( '/^(\D+?)\s+([A-Z0-9][A-Z0-9\s]{3,9})$/u', $line, $m ) !== 1 ) {
					continue;
				}
				$candidate = trim( $m[2] );
				if ( preg_match( '/\d/', $candidate ) !== 1 ) {
					continue;
				}
				// A trailing postcode is only recognisable when it is split
				// ("111 20") or mixes letters and digits ("EC1A 1BB"). A plain
				// number is a house number: "Postboks 12345", "Skovvej 45678".
				if ( ! str_contains( $candidate, ' ' ) && preg_match( '/^[0-9]+$/', $candidate ) === 1 ) {
					continue;
				}
				$city     = trim( $m[1] );
				$postcode = $candidate;
				unset( $lines[ $index ] );
				break;
			}
		}

		return array(
			'street'   => mb_substr( implode( ', ', $lines ), 0, 255 ),
			'postcode' => mb_substr( $postcode, 0, 20 ),
			'city'     => mb_substr( $city, 0, 100 ),
		);
	}

	/** Upper-cased alphanumerics, which is what every VAT authority expects. */
	public static function sanitizeVatNumber( string $value ): string {
		$clean = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $value ) );
		return mb_substr( $clean, 0, 20 );
	}

	/** Two-letter ISO 3166-1 country code, or an empty string. */
	public static function sanitizeCountry( string $value ): string {
		$clean = strtoupper( (string) preg_replace( '/[^A-Za-z]/', '', $value ) );
		return strlen( $clean ) === 2 ? $clean : '';
	}

	/** Recognises a legal-form suffix, used only to classify legacy records. */
	public static function looksLikeCompany( string $name ): bool {
		$name = trim( $name );
		if ( $name === '' ) {
			return false;
		}
		return preg_match( '/(^|\W)(a\/s|ap\.?s|ivs|i\/s|k\/s|p\/s|s\.m\.b\.a|smba|amba|fmba|ltd|limited|llc|l\.l\.c|inc|corp|gmbh|bv|b\.v|nv|n\.v|sarl|s\.a\.r\.l|sas|srl|s\.r\.l|spa|s\.p\.a|plc|pty|oyj)\W*$/iu', $name ) === 1;
	}

	/**
	 * The name to print on documents and show in lists.
	 *
	 * @param array<string,mixed> $pii
	 */
	public static function displayName( array $pii ): string {
		$company = trim( (string) ( $pii['company_name'] ?? '' ) );
		if ( $company !== '' ) {
			return $company;
		}
		$name = trim( (string) ( $pii['name'] ?? '' ) );
		return $name !== '' ? $name : trim( (string) ( $pii['contact_person'] ?? '' ) );
	}

	/**
	 * The recipient block for an invoice or quote: company, "att." line, address
	 * and tax number, with blanks dropped.
	 *
	 * @param array<string,mixed> $pii
	 * @return list<string>
	 */
	public static function documentRecipientLines( array $pii, string $addressKey = 'billing_address', string $attentionLabel = 'Att.', string $taxIdLabel = '' ): array {
		$lines = array( self::displayName( $pii ) );

		$contactPerson = trim( (string) ( $pii['contact_person'] ?? '' ) );
		if ( $contactPerson !== '' && $contactPerson !== self::displayName( $pii ) ) {
			$lines[] = trim( $attentionLabel . ' ' . $contactPerson );
		}

		$address = trim( (string) ( $pii[ $addressKey ] ?? '' ) );
		foreach ( preg_split( '/\r\n|\r|\n/', $address ) ?: array() as $line ) {
			$lines[] = trim( (string) $line );
		}

		$vatNumber = trim( (string) ( $pii['cvr'] ?? '' ) );
		if ( $vatNumber !== '' ) {
			$lines[] = trim( ( $taxIdLabel !== '' ? $taxIdLabel : 'VAT' ) . ' ' . $vatNumber );
		}

		return array_values( array_filter( $lines, static fn( string $line ): bool => $line !== '' ) );
	}
}
