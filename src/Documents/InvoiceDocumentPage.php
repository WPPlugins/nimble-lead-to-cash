<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Documents;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\InvoiceRepository;
use NimblePlugins\LeadToCash\Services\InvoicePdfService;

final class InvoiceDocumentPage {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly InvoiceRepository $invoices,
		private readonly InvoicePdfService $pdf
	) {
	}

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybeRender' ), -20 );
	}

	public function maybeRender(): void {
		$match = $this->matchRequest();
		if ( $match === null ) {
			return;
		}

		$user = $this->sessions->currentUser();
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			$this->error( 'Sign-in required.', 401 );
		}

		$invoice = $this->invoices->getByPublicId( $match['id'] );
		if ( $invoice === array() ) {
			$this->error( 'The invoice was not found.', 404 );
		}

		$bytes       = $this->pdf->render( $invoice );
		$filename    = $this->pdf->filename( $invoice );
		$disposition = $match['mode'] === 'download' ? 'attachment' : 'inline';

		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'Content-Disposition: ' . AttachmentHeader::build( $disposition, $filename ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @return array{id:string,mode:string}|null */
	private function matchRequest(): ?array {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) )
			: 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			return null;
		}
		$uri      = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$path     = (string) ( wp_parse_url( $uri, PHP_URL_PATH ) ?: '' );
		$homePath = rtrim( (string) ( wp_parse_url( home_url( '/' ), PHP_URL_PATH ) ?: '' ), '/' );
		$relative = '/' . ltrim( substr( $path, strlen( $homePath ) ), '/' );
		if ( ! preg_match( '#^/nimble-ltc/invoices/([a-f0-9\-]{36})/(preview|download)/?$#i', $relative, $matches ) ) {
			return null;
		}
		return array(
			'id'   => strtolower( $matches[1] ),
			'mode' => strtolower( $matches[2] ),
		);
	}

	private function error( string $message, int $status ): never {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=' . get_bloginfo( 'charset' ) );
		echo esc_html( $message );
		exit;
	}
}
