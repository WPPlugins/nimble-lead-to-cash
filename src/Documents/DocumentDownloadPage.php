<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Documents;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\DocumentRepository;
use NimblePlugins\LeadToCash\Services\TermsAttachment;

/**
 * Serves an uploaded enquiry or customer document.
 *
 * The files live outside the web root, so this is the only way to reach one,
 * and it requires a signed-in user with decrypt rights.
 */
final class DocumentDownloadPage {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly DocumentRepository $documents,
		private readonly ?TermsAttachment $terms = null
	) {
	}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'render' ), -20 );
	}

	public function render(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}

		$requestUri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$path       = (string) ( wp_parse_url( $requestUri, PHP_URL_PATH ) ?: '' );
		$home       = rtrim( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '' ), '/' );
		$relative   = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );

		$isTerms = preg_match( '#^/nimble-ltc/terms/?$#i', $relative ) === 1;
		if ( ! $isTerms && preg_match( '#^/nimble-ltc/documents/([a-f0-9-]{36})/?$#i', $relative, $matches ) !== 1 ) {
			return;
		}

		$user = $this->sessions->currentUser();
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			$this->error( 'Sign-in required.', 401 );
		}

		if ( $isTerms ) {
			$this->renderTerms();
		}

		$document = $this->documents->download( strtolower( $matches[1] ) );
		if ( $document === array() ) {
			$this->error( 'The document was not found.', 404 );
		}

		$bytes = file_get_contents( $document['path'] );
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: ' . $document['mime_type'] );
		header( 'Content-Length: ' . strlen( (string) $bytes ) );
		header( 'Content-Disposition: ' . AttachmentHeader::build( 'attachment', (string) $document['filename'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary document bytes must not be HTML escaped.
		exit;
	}

	/**
	 * Shows exactly what a customer would receive: the uploaded PDF when there
	 * is one, otherwise the written terms rendered on the spot. Inline, so it
	 * opens in the browser rather than landing in the downloads folder.
	 */
	private function renderTerms(): never {
		$prepared = $this->terms?->attachment();
		if ( $prepared === null ) {
			$this->error( 'No terms of trade have been saved.', 404 );
		}

		$bytes = file_get_contents( $prepared['path'] );
		$this->terms?->release( $prepared );
		if ( $bytes === false ) {
			$this->error( 'The terms of trade could not be read.', 404 );
		}

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'Content-Disposition: ' . AttachmentHeader::build( 'inline', $prepared['name'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary document bytes must not be HTML escaped.
		exit;
	}

	private function error( string $message, int $status ): never {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type:text/plain;charset=UTF-8' );
		echo esc_html( $message );
		exit;
	}
}
