<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Pdf;

use NimblePlugins\LeadToCash\Services\ContactPii;

/**
 * Renders a quote as a Danish-style tilbud "letter": letterhead, a short
 * Historik/Tilbud narrative, a phase table, an "Indeholdt i tilbuddet"
 * checklist, the price summary, terms and a signature block — matching the
 * structure of a typical hand-written offer letter rather than a compact
 * commercial-invoice layout.
 *
 * Used only for quotes whose snapshot carries phases[]; see
 * InvoicePdfService::renderQuote(). Built entirely on PdfCanvas so it shares
 * the exact same low-level drawing primitives as the existing invoice/quote
 * renderer.
 */
final class QuoteLetterPdfRenderer {

	private const MARGIN  = 44.0;
	private const BOTTOM  = 780.0;

	public function __construct( private readonly PdfCanvas $canvas ) {
	}

	/**
	 * @param array<string,mixed> $quote
	 * @param array<string,mixed> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 */
	public function render( array $quote, array $company, ?array $logo = null ): string {
		$isDanish = ( $company['locale'] ?? 'en_US' ) === 'da_DK';
		$pageW    = $this->canvas->pageWidth();
		$innerW   = $pageW - ( 2 * self::MARGIN );

		$pages  = array();
		$stream = '';
		$pageNo = 1;
		$y      = $this->drawLetterhead( $stream, $quote, $company, $isDanish, $logo );
		$y      = $this->drawReference( $stream, $quote, $company, $y, $isDanish );
		$y      = $this->drawParagraph( $stream, $isDanish ? 'Historik:' : 'History:', (string) ( $quote['history_text'] ?? '' ), $y, $innerW );
		$y      = $this->drawParagraph( $stream, $isDanish ? 'Tilbud:' : 'Offer:', $this->substitute( (string) ( $quote['introduction'] ?? '' ), $company ), $y, $innerW );

		$phases = is_array( $quote['phases'] ?? null ) ? $quote['phases'] : array();
		if ( $phases !== array() ) {
			[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 40, $pages, $pageNo, $quote, $company, $isDanish );
			$this->label( $stream, self::MARGIN, $y, $isDanish ? 'FASER I FORLØBET' : 'PROJECT PHASES' );
			$y += 16;
			foreach ( $phases as $index => $phase ) {
				if ( ! is_array( $phase ) ) {
					continue;
				}
				$title       = (string) ( $phase['title'] ?? '' );
				$description = (string) ( $phase['description'] ?? '' );
				$descLines   = $this->canvas->wrapText( $description, $innerW - 130, 9 );
				$rowHeight   = max( 20.0, ( count( $descLines ) * 12.0 ) + 6.0 );
				[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, $rowHeight, $pages, $pageNo, $quote, $company, $isDanish );
				$this->canvas->text( $stream, self::MARGIN, $y + 9, 9.5, ( (int) $index + 1 ) . '. ' . $title, true, 'left', 120 );
				$ly = $y + 9;
				foreach ( $descLines as $line ) {
					$this->canvas->text( $stream, self::MARGIN + 130, $ly, 9, $line, false, 'left', $innerW - 130 );
					$ly += 12.0;
				}
				$y += $rowHeight;
			}
			$y += 10;
		}

		$includes = is_array( $quote['includes'] ?? null ) ? $quote['includes'] : array();
		if ( $includes !== array() ) {
			[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 40, $pages, $pageNo, $quote, $company, $isDanish );
			$this->label( $stream, self::MARGIN, $y, $isDanish ? 'INDEHOLDT I TILBUDDET' : 'INCLUDED IN THIS OFFER' );
			$y += 16;
			foreach ( $includes as $include ) {
				if ( ! is_array( $include ) ) {
					continue;
				}
				$label     = (string) ( $include['label'] ?? '' );
				$included  = ! empty( $include['included'] );
				$lines     = $this->canvas->wrapText( $label, $innerW - 20, 9 );
				$rowHeight = max( 14.0, count( $lines ) * 12.0 );
				[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, $rowHeight, $pages, $pageNo, $quote, $company, $isDanish );
				$mark = $included ? ( $isDanish ? 'Indeholdt' : 'Included' ) : '–';
				[$mr, $mg, $mb] = $included ? array( 0.12, 0.5, 0.24 ) : array( 0.55, 0.58, 0.62 );
				$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $y + 9, 8.5, $mark, true, 'right', 70 );
				$ly = $y + 9;
				foreach ( $lines as $line ) {
					$this->canvas->text( $stream, self::MARGIN, $ly, 9, $line, false, 'left', $innerW - 90 );
					$ly += 12.0;
				}
				$y += $rowHeight;
			}
			$y += 10;
		}

