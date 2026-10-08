<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Services\Pdf\LogoImageProvider;
use NimblePlugins\LeadToCash\Services\Pdf\PdfCanvas;
use NimblePlugins\LeadToCash\Services\Pdf\QrImageProvider;
use NimblePlugins\LeadToCash\Services\Pdf\QuoteLetterPdfRenderer;

final class InvoicePdfService {

	private const PAGE_W = 595.28;
	private const PAGE_H = 841.89;
	private const MARGIN = 44.0;
	/** The footer rule sits at 792; nothing above it may cross this. */
	private const LAST_LINE = 782.0;

	private readonly PdfCanvas $canvas;
	private readonly LogoImageProvider $logos;
	private readonly QrImageProvider $qrCodes;

	public function __construct( private readonly CompanySettings $settings, ?LogoImageProvider $logos = null, ?QrImageProvider $qrCodes = null ) {
		$this->canvas  = new PdfCanvas( self::PAGE_W, self::PAGE_H );
		$this->logos   = $logos ?? new LogoImageProvider();
		$this->qrCodes = $qrCodes ?? new QrImageProvider();
	}

	/** @param array<string,mixed> $invoice @param array<string,string>|null $company */
	public function render( array $invoice, ?array $company = null ): string {
		$currentSettings = $this->settings->get();
		if ( $company === null ) {
			$issuer  = $invoice['issuer'] ?? null;
			$company = is_array( $issuer ) && $issuer !== array() ? $issuer : $currentSettings;
		}

		/*
		 * Keep the legal issuer snapshot locked on finalised invoices, but always
		 * use the currently saved payment instructions. Payment destinations may
		 * change after an invoice is finalised, and a stale test value must never
		 * remain on newly generated invoice PDFs. Quote PDFs intentionally retain
		 * their own payment terms.
		 */
		if ( ( $invoice['document_type'] ?? '' ) !== 'quote' ) {
			$company['payment_text'] = trim( (string) ( $currentSettings['payment_text'] ?? '' ) );
			/*
			 * A QR code is a payment destination like the account number: always the
			 * one configured now, never a stale copy from when the invoice was
			 * finalised. Which code it is, is not this plugin's business - a payment
			 * add-on answers the filter behind PaymentQr.
			 */
			$paymentQr                   = PaymentQr::get( $invoice );
			$company['payment_qr_url']   = $paymentQr['url'];
			$company['payment_qr_label'] = $paymentQr['label'];
		} else {
			// A quote is an offer, not a bill. A draft quote falls back to the live
			// settings when it has no issuer snapshot, which would otherwise put a
			// scannable payment code on a quote the customer has not accepted.
			$company['payment_qr_url']   = '';
			$company['payment_qr_label'] = '';
		}

		$this->canvas->resetImages();
		$logo  = $this->resolveLogo( $company );
		$qr    = $this->resolvePaymentQr( $company );
		$pages = $this->buildPages( $invoice, $company, $logo, $qr );
		return $this->assemblePdf( $pages );
	}

	/**
	 * Renders a quote's PDF. A quote whose snapshot carries phases uses the
	 * new "letter" template layout (matching the phase table / includes
	 * checklist / signature block of a typical Danish tilbud); a quote with
	 * no phases (i.e. every quote created before this feature shipped) keeps
	 * rendering through the original compact invoice-style layout, so
	 * existing sent quotes never change appearance.
	 *
	 * @param array<string,mixed> $quote
	 */
	public function renderQuote( array $quote ): string {
		if ( is_array( $quote['phases'] ?? null ) && $quote['phases'] !== array() ) {
			$company = is_array( $quote['issuer'] ?? null ) ? $quote['issuer'] : $this->settings->get();
			$this->canvas->resetImages();
			$logo = $this->resolveLogo( $company );
			return ( new QuoteLetterPdfRenderer( $this->canvas ) )->render( $quote, $company, $logo );
		}

		$quote['document_type']  = 'quote';
		$quote['invoice_number'] = (string) ( $quote['quote_number'] ?? '' );
		$quote['invoice_date']   = (string) ( $quote['quote_date'] ?? '' );
		$quote['due_date']       = (string) ( $quote['valid_until'] ?? '' );
		$quote['note']           = trim( (string) ( $quote['introduction'] ?? '' ) . "\n\n" . (string) ( $quote['terms'] ?? '' ) );
		$company                 = is_array( $quote['issuer'] ?? null ) ? $quote['issuer'] : $this->settings->get();
		$company['payment_text'] = (string) ( $quote['payment_terms'] ?? '' );
		return $this->render( $quote, $company );
	}

