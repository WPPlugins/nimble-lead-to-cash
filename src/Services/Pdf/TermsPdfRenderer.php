<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Pdf;

/**
 * Renders the written terms of trade as a standalone PDF.
 *
 * Used only when no terms PDF has been uploaded: the settings textarea is the
 * simple option for a company that has its terms as text rather than as a
 * finished document. The layout deliberately mirrors the quote letter's
 * letterhead and footer so the attachment looks like it came from the same
 * company as the invoice it travels with.
 *
 * Headings: a short line standing on its own - blank line above and below - is
 * drawn bold. That is the whole formatting language; the field is plain text,
 * and guessing more would be guessing wrong.
 */
final class TermsPdfRenderer {

	private const MARGIN = 44.0;
	private const BOTTOM = 780.0;
	private const BODY_SIZE = 9.5;
	private const LINE_HEIGHT = 13.0;

	/**
	 * A ceiling on how long the document can get. The written terms are capped
	 * at CompanySettings::MAX_TERMS_LENGTH, so this is only reached by text that
	 * is almost all short lines - but an attachment that grows without limit is
	 * an attachment mail relays reject.
	 */
	private const MAX_PAGES = 40;

	public function __construct( private readonly PdfCanvas $canvas ) {
	}

	/**
	 * @param array<string,mixed> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 */
	public function render( array $company, string $text, ?array $logo = null ): string {
		$isDanish = ( $company['locale'] ?? 'en_US' ) === 'da_DK';
		$innerW   = $this->canvas->pageWidth() - ( 2 * self::MARGIN );

		$pages  = array();
		$stream = '';
		$pageNo = 1;
		$y      = $this->drawLetterhead( $stream, $company, $isDanish, $logo );

		foreach ( $this->paragraphs( $text ) as $paragraph ) {
			if ( $paragraph['text'] === '' ) {
				// A blank line is spacing, never a page of its own.
				$y += self::LINE_HEIGHT * 0.6;
				continue;
			}

			$size  = $paragraph['heading'] ? self::BODY_SIZE + 1.5 : self::BODY_SIZE;
			$lines = $this->breakLongWords( $this->canvas->wrapText( $paragraph['text'], $innerW, $size ), $innerW, $size );
			if ( $paragraph['heading'] ) {
				$y += 6;
			}
			foreach ( $lines as $line ) {
				if ( $pageNo >= self::MAX_PAGES && $y + self::LINE_HEIGHT > self::BOTTOM ) {
					// The ceiling, checked here so it stops at the foot of the last
					// allowed page rather than opening an empty one.
					break 2;
				}
				[$stream, $y, $pages, $pageNo] = $this->ensureSpace( $stream, $y, self::LINE_HEIGHT, $pages, $pageNo, $company, $isDanish );
				$this->canvas->text( $stream, self::MARGIN, $y, $size, $line, $paragraph['heading'], 'left', $innerW );
				$y += self::LINE_HEIGHT;
			}
		}

		$this->drawFooter( $stream, $company, $pageNo, $isDanish );
		$pages[] = $stream;

		return $this->canvas->assemblePdf( $pages );
	}

	/**
	 * Splits the text into paragraphs, marking the ones that read as headings.
	 *
	 * @return list<array{text:string,heading:bool}>
	 */
	private function paragraphs( string $text ): array {
		$normalised = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$lines      = explode( "\n", $normalised );
		$count      = count( $lines );
		$paragraphs = array();

		foreach ( $lines as $index => $line ) {
			$trimmed = trim( $line );
			if ( $trimmed === '' ) {
				$paragraphs[] = array(
					'text'    => '',
					'heading' => false,
				);
				continue;
			}

			/*
			 * A heading is a short line standing alone: blank above and blank below.
			 * The last line of the document has nothing below it, which is not the
			 * same thing as a blank line, so it is never treated as a heading.
			 */
			$previous = $index > 0 ? trim( $lines[ $index - 1 ] ) : '';
			$next     = $index + 1 < $count ? trim( $lines[ $index + 1 ] ) : null;
			$heading  = $next === ''
				&& ( $index === 0 || $previous === '' )
				&& mb_strlen( $trimmed ) <= 60
				&& ! str_ends_with( $trimmed, '.' );

			$paragraphs[] = array(
				'text'    => $trimmed,
				'heading' => $heading,
			);
		}

		return $paragraphs;
	}