		[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 90, $pages, $pageNo, $quote, $company, $isDanish );
		$y = $this->drawTotals( $stream, $quote, $y, $isDanish );

		$terms = trim( (string) ( $quote['payment_terms'] ?? '' ) . "\n" . (string) ( $quote['terms'] ?? '' ) );
		if ( $terms !== '' ) {
			[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 50, $pages, $pageNo, $quote, $company, $isDanish );
			$this->label( $stream, self::MARGIN, $y, $isDanish ? 'VILKÅR' : 'TERMS' );
			$y += 16;
			$termLines = $this->canvas->wrapText( $terms, $innerW, 9, true );
			foreach ( array_slice( $termLines, 0, 10 ) as $line ) {
				[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 12, $pages, $pageNo, $quote, $company, $isDanish );
				$this->canvas->text( $stream, self::MARGIN, $y + 9, 9, $line, false, 'left', $innerW );
				$y += 12;
			}
			/*
			 * Luft nok til at underskriften ikke ligner en linje mere i
			 * vilkårene. Otte punkter var mindre end afstanden mellem to
			 * linjer i selve afsnittet, så "Med venlig hilsen" lagde sig
			 * op ad den sidste betingelse.
			 */
			$y += 26;
		}

		[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, 110, $pages, $pageNo, $quote, $company, $isDanish );
		$this->drawSignature( $stream, $quote, $company, $y, $isDanish );

