<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Services\Backup\Destinations;
use RuntimeException;
use ZipArchive;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * Backups of Lead to Cash's own data: every nimble_ltc_ table and option,
 * written as JSON into a ZIP with a manifest and a checksum.
 *
 * The file is always kept on the server first (in uploads/nimble-ltc-backups,
 * behind deny rules and with an unguessable name) and then, if a destination is
 * chosen, sent there. A failed send leaves the local copy in place and says so.
 *
 * The encryption key option is part of the backup, because a restore on a new
 * site is useless without it. That makes every backup file as sensitive as the
 * database itself - which is why the destinations require https or SFTP.
 */
final class BackupService {
	public function __construct( private readonly BackupSettings $settings, private readonly Destinations $destinations ) {}

	/** @return array<string,mixed> */
	public function create( bool $upload = true ): array {
		global $wpdb;
		if ( ! class_exists( ZipArchive::class ) ) {
			throw new RuntimeException( 'ZIP support is missing on the server.' );
		}
		$tables  = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'nimble_ltc_' ) . '%' ) );
		$payload = array( 'tables' => array(), 'options' => array() );
		foreach ( $tables as $table ) {
			$payload['tables'][ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );
		}
		$payload['options'] = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'nimble_ltc_' ) . '%' ), ARRAY_A );

		$name = 'ltc-backup-' . gmdate( 'Y-m-d-His' ) . '-' . strtolower( wp_generate_password( 10, false, false ) ) . '.zip';
		$path = trailingslashit( $this->dir() ) . $name;
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'The backup file could not be created.' );
		}
		$dataJson = (string) wp_json_encode( $payload );
		$manifest = array(
			'format'         => 2,
			'created_at'     => gmdate( 'c' ),
			'site_url'       => site_url(),
			'plugin'         => 'Lead to Cash',
			'plugin_version' => defined( 'NIMBLE_LTC_VERSION' ) ? NIMBLE_LTC_VERSION : '',
			'tables'         => array_keys( $payload['tables'] ),
			'data_sha256'    => hash( 'sha256', $dataJson ),
		);
		$zip->addFromString( 'manifest.json', (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );
		$zip->addFromString( 'data.json', $dataJson );
		$zip->close();

		$settings = $this->settings->get();
		$this->prune( (int) $settings['retention'] );

		$remote = '';
		if ( $upload && 'local' !== $settings['provider'] ) {
			$label = Backup\Destinations::available()[ $settings['provider'] ] ?? $settings['provider'];
			try {
				$remote = $this->destinations->make( (string) $settings['provider'], $settings )->upload( $path, $name );
			} catch ( \Throwable $e ) {
				$this->settings->mark( 'error: ' . $label . ' - ' . $e->getMessage() );
				throw new RuntimeException( esc_html( 'The backup was saved on the server, but sending it to ' . $label . ' failed: ' . $e->getMessage() ) );
			}
		}
		$this->settings->mark( 'ok' );
		return array(
			'filename'    => $name,
			'size'        => filesize( $path ) ?: 0,
			'remote_path' => $remote,
			'created_at'  => gmdate( 'c' ),
		);
	}

	/** @return array<int,array<string,mixed>> */
	public function list(): array {
		$files = glob( trailingslashit( $this->dir() ) . 'ltc-backup-*.zip' ) ?: array();
		usort( $files, static fn( string $a, string $b ): int => ( filemtime( $b ) ?: 0 ) <=> ( filemtime( $a ) ?: 0 ) );
		return array_map(
			static fn( string $p ): array => array(
				'filename'   => basename( $p ),
				'size'       => filesize( $p ) ?: 0,
				'created_at' => gmdate( 'c', filemtime( $p ) ?: time() ),
			),
			$files
		);
	}

	/**
	 * Takes an uploaded backup ZIP into the backup folder through WordPress'
	 * own upload handling, then checks it is a Lead to Cash backup.
	 *
	 * @param array<string,mixed> $file One entry from the request's files.
	 * @return array<string,mixed>
	 */
	public function importUploaded( array $file ): array {
		if ( ! class_exists( ZipArchive::class ) ) {
			throw new RuntimeException( 'ZIP support is missing on the server.' );
		}
		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			throw new RuntimeException( 'The backup file could not be uploaded.' );
		}
		if ( 'zip' !== strtolower( (string) pathinfo( sanitize_file_name( (string) ( $file['name'] ?? '' ) ), PATHINFO_EXTENSION ) ) ) {
			throw new RuntimeException( 'The backup file must be a ZIP file.' );
		}
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 || $size > 250 * 1024 * 1024 ) {
			throw new RuntimeException( 'The backup file is empty or larger than 250 MB.' );
		}
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dir      = $this->dir();
		$name     = 'ltc-backup-imported-' . gmdate( 'Y-m-d-His' ) . '-' . strtolower( wp_generate_password( 10, false, false ) ) . '.zip';
		$toFolder = static function ( array $uploads ) use ( $dir ): array {
			$uploads['path']   = $dir;
			$uploads['subdir'] = '';
			$uploads['url']    = '';
			return $uploads;
		};
		// Media-offload plugins hook these two and would copy a full data backup into a public bucket.
		global $wp_filter;
		$held = array();
		foreach ( array( 'wp_handle_upload_prefilter', 'wp_handle_upload' ) as $hook ) {
			$held[ $hook ] = $wp_filter[ $hook ] ?? null;
			unset( $wp_filter[ $hook ] );
		}
		add_filter( 'upload_dir', $toFolder );
		try {
			$result = wp_handle_upload(
				$file,
				array(
					'test_form'                => false,
					'mimes'                    => array( 'zip' => 'application/zip' ),
					'unique_filename_callback' => static fn(): string => $name,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $toFolder );
			foreach ( $held as $hook => $value ) {
				if ( null !== $value ) {
					$wp_filter[ $hook ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring hooks removed above.
				}
			}
		}
		if ( ! is_array( $result ) || ! empty( $result['error'] ) || empty( $result['file'] ) ) {
			throw new RuntimeException( esc_html( 'The backup file could not be saved: ' . (string) ( $result['error'] ?? 'unknown error' ) ) );
		}
		$dest = (string) $result['file'];
		try {
			$meta = $this->inspectPath( $dest );
		} catch ( \Throwable $e ) {
			wp_delete_file( $dest );
			throw $e;
		}
		$meta['filename']   = basename( $dest );
		$meta['size']       = filesize( $dest ) ?: $size;
		$meta['created_at'] = gmdate( 'c', filemtime( $dest ) ?: time() );
		return $meta;
	}

	public function restore( string $filename ): void {
		global $wpdb;
		$path = trailingslashit( $this->dir() ) . basename( $filename );
		if ( ! str_starts_with( basename( $filename ), 'ltc-backup-' ) || ! is_file( $path ) ) {
			throw new RuntimeException( 'The backup file does not exist.' );
		}
		$this->inspectPath( $path );
		// Read before the safety copy is made: making it may prune the oldest file, which can be this one.
		$data = $this->readData( $path );
		// A safety copy of the current state first, kept on the server only.
		$this->create( false );
		foreach ( (array) $data['tables'] as $sourceTable => $rows ) {
			$pos = strpos( (string) $sourceTable, 'nimble_ltc_' );
			if ( false === $pos ) {
				continue;
			}
			$table = $wpdb->prefix . substr( (string) $sourceTable, $pos );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
			foreach ( (array) $rows as $row ) {
				if ( is_array( $row ) ) {
					$wpdb->insert( $table, $row );
				}
			}
		}
		foreach ( (array) $data['options'] as $row ) {
			if ( ! is_array( $row ) || ! str_starts_with( (string) ( $row['option_name'] ?? '' ), 'nimble_ltc_' ) ) {
				continue;
			}
			update_option( (string) $row['option_name'], maybe_unserialize( (string) ( $row['option_value'] ?? '' ) ), in_array( $row['autoload'] ?? 'no', array( 'yes', 'on', 'auto-on' ), true ) );
		}
		wp_cache_flush();
	}

	/** @return array<string,mixed> */
	private function inspectPath( string $path ): array {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new RuntimeException( 'The backup file could not be opened.' );
		}
		$manifestRaw = $zip->getFromName( 'manifest.json' );
		$dataRaw     = $zip->getFromName( 'data.json' );
		$zip->close();
		$manifest = is_string( $manifestRaw ) ? json_decode( $manifestRaw, true ) : null;
		$data     = is_string( $dataRaw ) ? json_decode( $dataRaw, true ) : null;
		if ( ! is_array( $manifest ) || ! is_array( $data ) || ! isset( $data['tables'], $data['options'] ) ) {
			throw new RuntimeException( 'The backup format is invalid or incomplete.' );
		}
		$format = (int) ( $manifest['format'] ?? 1 );
		if ( $format < 1 || $format > 2 ) {
			throw new RuntimeException( 'This version of Lead to Cash does not support the backup format.' );
		}
		if ( isset( $manifest['data_sha256'] ) && is_string( $dataRaw ) && ! hash_equals( (string) $manifest['data_sha256'], hash( 'sha256', $dataRaw ) ) ) {
			throw new RuntimeException( 'The backup checksum does not match. The file may be damaged.' );
		}
		return array(
			'format'            => $format,
			'source_version'    => (string) ( $manifest['plugin_version'] ?? '' ),
			'source_site'       => (string) ( $manifest['site_url'] ?? '' ),
			'backup_created_at' => (string) ( $manifest['created_at'] ?? '' ),
			'table_count'       => count( (array) $data['tables'] ),
		);
	}

	/** @return array<string,mixed> */
	private function readData( string $path ): array {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			throw new RuntimeException( 'The backup file could not be opened.' );
		}
		$raw = $zip->getFromName( 'data.json' );
		$zip->close();
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['tables'], $data['options'] ) ) {
			throw new RuntimeException( 'The backup format is invalid.' );
		}
		return $data;
	}

	/** The backup folder in uploads, created with deny rules on first use. */
	private function dir(): string {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			throw new RuntimeException( 'The uploads folder is not available.' );
		}
		$dir = trailingslashit( (string) $uploads['basedir'] ) . 'nimble-ltc-backups';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( 'The backup folder could not be created.' );
		}
		foreach ( array( 'index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => "Deny from all\n", 'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" ) as $file => $contents ) {
			if ( ! is_file( $dir . '/' . $file ) ) {
				file_put_contents( $dir . '/' . $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file in the plugin's own uploads folder.
			}
		}
		return $dir;
	}

	private function prune( int $keep ): void {
		foreach ( array_slice( $this->list(), $keep ) as $old ) {
			wp_delete_file( trailingslashit( $this->dir() ) . $old['filename'] );
		}
	}
}
