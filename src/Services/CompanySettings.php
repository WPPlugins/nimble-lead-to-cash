<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Localization\EconomicProfile;
use NimblePlugins\LeadToCash\Localization\Locale;

final class CompanySettings {

	/**
	 * Payment terms offered for invoices: net cash (due the same day) or a
	 * number of days. The company setting is the default for new invoices;
	 * every invoice keeps its own choice, and 'custom' means the due date was
	 * set by hand and must be left alone.
	 */
	public const PAYMENT_TERMS = array( 'cash', '3', '8', '14', '21', '30' );

	public const DEFAULT_PAYMENT_TERMS = '8';

	public static function sanitizePaymentTerms( mixed $value, bool $allowCustom = false ): string {
		$terms = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( $allowCustom && $terms === 'custom' ) {
			return 'custom';
		}
		return in_array( $terms, self::PAYMENT_TERMS, true ) ? $terms : self::DEFAULT_PAYMENT_TERMS;
	}

	/** Days to add to the invoice date; net cash is due immediately. */
	public static function paymentTermsDays( string $terms ): int {
		return ctype_digit( $terms ) ? (int) $terms : 0;
	}

	/**
	 * The number the first invoice takes.
	 *
	 * A business moving over from another system needs to continue its own
	 * numbering rather than restart at one. Used as a floor: once an invoice
	 * with a higher number exists, numbering simply carries on from there.
	 */
	public static function sanitizeStartNumber( mixed $value ): int {
		$raw = trim( (string) $value );
		// A negative value is not a smaller number here, it is nonsense; strip
		// the digits out of anything else so "no. 1002" still means 1002.
		if ( str_starts_with( $raw, '-' ) ) {
			return 1;
		}

		$number = (int) preg_replace( '/\D+/', '', $raw );
		return max( 1, min( 999999999, $number ) );
	}

	/** Characters kept from the written terms of trade. */
	public const MAX_TERMS_LENGTH = 20000;

	private const OPTION = 'nimble_ltc_company_settings';