		$pages[] = $stream;
		return $this->canvas->assemblePdf( $pages );
	}

	/**
	 * @param array<string,mixed> $quote
	 * @param array<string,mixed> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 */
	private function drawLetterhead( string &$stream, array $quote, array $company, bool $isDanish, ?array $logo = null ): float {
		[$r, $g, $b] = $this->canvas->hexToRgb( (string) ( $company['primary_color'] ?? '#14243a' ) );
		$this->canvas->fillRect( $stream, 0, 0, $this->canvas->pageWidth(), 10, $r, $g, $b );
		$top = 32.0;

		// With a logo, it stands in for the company name/address entirely -
		// showing both is redundant, so the text block is skipped and the
		// logo is drawn larger since it no longer shares the row with text.
		$ay = $top + 16;
		if ( $logo !== null ) {
			[$logoW, $logoH] = $this->canvas->fitBox( $logo['width'], $logo['height'], 160.0, 46.0 );
			if ( $logoW > 0 && $logoH > 0 ) {
				$this->canvas->image( $stream, $logo['name'], self::MARGIN, $top - 8, $logoW, $logoH );
				$ay = max( $ay, ( $top - 8 ) + $logoH );
			} else {
				$logo = null; // fitBox() failed (degenerate size) - fall back to the text header below.
			}
		}
		if ( $logo === null ) {
			$displayName = trim( (string) ( $company['display_name'] ?? '' ) ) ?: ( $isDanish ? 'Firma' : 'Company' );
			$this->canvas->text( $stream, self::MARGIN, $top, 16, $displayName, true, 'left', 300 );
			$companyAddress = trim( (string) ( $company['address'] ?? '' ) );
			$ay             = $top + 16;
			foreach ( $this->canvas->wrapText( $companyAddress, 260, 8.5, true ) as $line ) {
				$this->canvas->text( $stream, self::MARGIN, $ay, 8.5, $line, false, 'left', 260 );
				$ay += 11;
			}
		}

		$isDraft = ( ( $quote['status'] ?? 'draft' ) === 'draft' );
		$label   = $isDraft ? ( $isDanish ? 'TILBUDSKLADDE' : 'DRAFT QUOTE' ) : ( $isDanish ? 'TILBUD' : 'QUOTE' );
		$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $top - 4, 22, $label, true, 'right' );
		// A draft with no quote number yet would otherwise fall back to the
		// word "Kladde"/"Draft" here, repeating what TILBUDSKLADDE/DRAFT
		// QUOTE above already says - so only draw this line when there is an
		// actual number (or the quote is no longer a draft).
		$number = trim( (string) ( $quote['quote_number'] ?? '' ) );
		if ( $number !== '' ) {
			$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $top + 22, 10, $number, true, 'right' );
		} elseif ( ! $isDraft ) {
			$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $top + 22, 10, $isDanish ? 'Kladde' : 'Draft', true, 'right' );
		}
		$date = $this->formatDate( (string) ( $quote['quote_date'] ?? '' ), $isDanish );
		if ( $date !== '' ) {
			$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $top + 36, 9, $date, false, 'right' );
		}
		$bottom = max( $ay + 6, $top + 54 );
		$this->canvas->line( $stream, self::MARGIN, $bottom, $this->canvas->pageWidth() - self::MARGIN, $bottom, 0.8, $r, $g, $b );
		return $bottom + 20;
	}

	/** @param array<string,mixed> $quote @param array<string,mixed> $company */
	private function drawReference( string &$stream, array $quote, array $company, float $y, bool $isDanish ): float {
		$customer = is_array( $quote['customer'] ?? null ) ? $quote['customer'] : array();
		$rows     = array();
		$rows[]        = array( $isDanish ? 'Kunde' : 'Customer', ContactPii::displayName( $customer ) );
		$contactPerson = trim( (string) ( $customer['contact_person'] ?? '' ) );
		if ( $contactPerson !== '' ) {
			$rows[] = array( 'Att.', $contactPerson );
		}
		if ( trim( (string) ( $quote['title'] ?? '' ) ) !== '' ) {
			$rows[] = array( $isDanish ? 'Vedr.' : 'Re.', (string) $quote['title'] );
		}
		// The work address is what the quote is about; fall back to billing only
		// when the quote carries no work address of its own.
		$address = trim( (string) ( $quote['work_address'] ?? '' ) );
		if ( $address === '' ) {
			$address = trim( (string) ( $quote['billing_address'] ?? '' ) );
		}
		if ( $address !== '' ) {
			$rows[] = array( $isDanish ? 'Adresse' : 'Address', str_replace( "\n", ', ', $address ) );
		}
		if ( trim( (string) ( $quote['architect'] ?? '' ) ) !== '' ) {
			$rows[] = array( $isDanish ? 'Arkitekt' : 'Architect', (string) $quote['architect'] );
		}
		if ( trim( (string) ( $quote['contractor'] ?? '' ) ) !== '' ) {
			$rows[] = array( $isDanish ? 'Entreprenør' : 'Contractor', (string) $quote['contractor'] );
		}
		$customerVat = trim( (string) ( $customer['cvr'] ?? '' ) );
		if ( $customerVat !== '' ) {
			$rows[] = array( (string) ( $company['tax_id_label'] ?? ( $isDanish ? 'CVR' : 'VAT' ) ), $customerVat );
		}
		foreach ( $rows as [$label, $value] ) {
			if ( trim( $value ) === '' ) {
				continue;
			}
			$this->canvas->text( $stream, self::MARGIN, $y + 8, 9, $label . ':', true, 'left', 90 );
			$this->canvas->text( $stream, self::MARGIN + 96, $y + 8, 9, $value, false, 'left', $this->canvas->pageWidth() - self::MARGIN - ( self::MARGIN + 96 ) );
			$y += 15;
		}
		return $y + 10;
	}

	private function drawParagraph( string &$stream, string $label, string $text, float $y, float $innerW ): float {
		$text = trim( $text );
		if ( $text === '' ) {
			return $y;
		}
		$this->canvas->text( $stream, self::MARGIN, $y + 8, 9.5, $label, true, 'left', 90 );
		$lines = $this->canvas->wrapText( $text, $innerW - 96, 9.5, true );
		$ly    = $y + 8;
		foreach ( $lines as $line ) {
			$this->canvas->text( $stream, self::MARGIN + 96, $ly, 9.5, $line, false, 'left', $innerW - 96 );
			$ly += 13;
		}
		return max( $ly, $y + 21 ) + 8;
	}

	/** @param array<string,mixed> $quote */
	private function drawTotals( string &$stream, array $quote, float $y, bool $isDanish ): float {
		$x = $this->canvas->pageWidth() - self::MARGIN - 220;
		$w = 220.0;
		[$r, $g, $b] = array( 0.08, 0.14, 0.23 );

		$rowSize = 9.5;
		$rowGap  = 18.0;

		$subtotalLabel = $isDanish ? 'Ekskl. moms' : 'Excl. VAT';
		$vatLabel      = $isDanish ? 'Moms' : 'VAT';
		$totalLabel    = $isDanish ? 'Pris i alt' : 'Total price';

		$this->canvas->text( $stream, $x, $y, $rowSize, $subtotalLabel, false );
		$this->canvas->text( $stream, $x + $w, $y, $rowSize, $this->formatMoney( (int) ( $quote['subtotal_minor'] ?? 0 ), $quote, $isDanish ), false, 'right' );
		$y += $rowGap;

		$this->canvas->text( $stream, $x, $y, $rowSize, $vatLabel, false );
		$this->canvas->text( $stream, $x + $w, $y, $rowSize, $this->formatMoney( (int) ( $quote['vat_minor'] ?? 0 ), $quote, $isDanish ), false, 'right' );
		$vatBottom = $y + $rowSize;
		$y        += $rowGap;

		// The divider belongs in the gap between the VAT row and the total
		// row below it, clear of both rows' text (a fixed offset here used
		// to land inside the VAT row's descenders - see the "Moms" cut).
		$lineTop = $vatBottom + ( ( $y - $vatBottom ) / 2 );
		$this->canvas->line( $stream, $x, $lineTop, $x + $w, $lineTop, 1.2, $r, $g, $b );

		$totalSize = 11.0;
		$this->canvas->text( $stream, $x, $y + 4, $totalSize, $totalLabel, true );
		$this->canvas->text( $stream, $x + $w, $y + 4, $totalSize, $this->formatMoney( (int) ( $quote['total_minor'] ?? 0 ), $quote, $isDanish ), true, 'right' );

		return $y + $totalSize + 16;
	}

	/** @param array<string,mixed> $quote @param array<string,mixed> $company */
	private function drawSignature( string &$stream, array $quote, array $company, float $y, bool $isDanish ): void {
		$this->canvas->text( $stream, self::MARGIN, $y, 9.5, $isDanish ? 'Med venlig hilsen' : 'Kind regards', false );
		$this->canvas->text( $stream, self::MARGIN, $y + 14, 10, trim( (string) ( $quote['responsible'] ?? '' ) ) ?: (string) ( $company['display_name'] ?? '' ), true );
		$this->canvas->text( $stream, self::MARGIN, $y + 27, 9, (string) ( $company['display_name'] ?? '' ), false );

		$sigY  = $y + 62;
		$colW  = ( $this->canvas->pageWidth() - ( 2 * self::MARGIN ) - 30 ) / 2;
		$leftX  = self::MARGIN;
		$rightX = self::MARGIN + $colW + 30;
		$this->canvas->line( $stream, $leftX, $sigY, $leftX + $colW, $sigY, 0.6, 0.6, 0.63, 0.66 );
		$this->canvas->line( $stream, $rightX, $sigY, $rightX + $colW, $sigY, 0.6, 0.6, 0.63, 0.66 );
		$this->canvas->text( $stream, $leftX, $sigY + 12, 8.5, $isDanish ? 'Kunde, dato og underskrift' : 'Customer, date and signature', false );
		$this->canvas->text( $stream, $rightX, $sigY + 12, 8.5, ( trim( (string) ( $company['legal_name'] ?? '' ) ) ?: ( $isDanish ? 'Udbyder' : 'Provider' ) ) . ', ' . ( $isDanish ? 'dato og underskrift' : 'date and signature' ), false );
	}

	private function label( string &$stream, float $x, float $top, string $text ): void {
		$this->canvas->text( $stream, $x, $top, 8, $text, true );
	}

	/**
	 * Advances to a new page when the given block would not fit above the
	 * bottom margin. Mirrors InvoicePdfService::buildPages()'s pagination
	 * approach: finish the current stream, start a fresh one with its own
	 * (lighter) header, and reset the running Y position.
	 *
	 * @param list<string> $pages
	 * @param array<string,mixed> $quote
	 * @param array<string,mixed> $company
	 * @return array{0:string,1:float,2:list<string>,3:int}
	 */
	private function ensureSpace( string $stream, float $y, float $needed, array $pages, int $pageNo, array $quote, array $company, bool $isDanish ): array {
		if ( $y + $needed <= self::BOTTOM ) {
			return array( $stream, $y, $pages, $pageNo );
		}
		$this->drawFooter( $stream, $company, $pageNo, $isDanish );
		$pages[] = $stream;
		++$pageNo;
		$stream = '';
		[$r, $g, $b] = $this->canvas->hexToRgb( (string) ( $company['primary_color'] ?? '#14243a' ) );
		$this->canvas->fillRect( $stream, 0, 0, $this->canvas->pageWidth(), 10, $r, $g, $b );
		$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, 24, 8, ( $isDanish ? 'Side ' : 'Page ' ) . $pageNo, false, 'right' );
		$y = 50.0;
		return array( $stream, $y, $pages, $pageNo );
	}

	/** @param array<string,mixed> $company */
	private function drawFooter( string &$stream, array $company, int $pageNo, bool $isDanish ): void {
		$y = 800.0;
		$this->canvas->line( $stream, self::MARGIN, $y, $this->canvas->pageWidth() - self::MARGIN, $y, 0.4, 0.82, 0.84, 0.87 );
		$parts = array_filter(
			array(
				trim( (string) ( $company['legal_name'] ?? '' ) ),
				( $company['cvr'] ?? '' ) !== '' ? (string) ( $company['tax_id_label'] ?? 'CVR' ) . ' ' . $company['cvr'] : '',
				trim( (string) ( $company['email'] ?? '' ) ),
			)
		);
		$this->canvas->text( $stream, self::MARGIN, $y + 10, 7.5, implode( ' · ', $parts ), false, 'left', 430 );
		$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $y + 10, 7.5, ( $isDanish ? 'Side ' : 'Page ' ) . $pageNo, false, 'right' );
	}

	/** Replaces {company_name} in template text, matching CompanySettings::mailDefaults() placeholder style. @param array<string,mixed> $company */
	private function substitute( string $text, array $company ): string {
		return str_replace( '{company_name}', (string) ( $company['display_name'] ?? '' ), $text );
	}

	/** @param array<string,mixed> $quote */
	private function formatMoney( int $minor, array $quote, bool $isDanish ): string {
		if ( $isDanish ) {
			return number_format( $minor / 100, 2, ',', '.' ) . ' kr.';
		}
		return number_format( $minor / 100, 2, '.', ',' ) . ' ' . (string) ( $quote['currency'] ?? 'EUR' );
	}

	private function formatDate( string $date, bool $isDanish ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches ) ) {
			return '';
		}
		return $isDanish ? $matches[3] . '.' . $matches[2] . '.' . $matches[1] : $matches[3] . '/' . $matches[2] . '/' . $matches[1];
	}
}
