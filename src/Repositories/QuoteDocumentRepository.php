<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
use RuntimeException;

final class QuoteDocumentRepository {

	private const MAX_SIZE = 10485760;
	private const TEMP_TTL = 86400;
	private const TYPES    = array(
		'application/pdf'          => 'pdf',
		'image/png'                => 'png',
		'image/jpeg'               => 'jpg',
		'application/msword'       => 'doc',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
		'application/vnd.ms-excel' => 'xls',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
		'text/plain'               => 'txt',
		/*
		 * Raa mail, saa kundens eget svar kan haenge paa tilbuddet.
		 *
		 * Et tilbud, der blev accepteret i en mail, har sit bevis i den mail
		 * og ingen andre steder. Ligger den kun paa henvendelsen, kan den,
		 * der aabner tilbuddet, ikke se at den findes. .eml beholder
		 * afsender, dato og Message-ID - en kopi i brevteksten gor ikke.
		 */
		'message/rfc822'           => 'eml',
	);

	public function __construct( private readonly QuoteRepository $quotes ) {}

	/** @param array<string,mixed> $file @return array<string,mixed> */
	public function uploadTemporary( array $file, int $userId ): array {
		$this->cleanupTemporary();
		$validated = $this->validateUpload( $file );
		$token     = wp_generate_uuid4();
		$storage   = $token . '.' . self::TYPES[ $validated['mime_type'] ];
		$target    = $this->temporaryDirectory() . '/' . $storage;
		$this->storeUpload( $file, $target, $storage, $this->temporaryDirectory() );
		$item = array(
			'token'        => $token,
			'filename'     => $validated['filename'],
			'storage_name' => $storage,
			'mime_type'    => $validated['mime_type'],
			'size_bytes'   => $validated['size_bytes'],
			'user_id'      => $userId,
			'created_at'   => time(),
		);
		set_transient( 'nimble_ltc_quote_upload_' . $token, $item, self::TEMP_TTL );
		return array(
			'token'      => $token,
			'filename'   => $item['filename'],
			'mime_type'  => $item['mime_type'],
			'size_bytes' => $item['size_bytes'],
			'status'     => 'uploaded',
		);
	}

	public function removeTemporary( string $token, int $userId ): bool {
		$item = get_transient( 'nimble_ltc_quote_upload_' . $token );
		if ( ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $userId ) {
			return false;
		}
		$path = $this->temporaryDirectory() . '/' . basename( (string) $item['storage_name'] );
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
		delete_transient( 'nimble_ltc_quote_upload_' . $token );
		return true;
	}