	/** @return array<string,mixed> */
	/** Nok til husets egne beskeder; en liste laengere end det er en skuffe. */
	private const MAX_QUOTE_TEMPLATES = 10;

	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		/*
		 * The defaults follow the configured locale, not English.
		 *
		 * They are only reached for keys the user has never saved - which is
		 * every key added to the plugin after their last save. The payment
		 * reminder was one of those: a Danish company opened the setting and
		 * found an English letter to send to a Danish customer, with no way to
		 * tell that it was a default rather than something they had written.
		 */
		$locale = EconomicProfile::sanitizeLocale( $stored['locale'] ?? null );
		return $this->localisedMailTemplates( array_merge( $this->defaults( $locale ), $stored ), $locale );
	}

	/**
	 * Replaces a stored mail template that is still, word for word, the English
	 * default with the one for the configured locale.
	 *
	 * Saving the company settings writes every template, so a Danish company
	 * that saved once while a template was English keeps that English text
	 * forever, with nothing on screen to say it was never chosen. Only text
	 * identical to the shipped default is replaced - the moment a single
	 * character has been edited it is the user's writing, and it is left alone
	 * whatever language it is in.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	private function localisedMailTemplates( array $settings, string $locale ): array {
		if ( $locale === EconomicProfile::ENGLISH ) {
			return $settings;
		}

		$english = $this->mailDefaults( EconomicProfile::ENGLISH );
		$wanted  = $this->mailDefaults( $locale );
		foreach ( $english as $key => $default ) {
			if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) && $settings[ $key ] === $default ) {
				$settings[ $key ] = $wanted[ $key ];
			}
		}
		return $settings;
	}

	/** @param array<string,mixed> $raw @return array<string,mixed> */
	public function save( array $raw ): array {
		$current                 = $this->get();
		$locale                  = EconomicProfile::sanitizeLocale( $raw['locale'] ?? $current['locale'] );
		$localeChanged           = $locale !== ( $current['locale'] ?? EconomicProfile::ENGLISH );
		$economic                = EconomicProfile::defaults( $locale );
		$requestedDefaultVatRate = (int) ( $raw['default_vat_rate'] ?? $current['default_vat_rate'] );
		$defaultVatRate          = $locale === EconomicProfile::DANISH
			? (int) $economic['default_vat_rate']
			: $requestedDefaultVatRate;
		$requestedVatRates       = (array) ( $raw['vat_rates'] ?? $current['vat_rates'] );
		if ( $locale !== EconomicProfile::DANISH && ! in_array( $defaultVatRate, $requestedVatRates, true ) ) {
			$requestedVatRates[] = $defaultVatRate;
		}
		$vatRates = EconomicProfile::sanitizeVatRates(
			$locale === EconomicProfile::DANISH ? $economic['vat_rates'] : $requestedVatRates,
			$locale
		);
		if ( ! in_array( $defaultVatRate, $vatRates, true ) ) {
			$defaultVatRate = (int) $economic['default_vat_rate'];
		}
		$reminderEnabled = array_key_exists( 'payment_reminder_enabled', $raw )
			? ! empty( $raw['payment_reminder_enabled'] )
			: ! empty( $current['payment_reminder_enabled'] );
		$reminderWasEnabled = ! empty( $current['payment_reminder_enabled'] );
		$reminderEnabledAt = sanitize_text_field( (string) ( $current['payment_reminder_enabled_at'] ?? '' ) );
		if ( $reminderEnabled && ! $reminderWasEnabled ) {
			$reminderEnabledAt = current_time( 'mysql', true );
		} elseif ( ! $reminderEnabled ) {
			$reminderEnabledAt = '';
		}
		$reminderDays = max( 1, min( 30, (int) ( $raw['payment_reminder_days_after_due'] ?? $current['payment_reminder_days_after_due'] ?? 1 ) ) );

		/*
		 * What a MobilePay payment costs when it is entered by hand.
		 *
		 * A payment the MobilePay plugin captured carries its real fee, read
		 * from Vipps. One the customer sent to the MobilePay number never
		 * reaches any API, so nobody can look its fee up - but it still cost
		 * something, and leaving it out makes the net figure in the report too
		 * high and the fee coverage too low. The agreement's rate is the best
		 * available answer, so the dialog offers it and the person can correct
		 * it. A blank field keeps what is stored rather than reading as zero.
		 */
		$feePercentRaw = $raw['manual_mobilepay_fee_percent'] ?? null;
		$feePercent = is_numeric( $feePercentRaw )
			? (float) $feePercentRaw
			: (float) ( $current['manual_mobilepay_fee_percent'] ?? 0.99 );
		$feePercent = round( max( 0.0, min( 100.0, $feePercent ) ), 2 );

		/*
		 * Automatic review requests follow the same shape as the reminders,
		 * including the activation stamp: switching the feature on must not
		 * send a year of back-dated requests to customers who have long since
		 * moved on.
		 */
		$reviewAutoEnabled = array_key_exists( 'review_auto_enabled', $raw )
			? ! empty( $raw['review_auto_enabled'] )
			: ! empty( $current['review_auto_enabled'] );
		$reviewAutoWasEnabled = ! empty( $current['review_auto_enabled'] );
		$reviewAutoEnabledAt  = sanitize_text_field( (string) ( $current['review_auto_enabled_at'] ?? '' ) );
		if ( $reviewAutoEnabled && ! $reviewAutoWasEnabled ) {
			$reviewAutoEnabledAt = current_time( 'mysql', true );
		} elseif ( ! $reviewAutoEnabled ) {
			$reviewAutoEnabledAt = '';
		}
		/*
		 * Zero is a legitimate answer - ask on the day the invoice is paid - and
		 * that is exactly why an empty field cannot be cast to it. A number
		 * input always submits, so clearing it while editing something else
		 * would quietly turn "seven days" into "immediately".
		 */
		$reviewAutoDaysRaw = $raw['review_auto_days_after_paid'] ?? null;
		$reviewAutoDays = is_numeric( $reviewAutoDaysRaw )
			? (int) $reviewAutoDaysRaw
			: (int) ( $current['review_auto_days_after_paid'] ?? 7 );
		$reviewAutoDays = max( 0, min( 365, $reviewAutoDays ) );

		$next = array(
			'locale'              => $locale,
			'admin_locale'        => Locale::sanitizeChoice( $raw['admin_locale'] ?? $current['admin_locale'] ?? Locale::AUTO ),
			'default_responsible_user_id' => max( 0, (int) ( $raw['default_responsible_user_id'] ?? $current['default_responsible_user_id'] ?? 0 ) ),
			'currency'            => $this->sanitizeCurrency(
				$locale === EconomicProfile::DANISH
					? 'DKK'
					: ( $raw['currency'] ?? $current['currency'] )
			),
			'vat_rates'           => $vatRates,
			'default_vat_rate'    => $defaultVatRate,
			'tax_id_label'        => sanitize_text_field( (string) ( $localeChanged ? $economic['tax_id_label'] : ( $raw['tax_id_label'] ?? $current['tax_id_label'] ) ) ),
			'quote_prefix'        => $this->sanitizePrefix( $localeChanged ? $economic['quote_prefix'] : ( $raw['quote_prefix'] ?? $current['quote_prefix'] ) ),
			'invoice_prefix'      => $this->sanitizePrefix( $localeChanged ? $economic['invoice_prefix'] : ( $raw['invoice_prefix'] ?? $current['invoice_prefix'] ) ),
			'invoice_start_number' => self::sanitizeStartNumber( $raw['invoice_start_number'] ?? $current['invoice_start_number'] ?? 1 ),
			'date_locale'         => sanitize_text_field( (string) $economic['date_locale'] ),
			'display_name'        => sanitize_text_field( (string) ( $raw['display_name'] ?? $current['display_name'] ) ),
			'legal_name'          => sanitize_text_field( (string) ( $raw['legal_name'] ?? $current['legal_name'] ) ),
			'cvr'                 => $locale === EconomicProfile::DANISH
				? ( preg_replace( '/\D+/', '', (string) ( $raw['cvr'] ?? $current['cvr'] ) ) ?: '' )
				: substr( sanitize_text_field( (string) ( $raw['cvr'] ?? $current['cvr'] ) ), 0, 40 ),
			'address'             => sanitize_textarea_field( (string) ( $raw['address'] ?? $current['address'] ) ),
			/*
			 * The economic profile only supplies a country when the user did not
			 * state one: switching language must not silently discard a country
			 * chosen in the same save.
			 */
			'country'             => ContactPii::sanitizeCountry(
				(string) ( $raw['country'] ?? ( $localeChanged ? $economic['country'] : ( $current['country'] ?? '' ) ) )
			),
			'email'               => sanitize_email( (string) ( $raw['email'] ?? $current['email'] ) ),
			'phone'               => sanitize_text_field( (string) ( $raw['phone'] ?? $raw['Phone'] ?? $current['phone'] ?? $current['Phone'] ?? '' ) ),
			'logo_url'            => esc_url_raw( (string) ( $raw['logo_url'] ?? $current['logo_url'] ) ),
			'payment_text'        => sanitize_textarea_field( (string) ( $raw['payment_text'] ?? $current['payment_text'] ) ),
			'payment_terms'       => self::sanitizePaymentTerms( $raw['payment_terms'] ?? $current['payment_terms'] ?? self::DEFAULT_PAYMENT_TERMS ),
			'payment_reminder_enabled' => $reminderEnabled ? '1' : '0',
			'payment_reminder_enabled_at' => $reminderEnabledAt,
			'payment_reminder_days_after_due' => $reminderDays,
			'manual_mobilepay_fee_percent' => $feePercent,
			'payment_reminder_sender_account_id' => sanitize_key( (string) ( $raw['payment_reminder_sender_account_id'] ?? $current['payment_reminder_sender_account_id'] ?? '' ) ),
			'review_auto_enabled' => $reviewAutoEnabled ? '1' : '0',
			'review_auto_enabled_at' => $reviewAutoEnabledAt,
			'review_auto_days_after_paid' => $reviewAutoDays,
			'review_auto_sender_account_id' => sanitize_key( (string) ( $raw['review_auto_sender_account_id'] ?? $current['review_auto_sender_account_id'] ?? '' ) ),
			'daily_agenda_hour'              => max( 0, min( 23, (int) ( $raw['daily_agenda_hour'] ?? $current['daily_agenda_hour'] ?? 7 ) ) ),
			'daily_agenda_sender_account_id' => sanitize_key( (string) ( $raw['daily_agenda_sender_account_id'] ?? $current['daily_agenda_sender_account_id'] ?? '' ) ),
			'review_url_google'     => $this->sanitizeReviewUrl( $raw['review_url_google'] ?? $current['review_url_google'] ?? '' ),
			'review_url_trustpilot' => $this->sanitizeReviewUrl( $raw['review_url_trustpilot'] ?? $current['review_url_trustpilot'] ?? '' ),
			'payment_reminder_subject' => sanitize_text_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['payment_reminder_subject'] : ( $raw['payment_reminder_subject'] ?? $current['payment_reminder_subject'] ?? $this->mailDefaults( $locale )['payment_reminder_subject'] ) ) ),
			'payment_reminder_message' => sanitize_textarea_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['payment_reminder_message'] : ( $raw['payment_reminder_message'] ?? $current['payment_reminder_message'] ?? $this->mailDefaults( $locale )['payment_reminder_message'] ) ) ),
			'sender_name'         => sanitize_text_field( (string) ( $raw['sender_name'] ?? $current['sender_name'] ) ),
			'sender_email'        => sanitize_email( (string) ( $raw['sender_email'] ?? $current['sender_email'] ) ),
			'email_subject'       => sanitize_text_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['email_subject'] : ( $raw['email_subject'] ?? $current['email_subject'] ) ) ),
			'email_message'       => sanitize_textarea_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['email_message'] : ( $raw['email_message'] ?? $current['email_message'] ) ) ),
			'quote_email_subject' => sanitize_text_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['quote_email_subject'] : ( $raw['quote_email_subject'] ?? $current['quote_email_subject'] ) ) ),
			'quote_email_message' => sanitize_textarea_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['quote_email_message'] : ( $raw['quote_email_message'] ?? $current['quote_email_message'] ) ) ),
			/*
			 * De oevrige beskeder, et tilbud kan sendes med.
			 *
			 * Standarden ovenfor staar for sig: den bruges, naar ingen vaelger
			 * noget, og den findes i forvejen i hvert sprog. De her er husets
			 * egne - "kun filerne", "efter besoeget", "paamindelse" - og de
			 * foelger ikke sproget, fordi de er skrevet i haanden.
			 */
			'quote_email_templates' => $this->sanitizeQuoteTemplates(
				$raw['quote_email_templates'] ?? $current['quote_email_templates'] ?? array()
			),
			'review_email_subject' => sanitize_text_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['review_email_subject'] : ( $raw['review_email_subject'] ?? $current['review_email_subject'] ?? $this->mailDefaults( $locale )['review_email_subject'] ) ) ),
			'review_email_message' => sanitize_textarea_field( (string) ( $localeChanged ? $this->mailDefaults( $locale )['review_email_message'] : ( $raw['review_email_message'] ?? $current['review_email_message'] ?? $this->mailDefaults( $locale )['review_email_message'] ) ) ),
			/*
			 * Capped: the text is rendered to a PDF on every send, and an accidental
			 * paste of a whole contract would attach hundreds of pages to each
			 * invoice - which mail relays reject outright. Roughly 25 pages.
			 */
			'terms_text'          => mb_substr(
				sanitize_textarea_field( (string) ( $raw['terms_text'] ?? $current['terms_text'] ?? '' ) ),
				0,
				self::MAX_TERMS_LENGTH
			),
			/*
			 * The uploaded terms file is written only by saveTermsDocument(), from
			 * the upload endpoint. A settings PATCH must never be able to point the
			 * attachment at another file in the private directory, so these two are
			 * always carried over from what is stored.
			 */
			'terms_pdf_storage'   => sanitize_file_name( (string) ( $current['terms_pdf_storage'] ?? '' ) ),
			'terms_pdf_name'      => sanitize_file_name( (string) ( $current['terms_pdf_name'] ?? '' ) ),
			'primary_color'       => sanitize_hex_color( (string) ( $raw['primary_color'] ?? $current['primary_color'] ) ) ?: '#14243a',
			'accent_color'        => sanitize_hex_color( (string) ( $raw['accent_color'] ?? $current['accent_color'] ) ) ?: '#d99b45',
		);

		update_option( self::OPTION, $next, false );
		return $next;
	}


	/** @return array<string,mixed> */
	public function invoiceSnapshot(): array {
		$settings = $this->get();
		return array_intersect_key(
			$settings,
			array_flip(
				array(
					'display_name',
					'legal_name',
					'cvr',
					'tax_id_label',
					'locale',
					'date_locale',
					'currency',
					'address',
					'country',
					'email',
					'phone',
					'logo_url',
					'payment_text',
					'primary_color',
					'accent_color',
				)
			)
		);
	}

	/** @return list<string> */
	public function missingForInvoice(): array {
		$settings = $this->get();
		$required = $this->requiredCompanyFields( $settings );
		$missing  = array();
		foreach ( $required as $key => $label ) {
			if ( trim( (string) ( $settings[ $key ] ?? '' ) ) === '' ) {
				$missing[] = $label;
			}
		}
		if ( ( $settings['email'] ?? '' ) !== '' && ! is_email( $settings['email'] ) ) {
			$missing[] = __( 'valid company email', 'nimble-lead-to-cash' );
		}
		return array_values( array_unique( $missing ) );
	}

	/** @return list<string> */
	public function missingForSending(): array {
		$settings = $this->get();
		$required = $this->requiredCompanyFields( $settings ) + array(
			'sender_name'  => __( 'sender name', 'nimble-lead-to-cash' ),
			'sender_email' => __( 'sender email', 'nimble-lead-to-cash' ),
		);

		$missing = array();
		foreach ( $required as $key => $label ) {
			if ( trim( (string) ( $settings[ $key ] ?? '' ) ) === '' ) {
				$missing[] = $label;
			}
		}
		if ( ( $settings['email'] ?? '' ) !== '' && ! is_email( $settings['email'] ) ) {
			$missing[] = __( 'valid company email', 'nimble-lead-to-cash' );
		}
		if ( ( $settings['sender_email'] ?? '' ) !== '' && ! is_email( $settings['sender_email'] ) ) {
			$missing[] = __( 'valid sender email', 'nimble-lead-to-cash' );
		}
		return array_values( array_unique( $missing ) );
	}

	/**
	 * Record the uploaded terms of trade, or clear it when both are empty.
	 *
	 * Kept out of save() on purpose: this is the only writer, so the stored
	 * file name can never come from a settings payload.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * Renser listen af navngivne tilbudsbeskeder.
	 *
	 * Navnet er det, der afgoer om en raekke findes: en skabelon uden navn kan
	 * ikke vaelges, og en tom raekke i enden af et skema er ikke en skabelon,
	 * den er en raekke, nogen ikke udfyldte.
	 *
	 * @param mixed $raw
	 * @return list<array{id:string,name:string,subject:string,message:string}>
	 */
	private function sanitizeQuoteTemplates( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out  = array();
		$seen = array();
		foreach ( array_slice( $raw, 0, self::MAX_QUOTE_TEMPLATES ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $row['name'] ?? '' ) );
			$name = trim( mb_substr( $name, 0, 60 ) );
			if ( $name === '' ) {
				continue;
			}
			$id = sanitize_key( (string) ( $row['id'] ?? '' ) );
			if ( $id === '' || in_array( $id, $seen, true ) ) {
				$id = sanitize_key( 'tpl-' . wp_generate_password( 8, false, false ) );
			}
			$seen[] = $id;
			$out[]  = array(
				'id'      => $id,
				'name'    => $name,
				'subject' => mb_substr( sanitize_text_field( (string) ( $row['subject'] ?? '' ) ), 0, 200 ),
				'message' => mb_substr( sanitize_textarea_field( (string) ( $row['message'] ?? '' ) ), 0, 4000 ),
			);
		}
		return $out;
	}

	public function saveTermsDocument( string $storage, string $displayName ): array {
		$next                      = $this->get();
		$next['terms_pdf_storage'] = $storage === '' ? '' : sanitize_file_name( $storage );
		$next['terms_pdf_name']    = $displayName === '' ? '' : sanitize_file_name( $displayName );
		update_option( self::OPTION, $next, false );
		return $next;
	}

	/** @return array<string,mixed> */
	private function defaults( string $locale = EconomicProfile::ENGLISH ): array {
		$adminEmail = sanitize_email( (string) get_option( 'admin_email', '' ) );
		$economic   = EconomicProfile::defaults( $locale );
		return $economic + array(
			'admin_locale'  => Locale::AUTO,
			'default_responsible_user_id' => 0,
			'display_name'  => '',
			'legal_name'    => '',
			'cvr'           => '',
			'address'       => '',
			'country'       => '',
			'invoice_start_number' => 1,
			'email'         => $adminEmail,
			'phone'         => '',
			'logo_url'      => '',
			'payment_text'  => '',
			'payment_terms' => self::DEFAULT_PAYMENT_TERMS,
			// Husets egne tilbudsbeskeder. Tom som udgangspunkt: standarden
			// ovenfor er den, der sendes med, til nogen skriver flere.
			'quote_email_templates' => array(),
			'payment_reminder_enabled' => '0',
			'payment_reminder_enabled_at' => '',
			'payment_reminder_days_after_due' => 1,
			'manual_mobilepay_fee_percent' => 0.99,
			'payment_reminder_sender_account_id' => '',
			'review_auto_enabled' => '0',
			'review_auto_enabled_at' => '',
			'review_auto_days_after_paid' => 7,
			'review_auto_sender_account_id' => '',
			/*
			 * Where a happy customer is asked to leave a review. Both may be
			 * set; the request email links to whichever are filled in.
			 */
			/*
			 * The daily agenda is opted into per user; these two are the
			 * company-wide parts of it - the hour it goes out and the sender.
			 */
			'daily_agenda_hour'              => 7,
			'daily_agenda_sender_account_id' => '',
			'review_url_google'     => '',
			'review_url_trustpilot' => '',
			'terms_text'    => '',
			'terms_pdf_storage' => '',
			'terms_pdf_name' => '',
			'sender_name'   => '',
			'sender_email'  => $adminEmail,
			...$this->mailDefaults( $locale ),
			'primary_color' => '#14243a',
			'accent_color'  => '#d99b45',
		);
	}

	/** @param array<string,mixed> $settings @return array<string,string> */
	private function requiredCompanyFields( array $settings ): array {
		return array(
			'legal_name'   => __( 'legal company name', 'nimble-lead-to-cash' ),
			'cvr'          => (string) ( $settings['tax_id_label'] ?? __( 'Tax ID', 'nimble-lead-to-cash' ) ),
			'address'      => __( 'company address', 'nimble-lead-to-cash' ),
			'email'        => __( 'company email', 'nimble-lead-to-cash' ),
			'payment_text' => __( 'payment details', 'nimble-lead-to-cash' ),
		);
	}

	/** @return array<string,string> */
	private function mailDefaults( string $locale ): array {
		if ( $locale === EconomicProfile::DANISH ) {
			return array(
				'email_subject'       => 'Faktura {invoice_number} fra {company_name}',
				'email_message'       => "Hej {customer_name}\n\nVedhæftet finder du faktura {invoice_number}.\n\nMed venlig hilsen\n{company_name}",
				'quote_email_subject' => 'Tilbud {quote_number} fra {company_name}',
				'quote_email_message' => "Hej {customer_name}\n\nVedhæftet finder du tilbud {quote_number}.\n\nMed venlig hilsen\n{company_name}",
				'review_email_subject' => 'Hvordan var din oplevelse med os?',
				'review_email_message' => "Hej {customer_name}\n\nTak for samarbejdet. Vi vil sætte stor pris på, hvis du vil dele din oplevelse med os.\n\nMed venlig hilsen\n{company_name}",
				'payment_reminder_subject' => 'Betalingspåmindelse – faktura {invoice_number}',
				'payment_reminder_message' => "Hej {customer_name}\n\nVi kan se, at betalingsfristen for faktura {invoice_number} på {amount} var {due_date}. Det kan naturligvis skyldes en forglemmelse.\n\nHvis betalingen allerede er foretaget, kan du se bort fra denne mail.\n\nBetalingsoplysninger:\n{payment_details}\n\nFakturaen er vedhæftet som PDF.\n\nMed venlig hilsen\n{company_name}",
			);
		}
		return array(
			'email_subject'       => 'Invoice {invoice_number} from {company_name}',
			'email_message'       => "Hello {customer_name}\n\nPlease find invoice {invoice_number} attached.\n\nKind regards\n{company_name}",
			'quote_email_subject' => 'Quote {quote_number} from {company_name}',
			'quote_email_message' => "Hello {customer_name}\n\nPlease find quote {quote_number} attached.\n\nKind regards\n{company_name}",
			'review_email_subject' => 'How was your experience with us?',
			'review_email_message' => "Hello {customer_name}\n\nThank you for working with us. We would greatly appreciate it if you shared your experience.\n\nKind regards\n{company_name}",
			'payment_reminder_subject' => 'Payment reminder – invoice {invoice_number}',
			'payment_reminder_message' => "Hello {customer_name}\n\nOur records show that invoice {invoice_number} for {amount} was due on {due_date}. This may simply be an oversight.\n\nIf payment has already been made, please disregard this email.\n\nPayment details:\n{payment_details}\n\nThe invoice is attached as a PDF.\n\nKind regards\n{company_name}",
		);
	}

	/**
	 * A review link, or an empty string.
	 *
	 * Only http(s) is accepted: the address is put in front of a customer as a
	 * button and as a QR code, and a javascript: or data: URL there would be
	 * handed out over email in the company's own name.
	 */
	private function sanitizeReviewUrl( mixed $url ): string {
		/*
		 * A link copied out of a web page often carries &amp; where it means &.
		 * Stored as written, the button and the QR code in the same email end up
		 * pointing at two different addresses - the QR gains a query parameter
		 * literally called "amp;". Decoded once here, both are built from the
		 * same string.
		 */
		$url = wp_specialchars_decode( trim( (string) $url ), ENT_QUOTES );
		if ( $url === '' || mb_strlen( $url ) > 500 ) {
			// Truncating would store a plausible-looking address that goes
			// somewhere else, which is worse than storing nothing.
			return '';
		}

		$url = esc_url_raw( $url, array( 'http', 'https' ) );

		/*
		 * A scheme is required, not merely preferred. esc_url() adds http:// to
		 * a bare "g.page/r/abc" - which is how these addresses are usually
		 * shown - but leaves "//evil.example/x" and "/foo" untouched. Those
		 * have no meaning in an email: most clients cannot resolve them, and
		 * webmail that does resolves them against its own domain.
		 */
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		return in_array( $scheme, array( 'http', 'https' ), true ) ? $url : '';
	}

	private function sanitizePrefix( mixed $prefix ): string {
		$prefix = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $prefix ) );
		return substr( $prefix, 0, 8 ) ?: 'DOC';
	}

	private function sanitizeCurrency( mixed $currency ): string {
		$currency = strtoupper( sanitize_text_field( (string) $currency ) );
		return in_array( $currency, array( 'EUR', 'USD', 'GBP', 'DKK', 'SEK', 'NOK' ), true ) ? $currency : 'EUR';
	}
}
