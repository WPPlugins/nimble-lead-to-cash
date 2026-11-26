<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant as the line above: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, and every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in one place.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use RuntimeException;

/**
 * Documents filed on an enquiry or a customer.
 *
 * Separate from {@see QuoteDocumentRepository}, which attaches files to a
 * generated quote and only while it is a draft. This one holds what the user
 * brings with them - most often a quote they wrote themselves in Word - so it
 * has no such restriction and hangs off the enquiry and the customer instead.
 *
 * Files live outside the web root, in the same private directory the quote
 * attachments use, and are served only through an authenticated download route.
 */
final class DocumentRepository {

	private const MAX_SIZE = 10485760;

	/** Extension expected for each accepted mime type. */
	private const TYPES = array(
		'application/pdf'          => 'pdf',
		'image/png'                => 'png',
		'image/jpeg'               => 'jpg',
		'application/msword'       => 'doc',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
		'application/vnd.ms-excel' => 'xls',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
		'text/plain'               => 'txt',
	);

	/** Det, en bruger maa aflevere gennem upload-ruten. */
	public const KINDS = array( 'quote', 'other' );

	/*
	 * 'accept' staar udenfor med vilje.
	 *
	 * Det er kundens eget svar paa et tilbud, hentet i postkassen og gemt som
	 * det kom - et bevis, ikke et bilag. Stod det i KINDS, kunne hvem som
	 * helst uploade en PDF og kalde den en accept, og saa var hele pointen
	 * vaek: et bevis, der kan laves i handen, beviser ingenting.
	 */
	private const GENERATED_KINDS = array( 'accept', 'other' );

	public function __construct(
		private readonly LeadRepository $leads,
		private readonly ContactRepository $contacts
	) {
	}

	/**
	 * Files a document against an enquiry, a customer, or both.
	 *
	 * An enquiry always carries its contact, so a document uploaded on an
	 * enquiry also shows on that customer's record without being filed twice.
	 *
	 * @param array<string,mixed> $file  A single $_FILES entry.
	 * @return array<string,mixed>
	 */
	public function upload( array $file, string $leadPublicId, string $customerPublicId, string $kind, int $userId ): array {
		global $wpdb;

		$leadId    = 0;
		$contactId = 0;
		if ( $leadPublicId !== '' ) {
			$lead = $this->leads->getByPublicId( $leadPublicId );
			if ( $lead === array() ) {
				throw new RuntimeException( 'The enquiry was not found.' );
			}
			$leadId    = $this->leads->internalIdByPublicId( $leadPublicId );
			$contactId = $this->contacts->internalIdByPublicId( (string) ( $lead['contact']['public_id'] ?? '' ) );
		} elseif ( $customerPublicId !== '' ) {
			$contactId = $this->contacts->internalIdByPublicId( $customerPublicId );
			if ( $contactId < 1 ) {
				throw new RuntimeException( 'The customer was not found.' );
			}
		}

		if ( $leadId < 1 && $contactId < 1 ) {
			throw new RuntimeException( 'The document needs an enquiry or a customer.' );
		}

		$validated = $this->validateUpload( $file );
		$directory = $this->directory();
		$storage   = wp_generate_uuid4() . '.' . self::TYPES[ $validated['mime_type'] ];
		$target    = $directory . '/' . $storage;
		$this->storeUpload( $file, $target, $storage, $directory );

		$publicId = wp_generate_uuid4();
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_documents',
			array(
				'public_id'    => $publicId,
				'company_id'   => 1,
				'lead_id'      => $leadId ?: null,
				'contact_id'   => $contactId ?: null,
				'kind'         => in_array( $kind, self::KINDS, true ) ? $kind : 'other',
				'filename'     => $validated['filename'],
				'storage_name' => $storage,
				'mime_type'    => $validated['mime_type'],
				'size_bytes'   => $validated['size_bytes'],
				'uploaded_by'  => max( 0, $userId ),
				'created_at'   => current_time( 'mysql', true ),
			)
		);

		if ( $inserted === false ) {
			wp_delete_file( $target );
			throw new RuntimeException( 'The document could not be registered.' );
		}