	/** @param list<string> $tokens @return list<array<string,mixed>> */
	public function claimTemporary( string $quotePublicId, array $tokens, int $userId ): array {
		global $wpdb;
		$quote = $this->quotes->getByPublicId( $quotePublicId );
		if ( $quote === array() || $quote['status'] !== 'draft' ) {
			throw new RuntimeException( 'Documents can only be changed on a draft.' );
		}
		$qid    = $this->quotes->internalId( $quotePublicId );
		$items  = array();
		$tokens = array_values( array_unique( $tokens ) );
		foreach ( $tokens as $token ) {
			$item = get_transient( 'nimble_ltc_quote_upload_' . $token );
			if ( ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $userId ) {
				throw new RuntimeException( 'The temporary upload could not be found.' );
			}
			$mime = (string) ( $item['mime_type'] ?? '' );
			if ( ! isset( self::TYPES[ $mime ] ) ) {
				throw new RuntimeException( 'The temporary upload could not be found.' );
			}
			$source = $this->temporaryDirectory() . '/' . basename( (string) $item['storage_name'] );
			if ( ! is_file( $source ) ) {
				throw new RuntimeException( 'The temporary upload could not be found.' );
			}
			$items[] = array(
				'token'  => $token,
				'item'   => $item,
				'source' => $source,
			);
		}

		$moved = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transaction is required to claim a group of files atomically.
		$wpdb->query( 'START TRANSACTION' );
		try {
			foreach ( $items as $entry ) {
				$item    = $entry['item'];
				$source  = $entry['source'];
				$storage = wp_generate_uuid4() . '.' . self::TYPES[ (string) $item['mime_type'] ];
				$target  = $this->directory() . '/' . $storage;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move prevents a partially copied private document.
				if ( ! rename( $source, $target ) ) {
					throw new RuntimeException( 'The temporary upload could not be attached.' );
				}
				$moved[] = array( 'source' => $source, 'target' => $target );
				$ok = $wpdb->insert(
					$wpdb->prefix . 'nimble_ltc_quote_documents',
					array(
						'public_id'       => wp_generate_uuid4(),
						'company_id'      => 1,
						'quote_id'        => $qid,
						'filename'        => (string) $item['filename'],
						'storage_name'    => $storage,
						'mime_type'       => (string) $item['mime_type'],
						'size_bytes'      => (int) $item['size_bytes'],
						'include_on_send' => 1,
						'uploaded_by'     => $userId,
						'created_at'      => current_time( 'mysql', true ),
					)
				);
				if ( $ok === false ) {
					throw new RuntimeException( 'The temporary upload could not be registered.' );
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Completes the atomic multi-document claim.
			$wpdb->query( 'COMMIT' );
		} catch ( \Throwable $exception ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Rolls back a failed atomic multi-document claim.
			$wpdb->query( 'ROLLBACK' );
			foreach ( array_reverse( $moved ) as $paths ) {
				if ( is_file( $paths['target'] ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restores the private temporary file during rollback.
					rename( $paths['target'], $paths['source'] );
				}
			}
			if ( $exception instanceof RuntimeException ) {
				throw $exception;
			}
			throw new RuntimeException( 'The temporary upload could not be attached.' );
		}

		foreach ( $tokens as $token ) {
			delete_transient( 'nimble_ltc_quote_upload_' . $token );
		}
		return $this->list( $quotePublicId );
	}

	/** @return list<array<string,mixed>> */
	public function list( string $quotePublicId ): array {
		global $wpdb;
		$qid = $this->quotes->internalId( $quotePublicId );
		if ( ! $qid ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT public_id,filename,mime_type,size_bytes,include_on_send,created_at FROM {$wpdb->prefix}nimble_ltc_quote_documents WHERE quote_id=%d ORDER BY id", $qid ), ARRAY_A );
		return array_map(
			static fn( array $r ): array=>array_merge(
				$r,
				array(
					'size_bytes'      => (int) $r['size_bytes'],
					'include_on_send' => (bool) $r['include_on_send'],
				)
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/** @param array<string,mixed> $file @return array<string,mixed> */
	public function upload( string $quotePublicId, array $file, int $userId ): array {
		global $wpdb;
		$quote = $this->quotes->getByPublicId( $quotePublicId );
		if ( $quote === array() ) {
			throw new RuntimeException( 'The quote was not found.' );
		} if ( $quote['status'] !== 'draft' ) {
			throw new RuntimeException( 'Documents can only be changed on a draft.' );
		}
		$validated = $this->validateUpload( $file );
		$size      = $validated['size_bytes'];
		$mime      = $validated['mime_type'];
		$name      = $validated['filename'];
		$dir     = $this->directory();
		$storage = wp_generate_uuid4() . '.' . self::TYPES[ $mime ];
		$target  = $dir . '/' . $storage;

		$this->storeUpload( $file, $target, $storage, $dir );

		$ok = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_quote_documents',
			array(
				'public_id'       => wp_generate_uuid4(),
				'company_id'      => 1,
				'quote_id'        => $this->quotes->internalId( $quotePublicId ),
				'filename'        => $name,
				'storage_name'    => $storage,
				'mime_type'       => $mime,
				'size_bytes'      => $size,
				'include_on_send' => 1,
				'uploaded_by'     => $userId,
				'created_at'      => current_time( 'mysql', true ),
			)
		);
		if ( $ok === false ) {
			wp_delete_file( $target );
			throw new RuntimeException( 'The document could not be registered.' );}
		$items = $this->list( $quotePublicId );
		return end( $items ) ?: array();
	}

	/**
	 * Et tilbudsbrev, der ikke kom gennem en formular.
	 *
	 * upload() kræver en rigtig HTTP-upload - is_uploaded_file() - og det er
	 * rigtigt dér: filen kommer fra en browser, og intet andet må kunne lægge
	 * sig i den mappe. Men et gammelt tilbud ligger i arkivet som bytes, og
	 * det skal kunne hæftes på den række, der skrives bagud.
	 *
	 * Samme kontrol af type og størrelse, kun uden kravet om en upload. Og
	 * uden kravet om kladde: rækken er allerede sat til vundet, når brevet
	 * kommer på.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * @param bool $includeOnSend Om filen skal med, naar tilbuddet sendes.
	 *                            Falsk for kundens eget svar: det er bevis,
	 *                            ikke noget han skal have retur. Skal kunne
	 *                            saettes her, fordi setIncluded() kun tager
	 *                            kladder - og en raekke skrevet bagud er
	 *                            laast, saa snart den er vundet.
	 */
	public function storeBytes( string $quotePublicId, string $bytes, string $filename, int $userId, bool $includeOnSend = true ): array {
		global $wpdb;
		$quoteId = $this->quotes->internalId( $quotePublicId );
		if ( $quoteId < 1 ) {
			throw new RuntimeException( 'The quote was not found.' );
		}
		$size = strlen( $bytes );
		if ( $size < 1 || $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The document may not exceed 10 MB.' );
		}
		$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->buffer( $bytes );
		if ( ! is_string( $mime ) || ! isset( self::TYPES[ $mime ] ) ) {
			throw new RuntimeException( 'The file type is not allowed.' );
		}
		$name = sanitize_file_name( $filename );
		if ( $name === '' ) {
			$name = 'tilbud.' . self::TYPES[ $mime ];
		}

		$dir     = $this->directory();
		$storage = wp_generate_uuid4() . '.' . self::TYPES[ $mime ];
		$target  = $dir . '/' . $storage;
		if ( file_put_contents( $target, $bytes, LOCK_EX ) === false ) {
			throw new RuntimeException( 'The document could not be saved.' );
		}

		$ok = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_quote_documents',
			array(
				'public_id'       => wp_generate_uuid4(),
				'company_id'      => 1,
				'quote_id'        => $quoteId,
				'filename'        => mb_substr( $name, 0, 190 ),
				'storage_name'    => $storage,
				'mime_type'       => $mime,
				'size_bytes'      => $size,
				'include_on_send' => $includeOnSend ? 1 : 0,
				'uploaded_by'     => $userId,
				'created_at'      => current_time( 'mysql', true ),
			)
		);
		if ( $ok === false ) {
			wp_delete_file( $target );
			throw new RuntimeException( 'The document could not be registered.' );
		}
		$items = $this->list( $quotePublicId );
		return end( $items ) ?: array();
	}

	public function remove( string $quotePublicId, string $publicId ): bool {
		global $wpdb;
		$quote = $this->quotes->getByPublicId( $quotePublicId );
		if ( $quote === array() || $quote['status'] !== 'draft' ) {
			throw new RuntimeException( 'Documents can only be changed on a draft.' );
		}
		$row = $this->row( $publicId, $this->quotes->internalId( $quotePublicId ) );
		if ( $row === array() ) {
			return false;
		}
		$ok = $wpdb->delete( $wpdb->prefix . 'nimble_ltc_quote_documents', array( 'id' => (int) $row['id'] ), array( '%d' ) );
		if ( $ok ) {
			$path = $this->directory() . '/' . basename( (string) $row['storage_name'] );
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		} return (bool) $ok;
	}

	public function setIncluded( string $quotePublicId, string $publicId, bool $include ): bool {
		global $wpdb;
		$quote = $this->quotes->getByPublicId( $quotePublicId );
		if ( $quote === array() || $quote['status'] !== 'draft' ) {
			throw new RuntimeException( 'Documents can only be changed on a draft.' );
		} return false !== $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_quote_documents',
			array( 'include_on_send' => $include ? 1 : 0 ),
			array(
				'public_id' => $publicId,
				'quote_id'  => $this->quotes->internalId( $quotePublicId ),
			),
			array( '%d' ),
			array( '%s', '%d' )
		); }

	/** @return array<string,mixed> */
	public function download( string $quotePublicId, string $publicId ): array {
		$row = $this->row( $publicId, $this->quotes->internalId( $quotePublicId ) );
		if ( $row === array() ) {
			return array();
		} $path = $this->directory() . '/' . basename( (string) $row['storage_name'] );
		return is_file( $path ) ? array_merge( $row, array( 'path' => $path ) ) : array(); }
	/**
	 * Attachments for wp_mail(), keyed by the name the recipient should see.
	 *
	 * The file on disk carries a random storage name, so a plain list of paths
	 * reaches the customer as "9f3a2c....pdf". wp_mail() uses a string key as the
	 * attachment name, which is what makes the original filename survive.
	 *
	 * @return array<string,string>
	 */
	public function attachments( string $quotePublicId, ?array $selected = null ): array {
		$out = array();
		foreach ( $this->list( $quotePublicId ) as $d ) {
			if ( ( $selected === null && $d['include_on_send'] ) || ( $selected !== null && in_array( $d['public_id'], $selected, true ) ) ) {
				$r = $this->download( $quotePublicId, (string) $d['public_id'] );
				if ( $r !== array() ) {
					$out[ self::attachmentName( $out, (string) ( $r['filename'] ?? '' ), (string) $r['path'] ) ] = $r['path'];
				}
			}
		}
		return $out;
	}

	/**
	 * A name no other attachment in this email already uses - two files called
	 * "tilbud.pdf" would otherwise collapse into one array key, and one of them
	 * would silently not be sent.
	 *
	 * @param array<string,string> $taken
	 */
	private static function attachmentName( array $taken, string $filename, string $path ): string {
		$name = sanitize_file_name( $filename );
		if ( '' === $name ) {
			$name = basename( $path );
		}
		if ( ! isset( $taken[ $name ] ) ) {
			return $name;
		}
		$extension = (string) pathinfo( $name, PATHINFO_EXTENSION );
		$stem      = '' !== $extension ? substr( $name, 0, -( strlen( $extension ) + 1 ) ) : $name;
		$suffix    = '' !== $extension ? '.' . $extension : '';
		for ( $index = 2; $index < 200; $index++ ) {
			$candidate = $stem . '-' . $index . $suffix;
			if ( ! isset( $taken[ $candidate ] ) ) {
				return $candidate;
			}
		}
		return $stem . '-' . wp_generate_password( 6, false, false ) . $suffix;
	}
	private function row( string $publicId, int $qid ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_quote_documents WHERE public_id=%s AND quote_id=%d", $publicId, $qid ), ARRAY_A );
		return is_array( $r ) ? $r : array(); }
	/** @param array<string,mixed> $file @return array{filename:string,mime_type:string,size_bytes:int} */
	private function validateUpload( array $file ): array {
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( (string) ( $file['tmp_name'] ?? '' ) ) ) {
			throw new RuntimeException( 'The upload was not received correctly.' );
		}
		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 || $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The document may not exceed 10 MB.' );
		}
		$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->file( (string) $file['tmp_name'] );
		if ( ! is_string( $mime ) || ! isset( self::TYPES[ $mime ] ) ) {
			throw new RuntimeException( 'The file type is not allowed.' );
		}
		$name = sanitize_file_name( (string) ( $file['name'] ?? 'document' ) );
		$ext  = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( $ext !== self::TYPES[ $mime ] && ! ( $mime === 'image/jpeg' && $ext === 'jpeg' ) ) {
			throw new RuntimeException( 'The file type and extension do not match.' );
		}
		return array( 'filename' => $name, 'mime_type' => $mime, 'size_bytes' => $size );
	}
	/** @param array<string,mixed> $file */
	private function storeUpload( array $file, string $target, string $storage, string $dir ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$privateUploadDir = static function ( array $uploads ) use ( $dir ): array {
			return array_merge( $uploads, array( 'path' => $dir, 'basedir' => $dir, 'subdir' => '', 'url' => '', 'baseurl' => '' ) );
		};
		add_filter( 'upload_dir', $privateUploadDir );
		try {
			$uploaded = wp_handle_upload( $file, array( 'test_form' => false, 'unique_filename_callback' => static fn(): string => $storage ) );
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
	private function cleanupTemporary(): void {
		$cutoff = time() - self::TEMP_TTL;
		foreach ( glob( $this->temporaryDirectory() . '/*' ) ?: array() as $path ) {
			if ( is_file( $path ) && filemtime( $path ) < $cutoff ) {
				wp_delete_file( $path );
			}
		}
	}
	private function temporaryDirectory(): string {
		$dir = $this->directory() . '/temporary';
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( 'Temporary document storage could not be created.' );
		}
		return $dir;
	}
	private function directory(): string {
		$u   = wp_upload_dir();
		$dir = rtrim( (string) $u['basedir'], '/' ) . '/nimble-ltc-private/quotes';
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( 'The private document directory could not be created.' );
		}$root = dirname( $dir );
		if ( ! is_file( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" );
		}if ( ! is_file( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "Deny from all\n" );
		}return $dir; }
}
