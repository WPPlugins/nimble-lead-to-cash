<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Pdf;

/**
 * Low-level, dependency-free PDF drawing primitives and object-graph
 * assembly, extracted out of InvoicePdfService so a second renderer (the
 * quote "letter" layout) can reuse the exact same primitives without
 * duplicating them or risking drift between the two renderers.
 *
 * Every method here is a direct, behaviour-preserving move of what used to
 * be private methods on InvoicePdfService: same math, same PDF operators,
 * same output bytes for the same input.
 */
final class PdfCanvas {

	/** @var array<string,array{data:string,width:int,height:int}> */
	private array $images = array();

	public function __construct(
		private readonly float $pageWidth = 595.28,
		private readonly float $pageHeight = 841.89
	) {
	}

	public function pageWidth(): float {
		return $this->pageWidth;
	}

	public function pageHeight(): float {
		return $this->pageHeight;
	}

	public function text( string &$stream, float $x, float $top, float $size, string $text, bool $bold = false, string $align = 'left', ?float $maxWidth = null ): void {
		$encoded = $this->encodeText( $text );
		if ( $encoded === '' ) {
			return;
		}
		$width = $this->estimateWidth( $encoded, $size );
		if ( $maxWidth !== null && $width > $maxWidth ) {
			$encoded = $this->truncateEncoded( $encoded, $maxWidth, $size );
			$width   = $this->estimateWidth( $encoded, $size );
		}
		if ( $align === 'right' ) {
			$x -= $width;
		} elseif ( $align === 'center' ) {
			$x -= ( $width / 2 );
		}
		$y       = $this->pageHeight - $top - $size;
		$font    = $bold ? 'F2' : 'F1';
		$stream .= sprintf( "0.090 0.125 0.200 rg BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $y, $this->escapePdfString( $encoded ) );
	}

	public function line( string &$stream, float $x1, float $top1, float $x2, float $top2, float $width, float $r, float $g, float $b ): void {
		$y1      = $this->pageHeight - $top1;
		$y2      = $this->pageHeight - $top2;
		$stream .= sprintf( "%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $r, $g, $b, $width, $x1, $y1, $x2, $y2 );
	}

	public function fillRect( string &$stream, float $x, float $top, float $width, float $height, float $r, float $g, float $b ): void {
		$y       = $this->pageHeight - $top - $height;
		$stream .= sprintf( "%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $r, $g, $b, $x, $y, $width, $height );
	}

	/**
	 * Registers a JPEG image (raw DCTDecode-compatible bytes, as produced by
	 * PHP's imagejpeg()) for use as a PDF image XObject and returns its
	 * resource name (e.g. "Im1") for use with image(). Safe to call more
	 * than once with the same logo across a single render — each call adds
	 * a new resource, so callers that render more than one document with
	 * this canvas should call resetImages() between documents.
	 */
	public function registerImage( string $jpegData, int $width, int $height ): string {
		$name                  = 'Im' . ( count( $this->images ) + 1 );
		$this->images[ $name ] = array(
			'data'       => $jpegData,
			'width'      => $width,
			'height'     => $height,
			'colorspace' => 'DeviceRGB',
			'filter'     => 'DCTDecode',
		);
		return $name;
	}

	/**
	 * Registers a lossless 8-bit greyscale image (deflated raw samples).
	 *
	 * JPEG is the wrong container for a QR code: quality-85 ringing around the
	 * hard black/white edges is exactly the noise a scanner has to fight. Raw
	 * greyscale under FlateDecode is lossless, and a two-tone image deflates to
	 * a fraction of the JPEG's size anyway.
	 */
	public function registerGrayImage( string $deflatedSamples, int $width, int $height ): string {
		$name                  = 'Im' . ( count( $this->images ) + 1 );
		$this->images[ $name ] = array(
			'data'       => $deflatedSamples,
			'width'      => $width,
			'height'     => $height,
			'colorspace' => 'DeviceGray',
			'filter'     => 'FlateDecode',
		);
		return $name;
	}

	/** Clears previously registered images. Call before rendering a new document with a reused canvas. */
	public function resetImages(): void {
		$this->images = array();
	}

	/**
	 * Draws a previously registered image at the given position, scaled to
	 * $width x $height (aspect ratio is the caller's responsibility - see
	 * fitBox()). $top is the distance from the page top to the top of the
	 * image, matching text()'s coordinate convention.
	 */
	public function image( string &$stream, string $name, float $x, float $top, float $width, float $height ): void {
		if ( ! isset( $this->images[ $name ] ) || $width <= 0 || $height <= 0 ) {
			return;
		}
		$y       = $this->pageHeight - $top - $height;
		$stream .= sprintf( "q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $width, $height, $x, $y, $name );
	}

	/**
	 * Scales a $naturalWidth x $naturalHeight box down to fit within
	 * $maxWidth x $maxHeight while preserving aspect ratio (never scales up).
	 *
	 * @return array{0:float,1:float}
	 */
	public function fitBox( int $naturalWidth, int $naturalHeight, float $maxWidth, float $maxHeight ): array {
		if ( $naturalWidth < 1 || $naturalHeight < 1 ) {
			return array( 0.0, 0.0 );
		}
		$scale = min( 1.0, $maxWidth / $naturalWidth, $maxHeight / $naturalHeight );
		return array( $naturalWidth * $scale, $naturalHeight * $scale );
	}

	/** @return list<string> */
	public function wrapText( string $text, float $maxWidth, float $size, bool $preserveBreaks = false ): array {
		$text = trim( str_replace( "\r", '', $text ) );
		if ( $text === '' ) {
			return array( '' );
		}
		$paragraphs = $preserveBreaks ? explode( "\n", $text ) : array( preg_replace( '/\s+/u', ' ', $text ) ?: $text );
		$result     = array();
		foreach ( $paragraphs as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( $paragraph === '' ) {
				$result[] = '';
				continue;
			}
			$words = preg_split( '/\s+/u', $paragraph ) ?: array( $paragraph );
			$line  = '';
			foreach ( $words as $word ) {
				$candidate = $line === '' ? $word : $line . ' ' . $word;
				$encoded   = $this->encodeText( $candidate );
				if ( $line !== '' && $this->estimateWidth( $encoded, $size ) > $maxWidth ) {
					$result[] = $line;
					$line     = $word;
				} else {
					$line = $candidate;
				}
			}
			if ( $line !== '' ) {
				$result[] = $line;
			}
		}
		return $result === array() ? array( '' ) : $result;
	}

	public function estimateWidth( string $encoded, float $size ): float {
		return strlen( $encoded ) * $size * 0.49;
	}

	public function truncateEncoded( string $encoded, float $maxWidth, float $size ): string {
		$maxChars = max( 1, (int) floor( $maxWidth / ( $size * 0.49 ) ) );
		return strlen( $encoded ) <= $maxChars ? $encoded : substr( $encoded, 0, max( 1, $maxChars - 3 ) ) . '...';
	}

	public function encodeText( string $text ): string {
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text ) ?? $text;
		if ( function_exists( 'iconv' ) ) {
			$converted = iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text );
			if ( is_string( $converted ) ) {
				return $converted;
			}
		}
		return strtr(
			$text,
			array(
				'æ' => 'ae',
				'ø' => 'oe',
				'å' => 'aa',
				'Æ' => 'AE',
				'Ø' => 'OE',
				'Å' => 'AA',
			)
		);
	}

	public function escapePdfString( string $text ): string {
		return str_replace( array( '\\', '(', ')', "\n", "\r" ), array( '\\\\', '\\(', '\\)', ' ', ' ' ), $text );
	}

	/** @return array{0:float,1:float,2:float} */
	public function hexToRgb( string $hex ): array {
		$hex = ltrim( $hex, '#' );
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			$hex = '14243a';
		}
		return array( hexdec( substr( $hex, 0, 2 ) ) / 255, hexdec( substr( $hex, 2, 2 ) ) / 255, hexdec( substr( $hex, 4, 2 ) ) / 255 );
	}

	/** @param list<string> $pages */
	public function assemblePdf( array $pages ): string {
		$objects    = array();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

		$imageIds = array();
		foreach ( $this->images as $name => $image ) {
			$imageId               = count( $objects ) + 1;
			$objects[ $imageId ]   = '<< /Type /XObject /Subtype /Image /Width ' . $image['width'] . ' /Height ' . $image['height']
				. ' /ColorSpace /' . ( $image['colorspace'] ?? 'DeviceRGB' )
				. ' /BitsPerComponent 8 /Filter /' . ( $image['filter'] ?? 'DCTDecode' )
				. ' /Length ' . strlen( $image['data'] ) . " >>\nstream\n" . $image['data'] . "\nendstream";
			$imageIds[ $name ]     = $imageId;
		}
		$xobjectResources = '';
		if ( $imageIds !== array() ) {
			$entries = array();
			foreach ( $imageIds as $name => $id ) {
				$entries[] = '/' . $name . ' ' . $id . ' 0 R';
			}
			$xobjectResources = ' /XObject << ' . implode( ' ', $entries ) . ' >>';
		}

		$pageIds = array();

		foreach ( $pages as $stream ) {
			$contentId             = count( $objects ) + 1;
			$objects[ $contentId ] = '<< /Length ' . strlen( $stream ) . ">>\nstream\n" . $stream . 'endstream';
			$pageId                = count( $objects ) + 1;
			$objects[ $pageId ]    = sprintf(
				'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >>%s >> /Contents %d 0 R >>',
				$this->pageWidth,
				$this->pageHeight,
				$xobjectResources,
				$contentId
			);
			$pageIds[]             = $pageId;
		}

		$kids       = implode( ' ', array_map( static fn ( int $id ): string => $id . ' 0 R', $pageIds ) );
		$objects[2] = '<< /Type /Pages /Count ' . count( $pageIds ) . ' /Kids [' . $kids . '] >>';
		ksort( $objects );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array( 0 );
		foreach ( $objects as $id => $object ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $object . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$pdf .= 'xref' . "\n0 " . ( count( $objects ) + 1 ) . "\n";
		$pdf .= "0000000000 65535 f \n";
		for ( $id = 1; $id <= count( $objects ); $id++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] );
		}
		$pdf .= 'trailer' . "\n<< /Size " . ( count( $objects ) + 1 ) . " /Root 1 0 R >>\n";
		$pdf .= 'startxref' . "\n" . $xref . "\n%%EOF\n";
		return $pdf;
	}
}
