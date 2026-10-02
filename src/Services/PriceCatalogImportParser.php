<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads an uploaded price list file (CSV, TXT, JSON, XML or XLSX) into a
 * flat list of price-catalog rows. CSV/TXT/XLSX use a fixed column order
 * (Category, Name, Unit, Price, Flags); JSON/XML use named fields instead,
 * since those formats carry their own field names.
 *
 * This intentionally does not depend on a spreadsheet library: XLSX is a
 * zip of XML parts, and PHP's bundled zip/SimpleXML extensions are enough
 * to read a single worksheet's cell values and shared strings.
 */
final class PriceCatalogImportParser {

	private const MAX_SIZE = 5242880; // 5 MB is generous for a price list.

	/**
	 * @param array<string,mixed> $file A single entry from $request->get_file_params(), e.g. $files['file'].
	 * @return list<array<string,mixed>>
	 */
	public function parse( array $file ): array {
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( (string) ( $file['tmp_name'] ?? '' ) ) ) {
			throw new RuntimeException( 'The upload was not received correctly.' );
		}
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 || $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The file may not exceed 5 MB.' );
		}
		$name = sanitize_file_name( (string) ( $file['name'] ?? 'price-list' ) );
		$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		$path = (string) $file['tmp_name'];

		$rows = match ( $ext ) {
			'csv', 'txt' => $this->parseDelimited( $path ),
			'json'       => $this->parseJson( $path ),
			'xml'        => $this->parseXml( $path ),
			'xlsx'       => $this->parseXlsx( $path ),
			default      => throw new RuntimeException( 'The file type is not supported. Use CSV, TXT, JSON, XML or XLSX.' ),
		};

		if ( $rows === array() ) {
			throw new RuntimeException( 'No valid price list rows were found in the file.' );
		}
		return $rows;
	}

	// --- CSV / TXT: fixed columns, Category, Name, Unit, Price, Flags ---

	/**
	 * @return list<array<string,mixed>>
	 *
	 * Filen laeses hel med WP_Filesystem frem for med et haandtag. En prisliste
	 * er et par hundrede linjer, saa der er intet at spare ved at laese den
	 * stykvis - og WordPress' egne filfunktioner er det, der virker paa de
	 * vaerter, hvor PHP's egne er spaerret. fgetcsv() bruges stadig, men paa en
	 * stroem i hukommelsen, saa citattegn og linjeskift inde i et felt bliver
	 * haandteret af den samme parser som foer.
	 */
	private function parseDelimited( string $path ): array {
		global $wp_filesystem;
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! $wp_filesystem instanceof \WP_Filesystem_Base && ! WP_Filesystem() ) {
			return array();
		}
		$indhold = $wp_filesystem->get_contents( $path );
		if ( ! is_string( $indhold ) || '' === $indhold ) {
			return array();
		}

		$handle = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream, not a filesystem path.
		if ( $handle === false ) {
			return array();
		}
		fwrite( $handle, $indhold ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.
		rewind( $handle );

		$first = fgets( $handle );
		if ( $first === false ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
			return array();
		}
		rewind( $handle );
		$delimiter = $this->detectDelimiter( $first );

		$rows = array();
		while ( ( $cells = fgetcsv( $handle, 0, $delimiter ) ) !== false ) {
			if ( $cells === array( null ) ) {
				continue; // blank line
			}
			$cells = array_map( static fn( $cell ) => trim( (string) $cell ), $cells );
			if ( array_filter( $cells, static fn( $cell ) => $cell !== '' ) === array() ) {
				continue;
			}
			$row = $this->rowFromPositional( $cells );
			if ( $row !== null ) {
				$rows[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		return $rows;
	}

	private function detectDelimiter( string $line ): string {
		$best      = ',';
		$bestCount = -1;
		foreach ( array( ',', ';', "\t" ) as $delimiter ) {
			$count = substr_count( $line, $delimiter );
			if ( $count > $bestCount ) {
				$bestCount = $count;
				$best      = $delimiter;
			}
		}
		return $best;
	}

	/**
	 * @param list<string> $cells Category, Name, Unit, Price, Flags in that order.
	 * @return array<string,mixed>|null Null when the row is a header or has no usable price/name.
	 */
	private function rowFromPositional( array $cells ): ?array {
		$name  = $cells[1] ?? '';
		$minor = $this->parseMoneyToMinor( (string) ( $cells[3] ?? '' ) );
		if ( $name === '' || $minor === null ) {
			return null;
		}
		$unit = trim( (string) ( $cells[2] ?? '' ) );
		return array(
			'category'         => trim( (string) ( $cells[0] ?? '' ) ),
			'name'             => $name,
			'unit'             => $unit !== '' ? $unit : 'stk.',
			'unit_price_minor' => $minor,
			'flags'            => trim( (string) ( $cells[4] ?? '' ) ),
		);
	}

	// --- JSON / XML: named fields (Danish or English) ---

	/** @return list<array<string,mixed>> */
	private function parseJson( string $path ): array {
		$content = file_get_contents( $path );
		if ( $content === false ) {
			return array();
		}
		$data = json_decode( $content, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$data = $data['items'];
		}
		$rows = array();
		foreach ( $data as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$row = $this->rowFromNamed( $entry );
			if ( $row !== null ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** @return list<array<string,mixed>> */
	private function parseXml( string $path ): array {
		$content = file_get_contents( $path );
		if ( $content === false ) {
			return array();
		}
		$xml = $this->loadXml( $content );
		if ( $xml === null ) {
			return array();
		}
		$rows = array();
		foreach ( $xml->children() as $node ) {
			$entry = array();
			foreach ( $node->children() as $field ) {
				$entry[ $field->getName() ] = (string) $field;
			}
			foreach ( $node->attributes() as $attrKey => $attrValue ) {
				$entry[ (string) $attrKey ] = (string) $attrValue;
			}
			if ( $entry === array() ) {
				continue;
			}
			$row = $this->rowFromNamed( $entry );
			if ( $row !== null ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** @param array<string,mixed> $entry @return array<string,mixed>|null */
	private function rowFromNamed( array $entry ): ?array {
		$name = trim( (string) ( $this->field( $entry, array( 'name', 'navn' ) ) ?? '' ) );
		if ( $name === '' ) {
			return null;
		}
		$minorRaw = $this->field( $entry, array( 'unit_price_minor' ) );
		if ( $minorRaw !== null && is_numeric( $minorRaw ) ) {
			$minor = (int) round( (float) $minorRaw );
		} else {
			$priceRaw = $this->field( $entry, array( 'price', 'pris', 'unit_price' ) );
			$minor    = $priceRaw !== null ? $this->parseMoneyToMinor( (string) $priceRaw ) : null;
		}
		if ( $minor === null ) {
			return null;
		}
		$unit = trim( (string) ( $this->field( $entry, array( 'unit', 'enhed' ) ) ?? '' ) );
		return array(
			'category'         => trim( (string) ( $this->field( $entry, array( 'category', 'kategori' ) ) ?? '' ) ),
			'name'             => $name,
			'unit'             => $unit !== '' ? $unit : 'stk.',
			'unit_price_minor' => $minor,
			'flags'            => trim( (string) ( $this->field( $entry, array( 'flags' ) ) ?? '' ) ),
		);
	}

	/** @param array<string,mixed> $entry @param list<string> $keys */
	private function field( array $entry, array $keys ): mixed {
		foreach ( $keys as $key ) {
			foreach ( $entry as $entryKey => $value ) {
				if ( strcasecmp( (string) $entryKey, $key ) === 0 ) {
					return $value;
				}
			}
		}
		return null;
	}

	private function loadXml( string $content ): ?SimpleXMLElement {
		$previous = libxml_use_internal_errors( true );
		$xml      = simplexml_load_string( $content, SimpleXMLElement::class, LIBXML_NONET );
		libxml_use_internal_errors( $previous );
		return $xml instanceof SimpleXMLElement ? $xml : null;
	}

	// --- XLSX: minimal reader (first worksheet only) ---

	/** @return list<array<string,mixed>> */
	private function parseXlsx( string $path ): array {
		if ( ! class_exists( ZipArchive::class ) ) {
			throw new RuntimeException( 'Excel import requires the PHP zip extension, which is not available on this server. Export as CSV instead.' );
		}
		$zip = new ZipArchive();
		if ( $zip->open( $path ) !== true ) {
			return array();
		}
		$sharedStrings = $this->readSharedStrings( $zip );
		$sheetXml      = $zip->getFromName( 'xl/worksheets/sheet1.xml' );
		$zip->close();
		if ( ! is_string( $sheetXml ) ) {
			return array();
		}
		$sheet = $this->loadXml( $sheetXml );
		if ( $sheet === null || ! isset( $sheet->sheetData ) ) {
			return array();
		}
		$rows = array();
		foreach ( $sheet->sheetData->row as $rowNode ) {
			$cells = array();
			foreach ( $rowNode->c as $cellNode ) {
				$ref   = (string) $cellNode['r'];
				$col   = preg_replace( '/[0-9]+/', '', $ref ) ?? '';
				$index = $this->columnLetterToIndex( $col );
				$type  = (string) $cellNode['t'];
				if ( $type === 's' ) {
					$value = $sharedStrings[ (int) ( (string) $cellNode->v ) ] ?? '';
				} elseif ( $type === 'inlineStr' ) {
					$value = isset( $cellNode->is->t ) ? (string) $cellNode->is->t : '';
				} else {
					$value = isset( $cellNode->v ) ? (string) $cellNode->v : '';
				}
				$cells[ $index ] = $value;
			}
			if ( $cells === array() ) {
				continue;
			}
			$ordered = array();
			for ( $i = 0; $i <= max( array_keys( $cells ) ); $i++ ) {
				$ordered[] = $cells[ $i ] ?? '';
			}
			$row = $this->rowFromPositional( $ordered );
			if ( $row !== null ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** @return list<string> */
	private function readSharedStrings( ZipArchive $zip ): array {
		$content = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( ! is_string( $content ) ) {
			return array();
		}
		$xml = $this->loadXml( $content );
		if ( $xml === null ) {
			return array();
		}
		$strings = array();
		foreach ( $xml->si as $entry ) {
			if ( isset( $entry->t ) ) {
				$strings[] = (string) $entry->t;
				continue;
			}
			$text = '';
			foreach ( $entry->r as $run ) {
				$text .= (string) $run->t;
			}
			$strings[] = $text;
		}
		return $strings;
	}

	private function columnLetterToIndex( string $letters ): int {
		$letters = strtoupper( $letters );
		$index   = 0;
		for ( $i = 0, $len = strlen( $letters ); $i < $len; $i++ ) {
			$index = $index * 26 + ( ord( $letters[ $i ] ) - 64 );
		}
		return max( 0, $index - 1 );
	}

	// --- Shared money parsing (handles "1.234,56", "1234.56", "1234,56", "1234") ---

	private function parseMoneyToMinor( string $raw ): ?int {
		$value = preg_replace( '/[^0-9.,\-]/', '', trim( $raw ) ) ?? '';
		if ( $value === '' || $value === '-' ) {
			return null;
		}
		$hasComma = str_contains( $value, ',' );
		$hasDot   = str_contains( $value, '.' );
		if ( $hasComma && $hasDot ) {
			if ( (int) strrpos( $value, ',' ) > (int) strrpos( $value, '.' ) ) {
				$value = str_replace( '.', '', $value );
				$value = str_replace( ',', '.', $value );
			} else {
				$value = str_replace( ',', '', $value );
			}
		} elseif ( $hasComma ) {
			$value = str_replace( ',', '.', $value );
		}
		if ( ! is_numeric( $value ) ) {
			return null;
		}
		return (int) round( ( (float) $value ) * 100 );
	}
}
