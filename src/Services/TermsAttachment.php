<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Services\Pdf\LogoImageProvider;
use NimblePlugins\LeadToCash\Services\Pdf\PdfCanvas;
use NimblePlugins\LeadToCash\Services\Pdf\TermsPdfRenderer;

/**
 * Turns the company's terms of trade into a file that can be attached to an
 * outgoing quote or invoice.
 *
 * An uploaded PDF wins: the written text is the simple option for a company
 * that has no finished document. When the text is used, a PDF is rendered on
 * the spot into a temporary file, which the caller must delete - attachment()
 * says which case it is.
 */
final class TermsAttachment {

	public function __construct(
		private readonly CompanySettings $settings,
		private readonly TermsDocument $document,
		private readonly ?LogoImageProvider $logos = null
	) {
	}

	/**
	 * The terms of trade as a file, or null when none are configured.
	 *
	 * Never throws: a company that has not filled the section in is the normal
	 * case, and a rendering failure must not stop an invoice from going out.
	 *
	 * @return array{name:string,path:string,temporary:bool}|null
	 */
	public function attachment(): ?array {
		$uploaded = $this->document->path();
		if ( $uploaded !== null ) {
			return array(
				'name'      => $this->displayName( $this->document->name() ),
				'path'      => $uploaded,
				'temporary' => false,
			);
		}

		$settings = $this->settings->get();
		$text     = trim( (string) ( $settings['terms_text'] ?? '' ) );
		if ( $text === '' ) {
			return null;
		}

		/*
		 * Everything, not just the rendering: wp_unique_filename() runs a filter
		 * anyone can hook, and file_put_contents() on a full temp directory raises
		 * a warning that an error handler may turn into an exception. Terms of
		 * trade must never be the reason an invoice fails to go out.
		 */
		try {
			$bytes     = $this->renderText( $settings, $text );
			$directory = get_temp_dir();
			$path      = trailingslashit( $directory ) . wp_unique_filename(
				$directory,
				'nimble-ltc-terms-' . wp_generate_uuid4() . '.pdf'
			);
			if ( file_put_contents( $path, $bytes, LOCK_EX ) === false ) {
				return null;
			}
		} catch ( \Throwable $error ) {
			return null;
		}

		return array(
			'name'      => $this->defaultName( $settings ),
			'path'      => $path,
			'temporary' => true,
		);
	}

	/**
	 * A name no other attachment is using yet.
	 *
	 * wp_mail() keys attachments by the name the recipient sees, so two files
	 * called "betingelser.pdf" would silently become one - and a terms document
	 * that happens to match the invoice's own name would replace the invoice.
	 *
	 * @param array<string,string> $taken
	 */
	public static function uniqueName( array $taken, string $name ): string {
		$key = $name;
		for ( $index = 2; isset( $taken[ $key ] ) && $index < 200; $index++ ) {
			$extension = (string) pathinfo( $name, PATHINFO_EXTENSION );
			$stem      = '' !== $extension ? substr( $name, 0, -( strlen( $extension ) + 1 ) ) : $name;
			$key       = $stem . '-' . $index . ( '' !== $extension ? '.' . $extension : '' );
		}
		return $key;
	}

	/** Deletes the file attachment() created, if it created one. @param array{name:string,path:string,temporary:bool}|null $prepared */
	public function release( ?array $prepared ): void {
		if ( $prepared === null || $prepared['temporary'] !== true ) {
			return;
		}
		if ( is_file( $prepared['path'] ) ) {
			wp_delete_file( $prepared['path'] );
		}
	}

	/** @param array<string,mixed> $settings */
	private function renderText( array $settings, string $text ): string {
		$canvas   = new PdfCanvas();
		$logos    = $this->logos ?? new LogoImageProvider();
		$logo     = null;
		$logoUrl  = trim( (string) ( $settings['logo_url'] ?? '' ) );
		if ( $logoUrl !== '' ) {
			$image = $logos->fetch( $logoUrl );
			if ( $image !== null ) {
				$logo = array(
					'name'   => $canvas->registerImage( $image['data'], $image['width'], $image['height'] ),
					'width'  => $image['width'],
					'height' => $image['height'],
				);
			}
		}

		return ( new TermsPdfRenderer( $canvas ) )->render( $settings, $text, $logo );
	}

	/** The uploaded file keeps its own name, as long as it still ends in .pdf. */
	private function displayName( string $name ): string {
		$name = sanitize_file_name( $name );
		if ( $name === '' ) {
			return $this->defaultName( $this->settings->get() );
		}
		if ( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ) !== 'pdf' ) {
			$name .= '.pdf';
		}
		return $name;
	}

	/** @param array<string,mixed> $settings */
	private function defaultName( array $settings ): string {
		return ( $settings['locale'] ?? 'en_US' ) === 'da_DK'
			? 'handelsbetingelser.pdf'
			: 'terms-of-trade.pdf';
	}
}
