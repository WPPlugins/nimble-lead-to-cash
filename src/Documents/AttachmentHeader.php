<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Documents;

/**
 * Builds the Content-Disposition header for a downloaded file.
 *
 * Browsers do not percent-decode the plain `filename=` token, so a name that was
 * simply rawurlencode()d reached the user's disk as "f%C3%A6rdig.pdf". RFC 5987's
 * `filename*=` carries the real UTF-8 name, with an ASCII-only `filename=` left in
 * place for anything that does not understand it.
 */
final class AttachmentHeader {

	public static function build( string $disposition, string $filename ): string {
		$disposition = 'inline' === $disposition ? 'inline' : 'attachment';

		$name = trim( str_replace( array( "\r", "\n", '"', '\\' ), '', $filename ) );
		if ( '' === $name ) {
			$name = 'download';
		}

		$ascii = (string) preg_replace( '/[^A-Za-z0-9._-]+/', '_', $name );
		$ascii = trim( $ascii, '_' );
		if ( '' === $ascii ) {
			$ascii = 'download';
		}

		return $disposition . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name );
	}
}