		return $this->get( $publicId );
	}

	/**
	 * Arkiver en fil, systemet selv har frembragt.
	 *
	 * Adskilt fra upload() med vilje. Den rute er en doer ud mod verden, og
	 * dens hvidliste over filtyper er en sikkerhedsgraense: hvad en bruger maa
	 * aflevere. Det her er ikke en aflevering - det er bytes, pluginnet selv
	 * har hentet, f.eks. en kundes svarmail laest i postkassen. At udvide
	 * hvidlisten for at kunne gemme den ville aabne doeren for alle.
	 *
	 * Filen lander samme sted som de uploadede, uden for web-roden, og hentes
	 * gennem den samme godkendte download-rute.
	 *
	 * @param string $bytes     Filens indhold.
	 * @param string $filename  Navnet, et menneske skal se.
	 * @param string $extension Filendelsen paa disken, uden punktum.
	 * @param string $contactPublicId Kontakten - kunde eller ej.
	 * @param string $leadPublicId Henvendelsen, filen ogsaa hoerer til, hvis der er en.
	 * @return array<string,mixed>
	 */
	public function storeGenerated(
		string $bytes,
		string $filename,
		string $mimeType,
		string $extension,
		string $contactPublicId,
		string $kind,
		int $userId,
		string $leadPublicId = ''
	): array {
		global $wpdb;

		/*
		 * En kontakt, ikke noedvendigvis en kunde.
		 *
		 * Et tilbud gaar som regel til en henvendelse, der endnu ikke er
		 * blevet kunde - og svaret paa det tilbud er netop den dokumentation,
		 * der skal bruges, hvis det senere gaar skaevt. Opslaget her ser ikke
		 * paa status, og det skal det heller ikke.
		 */
		$contactId = $this->contacts->internalIdByPublicId( $contactPublicId );
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The contact was not found.' );
		}
		/*
		 * Begge, naar der er en henvendelse.
		 *
		 * listForLead() soeger paa lead_id og listForCustomer() paa
		 * contact_id, saa en raekke med begge staar begge steder - og det er
		 * den samme raekke, ikke to kopier. Det er ogsaa saadan upload()
		 * goer det, naar nogen laegger en fil paa en henvendelse.
		 */
		$leadId = $leadPublicId !== '' ? $this->leads->internalIdByPublicId( $leadPublicId ) : 0;
		$size = strlen( $bytes );
		if ( $size < 1 ) {
			throw new RuntimeException( 'The document is empty.' );
		}
		if ( $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The document is too large.' );
		}

		$extension = strtolower( preg_replace( '/[^a-z0-9]/i', '', $extension ) ?: 'bin' );
		$directory = $this->directory();
		$storage   = wp_generate_uuid4() . '.' . $extension;
		$target    = $directory . '/' . $storage;
		if ( file_put_contents( $target, $bytes, LOCK_EX ) === false ) {
			throw new RuntimeException( 'The document could not be saved.' );
		}

		$publicId = wp_generate_uuid4();
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_documents',
			array(
				'public_id'    => $publicId,
				'company_id'   => 1,
				'lead_id'      => $leadId > 0 ? $leadId : null,
				'contact_id'   => $contactId,
				'kind'         => in_array( $kind, self::GENERATED_KINDS, true ) ? $kind : 'other',
				'filename'     => mb_substr( sanitize_file_name( $filename ), 0, 190 ),
				'storage_name' => $storage,
				'mime_type'    => mb_substr( $mimeType, 0, 120 ),
				'size_bytes'   => $size,
				'uploaded_by'  => max( 0, $userId ),
				'created_at'   => current_time( 'mysql', true ),
			)
		);
		if ( $inserted === false ) {
			wp_delete_file( $target );
			throw new RuntimeException( 'The document could not be registered.' );
		}

		return $this->get( $publicId );
	}

	/** @return array<string,mixed> */
	public function get( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1' . AccessScope::clauseFor( 'documents' ) . ' LIMIT 1',
				$wpdb->prefix . 'nimble_ltc_documents',
				$publicId
			),
			ARRAY_A
		);

		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	/** @return list<array<string,mixed>> */
	public function listForLead( string $leadPublicId ): array {
		global $wpdb;
		$leadId = $this->leads->internalIdByPublicId( $leadPublicId );
		if ( $leadId < 1 ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE company_id = 1 AND lead_id = %d' . AccessScope::clauseFor( 'documents' ) . ' ORDER BY created_at DESC, id DESC',
				$wpdb->prefix . 'nimble_ltc_documents',
				$leadId
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Everything filed on the customer, including documents uploaded on the
	 * customer's own enquiries, so the customer record is the full picture.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listForCustomer( string $customerPublicId ): array {
		global $wpdb;
		$contactIds = $this->contacts->relatedInternalIdsByPublicId( $customerPublicId );
		if ( $contactIds === array() ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
		$sql          = 'SELECT * FROM %i WHERE company_id = 1 AND contact_id IN (' . $placeholders . ')' . AccessScope::clauseFor( 'documents' ) . ' ORDER BY created_at DESC, id DESC';
		// The placeholder list is built from a count, and every value is passed
		// through prepare() below.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, ...array_merge( array( $wpdb->prefix . 'nimble_ltc_documents' ), $contactIds ) ),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	public function remove( string $publicId ): bool {
		global $wpdb;
		$storageName = $this->storageName( $publicId );
		if ( $storageName === '' ) {
			return false;
		}

		$deleted = $wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_documents',
			array(
				'public_id'  => $publicId,
				'company_id' => 1,
			),
			array( '%s', '%d' )
		);

		if ( $deleted ) {
			$path = $this->directory() . '/' . basename( $storageName );
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		return (bool) $deleted;
	}

	/** @return array<string,mixed> The row plus the absolute path, or an empty array. */
	public function download( string $publicId ): array {
		$row         = $this->get( $publicId );
		$storageName = $this->storageName( $publicId );
		if ( $row === array() || $storageName === '' ) {
			return array();
		}

		$path = $this->directory() . '/' . basename( $storageName );
		return is_file( $path ) ? array_merge( $row, array( 'path' => $path ) ) : array();
	}

	/** The file on disk, kept out of anything that reaches the browser. */
	private function storageName( string $publicId ): string {
		global $wpdb;
		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT storage_name FROM %i WHERE public_id = %s AND company_id = 1' . AccessScope::clauseFor( 'documents' ) . ' LIMIT 1',
				$wpdb->prefix . 'nimble_ltc_documents',
				$publicId
			)
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		return array(
			'public_id'   => (string) $row['public_id'],
			'kind'        => (string) $row['kind'],
			'filename'    => (string) $row['filename'],
			'mime_type'   => (string) $row['mime_type'],
			'size_bytes'  => (int) $row['size_bytes'],
			'uploaded_by' => (int) $row['uploaded_by'],
			'created_at'  => (string) $row['created_at'],
		);
	}

	/** @param array<string,mixed> $file @return array{filename:string,mime_type:string,size_bytes:int} */
	private function validateUpload( array $file ): array {
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( (string) ( $file['tmp_name'] ?? '' ) ) ) {
			throw new RuntimeException( 'The upload was not received correctly.' );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 || $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The document may not exceed 10 MB.' );
		}

		// Trust the file's own bytes rather than the browser's claim.
		$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->file( (string) $file['tmp_name'] );
		if ( ! is_string( $mime ) || ! isset( self::TYPES[ $mime ] ) ) {
			throw new RuntimeException( 'The file type is not allowed.' );
		}

		$name      = sanitize_file_name( (string) ( $file['name'] ?? 'document' ) );
		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( $extension !== self::TYPES[ $mime ] && ! ( $mime === 'image/jpeg' && $extension === 'jpeg' ) ) {
			throw new RuntimeException( 'The file type and extension do not match.' );
		}

		return array(
			'filename'   => $name,
			'mime_type'  => $mime,
			'size_bytes' => $size,
		);
	}

	/** @param array<string,mixed> $file */
	private function storeUpload( array $file, string $target, string $storage, string $directory ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$privateUploadDir = static function ( array $uploads ) use ( $directory ): array {
			return array_merge(
				$uploads,
				array(
					'path'    => $directory,
					'basedir' => $directory,
					'subdir'  => '',
					'url'     => '',
					'baseurl' => '',
				)
			);
		};

		add_filter( 'upload_dir', $privateUploadDir );
		try {
			$uploaded = wp_handle_upload(
				$file,
				array(
					'test_form'                => false,
					'unique_filename_callback' => static fn(): string => $storage,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $privateUploadDir );
		}

		if ( isset( $uploaded['error'] ) || ! isset( $uploaded['file'] ) || $uploaded['file'] !== $target ) {
			if ( isset( $uploaded['file'] ) && is_string( $uploaded['file'] ) && is_file( $uploaded['file'] ) ) {
				wp_delete_file( $uploaded['file'] );
			}
			throw new RuntimeException( 'The document could not be saved.' );
		}
	}

	private function directory(): string {
		$uploads   = wp_upload_dir();
		$directory = rtrim( (string) $uploads['basedir'], '/' ) . '/nimble-ltc-private/documents';
		if ( ! wp_mkdir_p( $directory ) ) {
			throw new RuntimeException( 'The private document directory could not be created.' );
		}

		$root = dirname( $directory );
		if ( ! is_file( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! is_file( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "Deny from all\n" );
		}

		return $directory;
	}
}
