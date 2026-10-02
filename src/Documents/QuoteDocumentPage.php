<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\Documents;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\QuoteDocumentRepository;
use NimblePlugins\LeadToCash\Repositories\QuoteRepository;
use NimblePlugins\LeadToCash\Services\InvoicePdfService;

final class QuoteDocumentPage {

	public function __construct( private readonly SessionService $sessions, private readonly QuoteRepository $quotes, private readonly QuoteDocumentRepository $documents, private readonly InvoicePdfService $pdf ) {}
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'render' ), -20 );}
	public function render(): void {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return;
		}
		$requestUri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$path       = (string) ( wp_parse_url( $requestUri, PHP_URL_PATH ) ?: '' );
		$home       = rtrim( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '' ), '/' );
		$rel        = '/' . ltrim( substr( $path, strlen( $home ) ), '/' );
		if ( ! preg_match( '#^/nimble-ltc/quotes/([a-f0-9-]{36})/(preview|download|documents/([a-f0-9-]{36}))/?$#i', $rel, $m ) ) {
			return;
		}
		$user = $this->sessions->currentUser();
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			$this->error( 'Sign-in required.', 401 );
		}
		$quote = $this->quotes->getByPublicId( strtolower( $m[1] ) );
		if ( $quote === array() ) {
			$this->error( 'The quote was not found.', 404 );
		}
		if ( str_starts_with( $m[2], 'documents/' ) ) {
			$doc = $this->documents->download( strtolower( $m[1] ), strtolower( $m[3] ) );
			if ( $doc === array() ) {
				$this->error( 'The document was not found.', 404 );
			}$bytes = file_get_contents( $doc['path'] );
			$name   = $doc['filename'];
			$mime   = $doc['mime_type'];
			$disp   = 'attachment';
		} else {
			$bytes = $this->pdf->renderQuote( $quote );
			$name  = $this->pdf->quoteFilename( $quote );
			$mime  = 'application/pdf';
			$disp  = $m[2] === 'download' ? 'attachment' : 'inline';}
			status_header( 200 );
			nocache_headers();
			header( 'Content-Type: ' . $mime );
			header( 'Content-Length: ' . strlen( (string) $bytes ) );
			header( 'Content-Disposition: ' . AttachmentHeader::build( $disp, (string) $name ) );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary document bytes must not be HTML escaped.
			exit;
	}
	private function error( string $m, int $s ): never {
		status_header( $s );
		nocache_headers();
		header( 'Content-Type:text/plain;charset=UTF-8' );
		echo esc_html( $m );
		exit;}
}
