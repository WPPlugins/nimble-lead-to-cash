<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Export;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Complete exports intentionally read authoritative live data from plugin-owned tables.
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;
use ZipArchive;

final class CompleteExport {
	/** Words that mark an option or array key as holding a secret. */
	private const SENSITIVE_WORDS = array( 'license', 'token', 'secret', 'password', 'session', 'encryption', 'crypto' );

	/** What replaces a secret found inside another setting. */
	private const REDACTED = '[redacted]';


	public function __construct( private readonly Crypto $crypto ) {}

	public function register(): void {
		add_action( 'admin_post_nimble_ltc_complete_export', array( $this, 'download' ) );
	}

	public function download(): void {
		if ( ! current_user_can( 'nimble_ltc_manage' ) || ! current_user_can( 'nimble_ltc_decrypt' ) ) {
			wp_die( esc_html__( 'You do not have permission to export Lead to Cash data.', 'nimble-lead-to-cash' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nimble_ltc_complete_export' );
		if ( ! class_exists( ZipArchive::class ) ) {
			wp_die( esc_html__( 'The server is missing ZIP support. Ask the hosting provider to enable the PHP Zip extension.', 'nimble-lead-to-cash' ) );
		}
		$temporary = wp_tempnam( 'nimbleplugins-lead-to-cash-export.zip' );
		if ( ! is_string( $temporary ) || $temporary === '' ) {
			wp_die( esc_html__( 'A temporary export file could not be created.', 'nimble-lead-to-cash' ) );
		}
		try {
			$this->build( $temporary );
			$filename = 'lead-to-cash-complete-export-' . gmdate( 'Y-m-d-His' ) . '.zip';
			nocache_headers();
			header( 'Content-Type: application/zip' );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( 'Content-Length: ' . (string) filesize( $temporary ) );
			header( 'X-Content-Type-Options: nosniff' );
			// Streaming a generated ZIP avoids loading a potentially large export into memory.
			readfile( $temporary ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		} catch ( \Throwable ) {
			wp_delete_file( $temporary );
			wp_die( esc_html__( 'The complete export could not be created.', 'nimble-lead-to-cash' ) );
		}
		wp_delete_file( $temporary );
		exit;
	}

	private function build( string $path ): void {
		$zip = new ZipArchive();
		if ( $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
			throw new RuntimeException( 'ZIP could not be opened.' );
		}
		$all = array();
		foreach ( $this->tables() as $table ) {
			$name         = $this->exportName( $table );
			$rows         = $this->rows( $table );
			$all[ $name ] = $rows;
			$zip->addFromString( 'csv/' . $name . '.csv', $this->csv( $rows ) );
		}
		$all['settings'] = $this->settings();
		$json            = wp_json_encode(
			array(
				'format_version'   => 1,
				'generated_at_utc' => gmdate( 'c' ),
				'site_url'         => home_url( '/' ),
				'plugin_version'   => NIMBLE_LTC_VERSION,
				'data'             => $all,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		$zip->addFromString( 'lead-to-cash-data.json', is_string( $json ) ? $json : '{}' );
		$zip->addFromString( 'README.txt', $this->readme() );
		$this->addDocuments( $zip );
		if ( ! $zip->close() ) {
			throw new RuntimeException( 'ZIP could not be finalized.' );
		}
	}

	/** @return list<string> */
	private function tables(): array {
		global $wpdb;
		$like   = $wpdb->esc_like( $wpdb->prefix . 'nimble_ltc_' ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		return array_values( array_filter( array_map( 'strval', is_array( $tables ) ? $tables : array() ), static fn( string $table ): bool => ! str_ends_with( $table, '_sessions' ) ) );
	}

	/** @return list<array<string,mixed>> */
	private function rows( string $table ): array {
		global $wpdb;
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $table ), ARRAY_A );
		return array_map( fn( array $row ): array => $this->readableRow( $row ), is_array( $rows ) ? $rows : array() );
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function readableRow( array $row ): array {
		$out = array();
		foreach ( $row as $key => $value ) {
			if ( str_ends_with( (string) $key, '_bidx' ) ) {
				continue;
			}
			if ( str_ends_with( (string) $key, '_cipher' ) ) {
				$target = substr( (string) $key, 0, -7 );
				try {
					$plain          = $value === null || $value === '' ? null : $this->crypto->decrypt( (string) $value );
					$decoded        = is_string( $plain ) ? json_decode( $plain, true ) : null;
					$out[ $target ] = is_array( $decoded ) ? $decoded : $plain;
				} catch ( \Throwable ) {
					$out[ $target ] = '[Unable to decrypt]';
				}
			} else {
				$out[ (string) $key ] = $value;
			}
		}
		return $out;
	}

	/** @param list<array<string,mixed>> $rows */
	private function csv( array $rows ): string {
		if ( $rows === array() ) {
			return "\xEF\xBB\xBF";
		}
		$columns = array();
		foreach ( $rows as $row ) {
			$columns = array_values( array_unique( array_merge( $columns, array_keys( $row ) ) ) );
		}
		$stream = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory CSV stream, not a filesystem path.
		if ( $stream === false ) {
			return '';
		}
		fwrite( $stream, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.
		fputcsv( $stream, $columns );
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( $columns as $column ) {
				$value    = $row[ $column ] ?? '';
				$values[] = is_array( $value ) || is_object( $value ) ? ( wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ?: '' ) : $value;
			}
			fputcsv( $stream, $values );
		}
		rewind( $stream );
		$csv = stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
		return is_string( $csv ) ? $csv : '';
	}

	/** @return array<string,mixed> */
	private function settings(): array {
		global $wpdb;
		$names    = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( 'nimble_ltc_' ) . '%' ) );
		$settings = array();
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( self::isSensitiveName( (string) $name ) ) {
				continue;
			}
			$settings[ (string) $name ] = self::redactSensitive( get_option( (string) $name ) );
		}
		return $settings;
	}

	/**
	 * Does this option or array key name a secret?
	 */
	private static function isSensitiveName( string $name ): bool {
		$lower = strtolower( $name );
		foreach ( self::SENSITIVE_WORDS as $word ) {
			if ( str_contains( $lower, $word ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace secrets stored inside an innocuously named setting (D01).
	 *
	 * The option name alone used to decide: an option called 'token' was left
	 * out, but an option with an ordinary name that happened to hold api_token,
	 * client_secret or password inside its value was exported whole. Settings
	 * are nested arrays in practice, so the name of the outermost option says
	 * nothing about what is further down.
	 *
	 * The surrounding data is kept - an export that loses the operational
	 * settings is no use - and only the secret itself is replaced, at any depth.
	 * Objects are walked as arrays; the export is JSON, where both render alike.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	private static function redactSensitive( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$clean = array();
		foreach ( $value as $key => $item ) {
			$clean[ $key ] = self::isSensitiveName( (string) $key ) ? self::REDACTED : self::redactSensitive( $item );
		}
		return $clean;
	}

	private function addDocuments( ZipArchive $zip ): void {
		global $wpdb;
		$tables     = $this->tables();
		$uploads    = wp_upload_dir();
		$quoteTable = $wpdb->prefix . 'nimble_ltc_quote_documents';
		if ( in_array( $quoteTable, $tables, true ) ) {
			$directory = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'nimble-ltc-private/quotes/';
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT public_id, filename, storage_name FROM %i ORDER BY id', $quoteTable ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$this->addFile( $zip, $directory . basename( (string) $row['storage_name'] ), 'documents/quotes/' . $this->safeName( (string) $row['public_id'], (string) $row['filename'] ) );
			}
		}
		$uploadedTable = $wpdb->prefix . 'nimble_ltc_documents';
		if ( in_array( $uploadedTable, $tables, true ) ) {
			$directory = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'nimble-ltc-private/documents/';
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT public_id, filename, storage_name FROM %i ORDER BY id', $uploadedTable ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$this->addFile( $zip, $directory . basename( (string) $row['storage_name'] ), 'documents/uploads/' . $this->safeName( (string) $row['public_id'], (string) $row['filename'] ) );
			}
		}
		$receiptTable = $wpdb->prefix . 'nimble_ltc_receipts';
		if ( in_array( $receiptTable, $tables, true ) ) {
			$directory = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'nimble-ltc-private-receipts/';
			$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT public_id, original_name, storage_name FROM %i ORDER BY id', $receiptTable ), ARRAY_A );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$this->addFile( $zip, $directory . basename( (string) $row['storage_name'] ), 'documents/receipts/' . $this->safeName( (string) $row['public_id'], (string) $row['original_name'] ) );
			}
		}
	}

	private function addFile( ZipArchive $zip, string $source, string $target ): void {
		if ( is_file( $source ) && is_readable( $source ) ) {
			$zip->addFile( $source, $target );
		}
	}

	private function safeName( string $id, string $filename ): string {
		$filename = sanitize_file_name( $filename );
		return sanitize_file_name( $id ) . '-' . ( $filename !== '' ? $filename : 'file' );
	}

	private function exportName( string $table ): string {
		global $wpdb;
		return substr( $table, strlen( $wpdb->prefix . 'nimble_ltc_' ) );
	}

	private function readme(): string {
		return "Lead to Cash complete data export\n\ncsv/ contains one spreadsheet-friendly file per data type.\nlead-to-cash-data.json contains the same records and settings in a machine-readable format.\ndocuments/ contains uploaded quote documents and receipts in their original formats.\n\nOperational encrypted fields have been decrypted. Sign-in sessions, blind indexes, encryption keys, passwords and API tokens are excluded for security, and any secret stored inside another setting is replaced with [redacted].\nStore this export securely because it contains personal and financial data.\n";
	}
}