	/**
	 * Splits a word that is wider than the line.
	 *
	 * wrapText() never breaks inside a word, and text() then truncates anything
	 * over-wide to "...". In a quote letter that costs a word; here it would
	 * silently delete part of a legally operative document - a long URL to a
	 * privacy policy, say - so over-long tokens are cut at the character instead.
	 *
	 * @param list<string> $lines
	 * @return list<string>
	 */
	private function breakLongWords( array $lines, float $maxWidth, float $size ): array {
		$out = array();
		foreach ( $lines as $line ) {
			if ( $line === '' ) {
				$out[] = '';
				continue;
			}
			while ( $line !== '' ) {
				if ( $this->canvas->estimateWidth( $this->canvas->encodeText( $line ), $size ) <= $maxWidth ) {
					$out[] = $line;
					break;
				}
				// estimateWidth() is a per-character approximation, so the same
				// approximation gives the number of characters that fit.
				$fits   = max( 1, (int) floor( $maxWidth / max( 0.01, $size * 0.49 ) ) );
				$out[]  = mb_substr( $line, 0, $fits );
				$line   = mb_substr( $line, $fits );
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $company
	 * @param array{name:string,width:int,height:int}|null $logo
	 */
	private function drawLetterhead( string &$stream, array $company, bool $isDanish, ?array $logo = null ): float {
		[$r, $g, $b] = $this->canvas->hexToRgb( (string) ( $company['primary_color'] ?? '#14243a' ) );
		$this->canvas->fillRect( $stream, 0, 0, $this->canvas->pageWidth(), 10, $r, $g, $b );
		$top = 32.0;

		$ay = $top + 16;
		if ( $logo !== null ) {
			[$logoW, $logoH] = $this->canvas->fitBox( $logo['width'], $logo['height'], 160.0, 46.0 );
			if ( $logoW > 0 && $logoH > 0 ) {
				$this->canvas->image( $stream, $logo['name'], self::MARGIN, $top - 8, $logoW, $logoH );
				$ay = max( $ay, ( $top - 8 ) + $logoH );
			} else {
				$logo = null; // fitBox() failed on a degenerate size - fall back to text.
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

		$title = $isDanish ? 'HANDELSBETINGELSER' : 'TERMS OF TRADE';
		$this->canvas->text( $stream, $this->canvas->pageWidth() - self::MARGIN, $top - 4, 15, $title, true, 'right' );

		$bottom = max( $ay + 6, $top + 54 );
		$this->canvas->line( $stream, self::MARGIN, $bottom, $this->canvas->pageWidth() - self::MARGIN, $bottom, 0.8, $r, $g, $b );
		return $bottom + 20;
	}

	/**
	 * @param list<string> $pages
	 * @param array<string,mixed> $company
	 * @return array{0:string,1:float,2:list<string>,3:int}
	 */
	private function ensureSpace( string $stream, float $y, float $needed, array $pages, int $pageNo, array $company, bool $isDanish ): array {
		if ( $y + $needed <= self::BOTTOM ) {
			return array( $stream, $y, $pages, $pageNo );
		}
		$this->drawFooter( $stream, $company, $pageNo, $isDanish );
		$pages[] = $stream;
		++$pageNo;
		$stream      = '';
		[$r, $g, $b] = $this->canvas->hexToRgb( (string) ( $company['primary_color'] ?? '#14243a' ) );
		$this->canvas->fillRect( $stream, 0, 0, $this->canvas->pageWidth(), 10, $r, $g, $b );
		// No page number here: drawFooter() already puts one at the foot of
		// every page, including this one.
		return array( $stream, 50.0, $pages, $pageNo );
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
}
