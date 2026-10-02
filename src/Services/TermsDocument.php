<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use RuntimeException;

/**
 * The company's terms of trade as an uploaded PDF.
 *
 * One file per installation, stored outside the web root next to the other
 * private documents and reachable only through an authenticated route. The
 * file name on disk is a UUID; the name the customer sees is kept in the
 * company settings.
 */
final class TermsDocument {

	/** A terms document is text; five megabytes is already generous. */
	private const MAX_SIZE = 5242880;

	public function __construct( private readonly CompanySettings $settings ) {}

	/**
	 * Replace the stored terms document with an uploaded PDF.
	 *
	 * @param array<string,mixed> $file One entry of $_FILES.
	 * @return array{name:string,size_bytes:int}
	 */
	public function store( array $file ): array {
		$validated = $this->validateUpload( $file );
		$directory = $this->directory();
		$storage   = wp_generate_uuid4() . '.pdf';
		$target    = $directory . '/' . $storage;

		// validateUpload() checked the sanitised name; wp_handle_upload() must see
		// the same one, or its own filetype check can disagree with ours.
		$file['name'] = $validated['filename'];
		$this->storeUpload( $file, $target, $storage, $directory );

		$previous = $this->storageName();
		$this->settings->saveTermsDocument( $storage, $validated['filename'] );

		/*
		 * Only after the new file is recorded, so a failed save leaves the old
		 * document in place rather than none at all - and only if this upload is
		 * still the one on record, so a simultaneous second upload does not have
		 * its file deleted underneath it.
		 */
		if ( $previous !== '' && $previous !== $storage && $this->storageName() === $storage ) {
			$old = $directory . '/' . $previous;
			if ( is_file( $old ) ) {
				wp_delete_file( $old );
			}
		}

		return array(
			'name'       => $validated['filename'],
			'size_bytes' => $validated['size_bytes'],
		);
	}

	/** Remove the stored terms document, if there is one. */
	public function remove(): void {
		$storage = $this->storageName();
		if ( $storage === '' ) {
			return;
		}

		$path = $this->directoryPath() . '/' . $storage;
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}

		$this->settings->saveTermsDocument( '', '' );
	}

	/** The name the recipient sees, empty when no document is stored. */
	public function name(): string {
		$settings = $this->settings->get();
		return sanitize_file_name( (string) ( $settings['terms_pdf_name'] ?? '' ) );
	}

	/**
	 * Absolute path of the stored document, or null when there is none.
	 *
	 * Returns null for a setting that points at a file which is no longer on
	 * disk, so a lost file degrades to "no terms attached" rather than a fatal
	 * send.
	 */
	public function path(): ?string {
		$storage = $this->storageName();
		if ( $storage === '' ) {
			return null;
		}

		$path = $this->directoryPath() . '/' . $storage;
		return is_file( $path ) ? $path : null;
	}

	private function storageName(): string {
		$settings = $this->settings->get();
		$storage  = sanitize_file_name( (string) ( $settings['terms_pdf_storage'] ?? '' ) );
		// sanitize_file_name() already strips separators; the check is belt and
		// braces against a stored value written before this class existed.
		if ( $storage === '' || str_contains( $storage, '/' ) || str_contains( $storage, '\\' ) ) {
			return '';
		}
		return $storage;
	}

	/** @param array<string,mixed> $file @return array{filename:string,size_bytes:int} */
	private function validateUpload( array $file ): array {
		if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( (string) ( $file['tmp_name'] ?? '' ) ) ) {
			throw new RuntimeException( 'The upload was not received correctly.' );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size < 1 || $size > self::MAX_SIZE ) {
			throw new RuntimeException( 'The terms of trade may not exceed 5 MB.' );
		}

		// Trust the file's own bytes rather than the browser's claim.
		$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->file( (string) $file['tmp_name'] );
		if ( $mime !== 'application/pdf' ) {
			throw new RuntimeException( 'The terms of trade must be a PDF.' );
		}

		$name = sanitize_file_name( (string) ( $file['name'] ?? 'terms.pdf' ) );
		if ( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'pdf' ) {
			throw new RuntimeException( 'The terms of trade must be a PDF.' );
		}

		return array(
			'filename'   => $name,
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

		/*
		 * A media offload plugin listening on these would copy the file to a public
		 * bucket, which is the one place this document must not be. A callback
		 * registered last does not suppress the earlier ones - filters are a chain -
		 * so the hooks are detached outright and put back afterwards.
		 */
		$suspended = array();
		foreach ( array( 'wp_handle_upload_prefilter', 'wp_handle_upload', 'upload_mimes' ) as $hook ) {
			if ( isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
				$suspended[ $hook ] = $GLOBALS['wp_filter'][ $hook ];
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}
		}

		add_filter( 'upload_dir', $privateUploadDir );
		try {
			$uploaded = wp_handle_upload(
				$file,
				array(
					'test_form'                => false,
					'mimes'                    => array( 'pdf' => 'application/pdf' ),
					'unique_filename_callback' => static fn(): string => $storage,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $privateUploadDir );
			foreach ( $suspended as $hook => $callbacks ) {
				$GLOBALS['wp_filter'][ $hook ] = $callbacks;
			}
		}

		if ( isset( $uploaded['error'] ) || ! isset( $uploaded['file'] ) || $uploaded['file'] !== $target ) {
			if ( isset( $uploaded['file'] ) && is_string( $uploaded['file'] ) && is_file( $uploaded['file'] ) ) {
				wp_delete_file( $uploaded['file'] );
			}
			throw new RuntimeException( 'The terms of trade could not be saved.' );
		}
	}

	/** Path only, without creating anything — for reads. */
	private function directoryPath(): string {
		$uploads = wp_upload_dir();
		return rtrim( (string) $uploads['basedir'], '/' ) . '/nimble-ltc-private/terms';
	}

	private function directory(): string {
		$directory = $this->directoryPath();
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