	/** @param array<string,mixed> $quote */
	public function quoteFilename( array $quote ): string {
		$draft  = ( $this->settings->get()['locale'] ?? 'en_US' ) === 'da_DK' ? 'tilbudskladde-' : 'quote-draft-';
		$number = trim( (string) ( $quote['quote_number'] ?? '' ) ) ?: $draft . substr( (string) ( $quote['public_id'] ?? '' ), 0, 8 );
		return strtolower( trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $number ), '-' ) ) . '.pdf';
	}

	/** @param array<string,mixed> $invoice */
	public function filename( array $invoice ): string {
		$number   = trim( (string) ( $invoice['invoice_number'] ?? '' ) );
		$isCredit = ( $invoice['document_type'] ?? '' ) === 'credit_note';
		$isDanish = ( $this->settings->get()['locale'] ?? 'en_US' ) === 'da_DK';
		$base     = $number !== '' ? $number : ( $isCredit ? ( $isDanish ? 'kreditnotakladde-' : 'credit-note-draft-' ) : ( $isDanish ? 'fakturakladde-' : 'invoice-draft-' ) ) . substr( (string) ( $invoice['public_id'] ?? '' ), 0, 8 );
		$base     = preg_replace( '/[^A-Za-z0-9._-]+/', '-', $base ) ?: ( $isDanish ? 'faktura' : 'invoice' );
		return strtolower( trim( $base, '-' ) ) . '.pdf';
	}

	/**
	 * @param array<string,mixed> $invoice
	 * @param array<string,string> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 * @return list<string>
	 */
	private function buildPages( array $invoice, array $company, ?array $logo = null, ?array $qr = null ): array {
		$pages  = array();
		$stream = '';
		$pageNo = 1;
		$y      = $this->drawPageHeader( $stream, $invoice, $company, $pageNo, false, $logo );
		$y      = $this->drawParties( $stream, $invoice, $company, $y );
		$y      = $this->drawTableHeader( $stream, $y );

		$lines = is_array( $invoice['lines'] ?? null ) ? $invoice['lines'] : array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$isTextLine       = (string) ( $line['type'] ?? 'item' ) === 'text';
			$descriptionLines = $this->wrapText( (string) ( $line['description'] ?? '' ), $isTextLine ? self::PAGE_W - ( 2 * self::MARGIN ) - 12 : 235.0, $isTextLine ? 9.2 : 9.5, $isTextLine );
			$rowHeight        = max( 25.0, ( count( $descriptionLines ) * 12.0 ) + 8.0 );
			if ( $y + $rowHeight > 690.0 ) {
				$this->drawFooter( $stream, $company, $pageNo );
				$pages[] = $stream;
				$stream  = '';
				++$pageNo;
				$y = $this->drawPageHeader( $stream, $invoice, $company, $pageNo, true, $logo );
				$y = $this->drawTableHeader( $stream, $y );
			}
			$this->drawInvoiceLine( $stream, $line, $descriptionLines, $y, $rowHeight );
			$y += $rowHeight;
		}

		/*
		 * What still has to fit: the totals, the payment box and the note. The old
		 * fixed threshold was a guess that a long note or a QR could overrun, so the
		 * closing block is measured instead and the page broken when it will not fit
		 * above the footer rule.
		 */
		$closingHeight = 14.0 + $this->totalsHeight( $invoice ) + 18.0 + $this->noteHeight( $invoice );
		$paymentBox = $this->paymentBox( $invoice, $company, $qr );
		if ( $paymentBox['height'] > 0.0 ) {
			$closingHeight += $paymentBox['height'] + 20.0;
		}
		if ( $y + $closingHeight > self::LAST_LINE ) {
			$this->drawFooter( $stream, $company, $pageNo );
			$pages[] = $stream;
			$stream  = '';
			++$pageNo;
			$y = $this->drawPageHeader( $stream, $invoice, $company, $pageNo, true, $logo );
		}

		$y = $this->drawTotals( $stream, $invoice, $y + 14.0 );
		$y = $this->drawNote( $stream, $invoice, $company, $y + 18.0 );
		$this->drawPaymentFooter( $stream, $invoice, $company, $qr );
		$this->drawFooter( $stream, $company, $pageNo );
		$pages[] = $stream;

		return $pages;
	}

	/**
	 * @param array<string,mixed> $invoice
	 * @param array<string,string> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 */
	private function drawPageHeader( string &$stream, array $invoice, array $company, int $pageNo, bool $compact = false, ?array $logo = null ): float {
		[$r, $g, $b] = $this->hexToRgb( $company['primary_color'] ?? '#14243a' );
		$this->fillRect( $stream, 0, 0, self::PAGE_W, 13, $r, $g, $b );
		$top = $compact ? 28.0 : 34.0;

		// With a logo, it replaces the text company name here entirely
		// (the full legal name and address still appear lower down in the
		// "FROM" block via drawParties()) - showing both in the header
		// itself is redundant.
		$hasLogo = false;
		if ( $logo !== null ) {
			[$logoW, $logoH] = $this->canvas->fitBox( $logo['width'], $logo['height'], 130.0, 38.0 );
			if ( $logoW > 0 && $logoH > 0 ) {
				$this->canvas->image( $stream, $logo['name'], self::MARGIN, $top - 8, $logoW, $logoH );
				$hasLogo = true;
			}
		}
		if ( ! $hasLogo ) {
			$displayName = trim( (string) ( $company['display_name'] ?? '' ) ) ?: $this->tr( $company, 'Company', 'Virksomhed' );
			$this->text( $stream, self::MARGIN, $top, 17, $displayName, true, 'left', 260 );
		}
		$isQuote = ( $invoice['document_type'] ?? '' ) === 'quote';
		$isCredit = ( $invoice['document_type'] ?? '' ) === 'credit_note';
		$documentTitle = $isQuote ? $this->tr( $company, 'QUOTE', 'TILBUD' ) : ( $isCredit ? $this->tr( $company, 'CREDIT NOTE', 'KREDITNOTA' ) : $this->tr( $company, 'INVOICE', 'FAKTURA' ) );
		/**
		 * The word at the top of the page.
		 *
		 * An add-on that issues its own kind of document - a reminder, say -
		 * should not have to carry a second copy of this renderer just to change
		 * one word. It hands over an invoice-shaped array with its own
		 * document_type and names the heading here, and gets the company's logo,
		 * colours, payment box and footer exactly as the invoice has them.
		 *
		 * @param string              $documentTitle The heading, already translated.
		 * @param array<string,mixed> $invoice       The document being drawn.
		 * @param array<string,mixed> $company       The issuer's settings.
		 */
		$documentTitle = (string) apply_filters( 'nimble_ltc_pdf_document_title', $documentTitle, $invoice, $company );
		$this->text( $stream, self::PAGE_W - self::MARGIN, $top - 2, 25, $documentTitle, true, 'right' );
		$number = trim( (string) ( $invoice['invoice_number'] ?? '' ) ) ?: $this->tr( $company, 'DRAFT', 'KLADDE' );
		$this->text( $stream, self::PAGE_W - self::MARGIN, $top + 28, 10, $number, true, 'right' );
		if ( $pageNo > 1 ) {
			$this->text( $stream, self::PAGE_W - self::MARGIN, $top + 43, 8, $this->tr( $company, 'Page ', 'Side ' ) . $pageNo, false, 'right' );
		}
		if ( ( $invoice['status'] ?? 'draft' ) === 'draft' ) {
			[$ar, $ag, $ab] = $this->hexToRgb( $company['accent_color'] ?? '#d99b45' );
			$this->fillRect( $stream, self::MARGIN, $top + 31, 62, 18, $ar, $ag, $ab );
			$this->text( $stream, self::MARGIN + 31, $top + 35, 9, $this->tr( $company, 'DRAFT', 'KLADDE' ), true, 'center' );
		}
		$this->line( $stream, self::MARGIN, $top + 60, self::PAGE_W - self::MARGIN, $top + 60, 0.8, $r, $g, $b );
		return $top + 80;
	}

	/** @param array<string,mixed> $invoice @param array<string,string> $company */
	private function drawParties( string &$stream, array $invoice, array $company, float $y ): float {
		$customer = is_array( $invoice['customer'] ?? null ) ? $invoice['customer'] : array();
		$recipientLabel = ( $invoice['document_type'] ?? '' ) === 'quote'
			? $this->tr( $company, 'QUOTE TO', 'TILBUD TIL' )
			: $this->tr( $company, 'BILL TO', 'FAKTURERES TIL' );
		/** @see nimble_ltc_pdf_document_title - the same reasoning, for the recipient block. */
		$recipientLabel = (string) apply_filters( 'nimble_ltc_pdf_recipient_label', $recipientLabel, $invoice, $company );
		$this->label( $stream, self::MARGIN, $y, $recipientLabel );
		$this->text( $stream, self::MARGIN, $y + 16, 11, ContactPii::displayName( $customer ), true, 'left', 230 );

		/*
		 * Below the name: the "att." line for a company, then the address, then
		 * the customer's own VAT number, which a business customer needs on the
		 * document for their own bookkeeping.
		 */
		$recipient = ContactPii::documentRecipientLines(
			$customer,
			'billing_address',
			$this->tr( $company, 'Att.', 'Att.' ),
			(string) ( $company['tax_id_label'] ?? '' )
		);
		array_shift( $recipient );

		$offset = 32.0;
		foreach ( $recipient as $recipientLine ) {
			foreach ( $this->wrapText( str_replace( "\r", '', $recipientLine ), 235.0, 9.5, true ) as $line ) {
				$this->text( $stream, self::MARGIN, $y + $offset, 9.5, $line, false, 'left', 235 );
				$offset += 12.0;
			}
		}
		if ( ( $customer['email'] ?? '' ) !== '' ) {
			$this->text( $stream, self::MARGIN, $y + $offset + 2, 8.5, (string) $customer['email'], false, 'left', 235 );
		}

		$rightX  = 338.0;
		$isQuote = ( $invoice['document_type'] ?? '' ) === 'quote';
		$isCredit = ( $invoice['document_type'] ?? '' ) === 'credit_note';
		$this->label( $stream, $rightX, $y, $isQuote ? $this->tr( $company, 'QUOTE DETAILS', 'TILBUDSDETALJER' ) : ( $isCredit ? $this->tr( $company, 'CREDIT NOTE DETAILS', 'KREDITNOTADETALJER' ) : $this->tr( $company, 'INVOICE DETAILS', 'FAKTURADETALJER' ) ) );
		$details = array(
			array( $isQuote ? $this->tr( $company, 'Quote no.', 'Tilbudsnr.' ) : ( $isCredit ? $this->tr( $company, 'Credit note no.', 'Kreditnotanr.' ) : $this->tr( $company, 'Invoice no.', 'Fakturanr.' ) ), trim( (string) ( $invoice['invoice_number'] ?? '' ) ) ?: $this->tr( $company, 'Draft', 'Kladde' ) ),
			array( $isQuote ? $this->tr( $company, 'Quote date', 'Tilbudsdato' ) : ( $isCredit ? $this->tr( $company, 'Credit note date', 'Kreditnotadato' ) : $this->tr( $company, 'Invoice date', 'Fakturadato' ) ), $this->formatDate( (string) ( $invoice['invoice_date'] ?? '' ) ) ),
		);
		if ( ! $isCredit ) {
			$details[] = array( $isQuote ? $this->tr( $company, 'Valid until', 'Gyldig til' ) : $this->tr( $company, 'Due date', 'Forfaldsdato' ), $this->formatDate( (string) ( $invoice['due_date'] ?? '' ) ) );
		}
		if ( $isCredit && trim( (string) ( $invoice['original_invoice_number'] ?? '' ) ) !== '' ) {
			$details[] = array( $this->tr( $company, 'Original invoice', 'Oprindelig faktura' ), trim( (string) $invoice['original_invoice_number'] ) );
		}
		$details[] = array( $this->tr( $company, 'Currency', 'Valuta' ), (string) ( $invoice['currency'] ?? 'EUR' ) );
		$paymentTerms = $this->paymentTermsLabel( $company, (string) ( $invoice['payment_terms'] ?? '' ) );
		if ( ! $isQuote && ! $isCredit && $paymentTerms !== '' ) {
			$details[] = array( $this->tr( $company, 'Terms', 'Betalingsbetingelser' ), $paymentTerms );
		}
		$eInvoice = is_array( $invoice['e_invoice'] ?? null ) ? $invoice['e_invoice'] : array();
		if ( ! $isQuote && ! $isCredit && ! empty( $eInvoice['enabled'] ) ) {
			$ean = preg_replace( '/\D+/', '', (string) ( $eInvoice['ean'] ?? '' ) ) ?: '';
			if ( $ean !== '' ) {
				$details[] = array( 'EAN/GLN', $ean );
			}
			$customerReference = trim( (string) ( $invoice['customer']['name'] ?? $eInvoice['att_person'] ?? '' ) );
			if ( $customerReference !== '' ) {
				$details[] = array( $this->tr( $company, 'Customer reference', 'Kundereference' ), $customerReference );
			}
			$orderReference = trim( (string) ( $eInvoice['order_reference'] ?? '' ) );
			if ( $orderReference !== '' ) {
				$details[] = array( $this->tr( $company, 'Buyer order no.', 'Købers ordrenr.' ), $orderReference );
			}
		}
		$dy      = 17.0;
		foreach ( $details as [$label, $value] ) {
			$this->text( $stream, $rightX, $y + $dy, 8.5, $label, false );
			$this->text( $stream, self::PAGE_W - self::MARGIN, $y + $dy, 9, $value, true, 'right' );
			$dy += 15.0;
		}

		// The FROM block starts below the details, however many rows they have.
		$fromTop        = max( 86.0, $dy + 9.0 );
		$companyBottom  = $y + $fromTop + 59.0;
		$companyAddress = trim( (string) ( $company['address'] ?? '' ) );
		if ( $companyAddress !== '' ) {
			$this->label( $stream, $rightX, $y + $fromTop, $this->tr( $company, 'FROM', 'FRA' ) );
			$this->text( $stream, $rightX, $y + $fromTop + 16.0, 9, (string) ( $company['legal_name'] ?? '' ), true, 'left', 205 );
			$companyLines = $this->wrapText( $companyAddress, 205.0, 8.5, true );
			$cy           = $y + $fromTop + 30.0;
			foreach ( $companyLines as $line ) {
				$this->text( $stream, $rightX, $cy, 8.5, $line, false, 'left', 205 );
				$cy += 11.0;
			}
			$companyBottom = $cy + 10.0;
		}
		return max( $companyBottom, $y + $offset + 30 );
	}

	private function drawTableHeader( string &$stream, float $y ): float {
		$this->fillRect( $stream, self::MARGIN, $y, self::PAGE_W - ( 2 * self::MARGIN ), 23, 0.953, 0.949, 0.929 );
		$settings = $this->settings->get();
		$this->text( $stream, self::MARGIN + 6, $y + 7, 8.5, $this->tr( $settings, 'Description', 'Beskrivelse' ), true );
		$this->text( $stream, 342, $y + 7, 8.5, $this->tr( $settings, 'Quantity', 'Antal' ), true, 'right' );
		$this->text( $stream, 430, $y + 7, 8.5, $this->tr( $settings, 'Unit price', 'Enhedspris' ), true, 'right' );
		$this->text( $stream, 477, $y + 7, 8.5, $this->tr( $settings, 'VAT', 'Moms' ), true, 'right' );
		$this->text( $stream, self::PAGE_W - self::MARGIN - 6, $y + 7, 8.5, $this->tr( $settings, 'Amount', 'Beløb' ), true, 'right' );
		return $y + 23;
	}

	/** @param array<string,mixed> $line @param list<string> $descriptionLines */
	private function drawInvoiceLine( string &$stream, array $line, array $descriptionLines, float $y, float $height ): void {
		$this->line( $stream, self::MARGIN, $y + $height, self::PAGE_W - self::MARGIN, $y + $height, 0.35, 0.86, 0.87, 0.89 );
		$ty = $y + 8;
		$isText = (string) ( $line['type'] ?? 'item' ) === 'text';
		foreach ( $descriptionLines as $descriptionLine ) {
			$this->text( $stream, self::MARGIN + 6, $ty, $isText ? 9.2 : 9.5, $descriptionLine, $isText, 'left', $isText ? self::PAGE_W - ( 2 * self::MARGIN ) - 12 : 235 );
			$ty += 12.0;
		}
		if ( $isText ) {
			return;
		}
		$this->text( $stream, 342, $y + 9, 9, trim( (string) ( $line['quantity'] ?? '1' ) . ' ' . $this->unitLabel( (string) ( $line['unit'] ?? '' ) ) ), false, 'right' );
		$this->text( $stream, 430, $y + 9, 9, $this->formatMoney( (int) ( $line['unit_price_minor'] ?? 0 ) ), false, 'right' );
		$this->text( $stream, 477, $y + 9, 9, ( (int) ( $line['vat_rate'] ?? 25 ) ) . ' %', false, 'right' );
		$this->text( $stream, self::PAGE_W - self::MARGIN - 6, $y + 9, 9, $this->formatMoney( (int) ( $line['line_total_minor'] ?? 0 ) ), true, 'right' );
	}

	/** @param array<string,mixed> $invoice */
	private function drawTotals( string &$stream, array $invoice, float $y ): float {
		$x    = 330.0;
		$w    = self::PAGE_W - self::MARGIN - $x;
		$rows = array(
			array( $this->tr( $this->settings->get(), 'Subtotal', 'Ekskl. moms' ), (int) ( $invoice['subtotal_minor'] ?? 0 ), false ),
			array( $this->tr( $this->settings->get(), 'VAT', 'Moms' ), (int) ( $invoice['vat_minor'] ?? 0 ), false ),
			array( $this->tr( $this->settings->get(), 'Total', 'I alt' ), (int) ( $invoice['total_minor'] ?? 0 ), true ),
		);
		foreach ( $rows as [$label, $amount, $total] ) {
			if ( $total ) {
				$this->line( $stream, $x, $y - 2, $x + $w, $y - 2, 1.3, 0.08, 0.14, 0.23 );
			}
			$this->text( $stream, $x, $y + 5, $total ? 11 : 9.5, $label, $total );
			$this->text( $stream, $x + $w, $y + 5, $total ? 11 : 9.5, $this->formatMoney( (int) $amount ), $total, 'right' );
			$y += $total ? 24 : 19;
		}
		return $y;
	}

	/**
	 * The payment box's wrapped lines and height, computed once so the page-break
	 * decision and the drawing can never disagree.
	 *
	 * @param array<string,mixed> $invoice
	 * @param array<string,string> $company
	 * @return array{lines:list<string>,height:float,textWidth:float,qrSize:float}
	 */
	private function paymentBox( array $invoice, array $company, ?array $qr ): array {
		if ( ( $invoice['document_type'] ?? '' ) === 'credit_note' ) {
			return array( 'lines' => array(), 'height' => 0.0, 'textWidth' => 0.0, 'qrSize' => 0.0 );
		}
		/*
		 * 96pt, measured rather than guessed: rendered to an image and decoded again.
		 * A plain code survives 72pt, but a real payment QR carries a logo in the
		 * middle and needs a higher version, and at 72pt those modules are too small
		 * to read off a screen at 100% - which is how half the customers will scan it.
		 */
		$qrSize    = 96.0;
		$payment   = trim( (string) ( $company['payment_text'] ?? '' ) );
		$qrColumn  = $qr !== null ? $qrSize + 30.0 : 0.0;
		$textWidth = self::PAGE_W - ( 2 * self::MARGIN ) - 24 - $qrColumn;
		$lines     = $payment !== '' ? $this->wrapText( $payment, $textWidth, 9, true ) : array();
		if ( $qr !== null ) {
			$number  = trim( (string) ( $invoice['invoice_number'] ?? '' ) );
			$lines[] = $number !== ''
				? $this->tr( $company, 'Scan the code and state invoice no. ', 'Scan koden og angiv fakturanr. ' ) . $number
				: $this->tr( $company, 'Scan the code to pay.', 'Scan koden for at betale.' );
		}
		$height = $payment !== '' || $qr !== null ? max( 43.0, 28.0 + ( count( $lines ) * 11.0 ) ) : 0.0;
		if ( $qr !== null ) {
			$height = max( $height, $qrSize + 22.0 );
		}
		return array(
			'lines'     => $lines,
			'height'    => $height,
			'textWidth' => $textWidth,
			'qrSize'    => $qrSize,
		);
	}

	/** @param array<string,mixed> $invoice */
	private function totalsHeight( array $invoice ): float {
		// Worst case for drawTotals(): subtotal, discount, VAT, then the grand total.
		return 94.0;
	}

	/** @param array<string,mixed> $invoice */
	private function noteHeight( array $invoice ): float {
		$note = trim( (string) ( $invoice['note'] ?? '' ) );
		if ( $note === '' ) {
			return 0.0;
		}
		$noteLines = $this->wrapText( $note, self::PAGE_W - ( 2 * self::MARGIN ), 9, true );
		return 16.0 + ( min( 6, count( $noteLines ) ) * 11.0 ) + 8.0;
	}

	/** @param array<string,mixed> $invoice @param array<string,string> $company */
	private function drawNote( string &$stream, array $invoice, array $company, float $y ): float {
		$note = trim( (string) ( $invoice['note'] ?? '' ) );
		if ( $note === '' ) {
			return $y;
		}
		$this->label( $stream, self::MARGIN, $y, $this->tr( $company, 'NOTE', 'BEMÆRKNING' ) );
		$noteLines = $this->wrapText( $note, self::PAGE_W - ( 2 * self::MARGIN ), 9, true );
		$ny        = $y + 16;
		foreach ( array_slice( $noteLines, 0, 6 ) as $line ) {
			$this->text( $stream, self::MARGIN, $ny, 9, $line, false, 'left', self::PAGE_W - ( 2 * self::MARGIN ) );
			$ny += 11.0;
		}
		return $ny + 8.0;
	}

	/**
	 * The payment panel is part of the invoice footer: it is anchored directly
	 * above the legal footer on the final page rather than flowing after the
	 * totals. buildPages() reserves the same measured height, so long invoices
	 * break before this fixed footer can overlap their content.
	 *
	 * @param array<string,mixed> $invoice
	 * @param array<string,string> $company
	 */
	private function drawPaymentFooter( string &$stream, array $invoice, array $company, ?array $qr = null ): void {
		if ( ( $invoice['document_type'] ?? '' ) === 'credit_note' ) { return; }
		$box = $this->paymentBox( $invoice, $company, $qr );
		if ( $box['height'] <= 0.0 ) {
			return;
		}
		$y = self::LAST_LINE - $box['height'] - 8.0;
		[$ar, $ag, $ab] = $this->hexToRgb( $company['accent_color'] ?? '#d99b45' );
		$height         = $box['height'];
		$this->fillRect( $stream, self::MARGIN, $y, self::PAGE_W - ( 2 * self::MARGIN ), $height, 0.973, 0.969, 0.949 );
		$this->fillRect( $stream, self::MARGIN, $y, 4, $height, $ar, $ag, $ab );
		$this->text( $stream, self::MARGIN + 14, $y + 10, 9.5, $this->tr( $company, 'Payment', 'Betaling' ), true );
		$py = $y + 25;
		foreach ( $box['lines'] as $line ) {
			$this->text( $stream, self::MARGIN + 14, $py, 9, $line, false, 'left', $box['textWidth'] );
			$py += 11.0;
		}
		if ( $qr !== null ) {
			$qrSize  = $box['qrSize'];
			$qrRight = self::PAGE_W - self::MARGIN - 14;
			$qrX     = $qrRight - $qrSize;
			$this->canvas->image( $stream, $qr['name'], $qrX, $y + 10, $qrSize, $qrSize );
			$caption = trim( (string) ( $company['payment_qr_label'] ?? '' ) );
			if ( $caption !== '' ) {
				$this->text( $stream, $qrX + ( $qrSize / 2 ), $y + $qrSize + 13.0, 7.0, $caption, false, 'center', $qrSize + 24.0 );
			}
		}
	}

	/** @param array<string,string> $company */
	private function drawFooter( string &$stream, array $company, int $pageNo ): void {
		$y = 792.0;
		$this->line( $stream, self::MARGIN, $y, self::PAGE_W - self::MARGIN, $y, 0.45, 0.82, 0.84, 0.87 );
		$parts = array_filter(
			array(
				trim( (string) ( $company['legal_name'] ?? '' ) ),
				( $company['cvr'] ?? '' ) !== '' ? (string) ( $company['tax_id_label'] ?? 'Tax ID' ) . ' ' . $company['cvr'] : '',
				trim( (string) ( $company['email'] ?? '' ) ),
				trim( (string) ( $company['phone'] ?? $company['Phone'] ?? '' ) ),
			)
		);
		$this->text( $stream, self::MARGIN, $y + 10, 7.5, implode( ' · ', $parts ), false, 'left', 430 );
		$this->text( $stream, self::PAGE_W - self::MARGIN, $y + 10, 7.5, $this->tr( $company, 'Page ', 'Side ' ) . $pageNo, false, 'right' );
	}

	private function label( string &$stream, float $x, float $top, string $text ): void {
		$this->text( $stream, $x, $top, 7.5, $text, true );
	}

	/** @param array<string,mixed> $settings */
	/** Human label for the invoice's payment terms; empty when set by hand. */
	private function paymentTermsLabel( array $company, string $terms ): string {
		if ( $terms === '' || $terms === 'custom' ) {
			return '';
		}
		if ( $terms === 'cash' ) {
			return $this->tr( $company, 'Net cash', 'Nettokontant' );
		}
		if ( ! ctype_digit( $terms ) ) {
			return '';
		}
		return sprintf(
			/* translators: %d is a number of days. */
			$this->tr( $company, 'Net %d days', 'Netto %d dage' ),
			(int) $terms
		);
	}

	/**
	 * Units are stored as a canonical key ("hours", "pcs"), which is what the
	 * document showed the customer: "1 hours". The document locale decides the
	 * word, so a Danish invoice reads "1 timer" - and a unit the user typed
	 * themselves is printed exactly as they wrote it.
	 */
	private const UNIT_LABELS = array(
		'hours'  => array( 'hours', 'timer' ),
		'km'     => array( 'km', 'km' ),
		'pcs'    => array( 'pcs', 'stk.' ),
		'days'   => array( 'days', 'dage' ),
		'weeks'  => array( 'weeks', 'uger' ),
		'months' => array( 'months', 'måneder' ),
		'm'      => array( 'm', 'm' ),
		'm2'     => array( 'm²', 'm²' ),
		'm3'     => array( 'm³', 'm³' ),
		'kg'     => array( 'kg', 'kg' ),
		'l'      => array( 'l', 'l' ),
		'fixed'  => array( 'fixed price', 'fast pris' ),
	);

	/** Older records and hand-picked options stored the label, not the key. */
	private const UNIT_ALIASES = array(
		'timer'                 => 'hours',
		'time'                  => 'hours',
		'hour'                  => 'hours',
		'kilometres'            => 'km',
		'kilometers'            => 'km',
		'kilometer'             => 'km',
		'stk'                   => 'pcs',
		'stk.'                  => 'pcs',
		'piece'                 => 'pcs',
		'pieces'                => 'pcs',
		'dag'                   => 'days',
		'dage'                  => 'days',
		'day'                   => 'days',
		'uge'                   => 'weeks',
		'uger'                  => 'weeks',
		'week'                  => 'weeks',
		'måned'                 => 'months',
		'måneder'               => 'months',
		'month'                 => 'months',
		'metres'                => 'm',
		'meters'                => 'm',
		'meter'                 => 'm',
		'm²'                    => 'm2',
		'm³'                    => 'm3',
		'square metres (m²)'    => 'm2',
		'kvadratmeter (m²)'     => 'm2',
		'cubic metres (m³)'     => 'm3',
		'kubikmeter (m³)'       => 'm3',
		'kilograms'             => 'kg',
		'kilogram'              => 'kg',
		'litres'                => 'l',
		'liters'                => 'l',
		'liter'                 => 'l',
		'fixed price'           => 'fixed',
		'fast pris'             => 'fixed',
	);

	private function unitLabel( string $unit ): string {
		$raw = trim( $unit );
		if ( '' === $raw ) {
			$raw = 'hours';
		}
		$key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $raw, 'UTF-8' ) : strtolower( $raw );
		$key = self::UNIT_ALIASES[ $key ] ?? $key;
		if ( ! isset( self::UNIT_LABELS[ $key ] ) ) {
			return $raw;
		}
		return $this->tr( $this->settings->get(), self::UNIT_LABELS[ $key ][0], self::UNIT_LABELS[ $key ][1] );
	}

	private function tr( array $settings, string $english, string $danish ): string {
		return ( $settings['locale'] ?? 'en_US' ) === 'da_DK' ? $danish : $english;
	}

	private function text( string &$stream, float $x, float $top, float $size, string $text, bool $bold = false, string $align = 'left', ?float $maxWidth = null ): void {
		$this->canvas->text( $stream, $x, $top, $size, $text, $bold, $align, $maxWidth );
	}

	private function line( string &$stream, float $x1, float $top1, float $x2, float $top2, float $width, float $r, float $g, float $b ): void {
		$this->canvas->line( $stream, $x1, $top1, $x2, $top2, $width, $r, $g, $b );
	}

	private function fillRect( string &$stream, float $x, float $top, float $width, float $height, float $r, float $g, float $b ): void {
		$this->canvas->fillRect( $stream, $x, $top, $width, $height, $r, $g, $b );
	}

	/** @return list<string> */
	private function wrapText( string $text, float $maxWidth, float $size, bool $preserveBreaks = false ): array {
		return $this->canvas->wrapText( $text, $maxWidth, $size, $preserveBreaks );
	}

	private function estimateWidth( string $encoded, float $size ): float {
		return $this->canvas->estimateWidth( $encoded, $size );
	}

	private function truncateEncoded( string $encoded, float $maxWidth, float $size ): string {
		return $this->canvas->truncateEncoded( $encoded, $maxWidth, $size );
	}

	private function encodeText( string $text ): string {
		return $this->canvas->encodeText( $text );
	}

	private function escapePdfString( string $text ): string {
		return $this->canvas->escapePdfString( $text );
	}

	/** @param list<string> $pages */
	private function assemblePdf( array $pages ): string {
		return $this->canvas->assemblePdf( $pages );
	}

	private function formatMoney( int $minor ): string {
		$settings = $this->settings->get();
		if ( ( $settings['locale'] ?? 'en_US' ) === 'da_DK' ) {
			return number_format( $minor / 100, 2, ',', '.' ) . ' kr.';
		}
		return number_format( $minor / 100, 2, '.', ',' ) . ' ' . (string) ( $settings['currency'] ?? 'EUR' );
	}

	private function formatDate( string $date ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches ) ) {
			return $date;
		}
		return ( $this->settings->get()['locale'] ?? 'en_US' ) === 'da_DK'
			? $matches[3] . '.' . $matches[2] . '.' . $matches[1]
			: $matches[3] . '/' . $matches[2] . '/' . $matches[1];
	}

	/** @return array{0:float,1:float,2:float} */
	private function hexToRgb( string $hex ): array {
		return $this->canvas->hexToRgb( $hex );
	}

	/**
	 * Fetches and registers the company's logo (CompanySettings::logo_url)
	 * with the canvas, if one is set and can be fetched/decoded. Returns
	 * null when there is no logo to draw, so callers can render exactly as
	 * before when the setting is empty or unreachable.
	 *
	 * @param array<string,mixed> $company
	 * @return array{name:string,width:int,height:int}|null
	 */
	/**
	 * The payment QR, registered losslessly - see QrImageProvider.
	 *
	 * @param array<string,mixed> $company
	 * @return array{name:string,width:int,height:int}|null
	 */
	private function resolvePaymentQr( array $company ): ?array {
		$url = trim( (string) ( $company['payment_qr_url'] ?? '' ) );
		if ( $url === '' ) {
			return null;
		}
		$image = $this->qrCodes->fetch( $url );
		if ( $image === null ) {
			return null;
		}
		return array(
			'name'   => $this->canvas->registerGrayImage( $image['data'], $image['width'], $image['height'] ),
			'width'  => $image['width'],
			'height' => $image['height'],
		);
	}

	private function resolveLogo( array $company ): ?array {
		$url = trim( (string) ( $company['logo_url'] ?? '' ) );
		if ( $url === '' ) {
			return null;
		}
		$image = $this->logos->fetch( $url );
		if ( $image === null ) {
			return null;
		}
		$name = $this->canvas->registerImage( $image['data'], $image['width'], $image['height'] );
		return array(
			'name'   => $name,
			'width'  => $image['width'],
			'height' => $image['height'],
		);
	}
}
