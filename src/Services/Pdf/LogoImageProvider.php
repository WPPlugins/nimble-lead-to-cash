<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Pdf;

/**
 * Fetches the company logo (CompanySettings::logo_url) and normalises it
 * into a flat JPEG suitable for embedding as a PDF image XObject via
 * PdfCanvas::registerImage().
 *
 * PdfCanvas embeds images with the DCTDecode (JPEG) filter only, so any
 * uploaded PNG/GIF/WEBP logo is decoded with GD and re-encoded to JPEG here
 * (flattened onto a white background, since a JPEG has no transparency).
 * This mirrors the codebase's existing "no external library" approach to
 * document generation: GD is a standard PHP extension, not a Composer
 * package, the same precedent as using ZipArchive/SimpleXML for the price
 * list's .xlsx import.
 *
 * Fetching and decoding happen at most once per logo URL per cache window;
 * anything that fails (missing GD, unreachable URL, corrupt image) simply
 * results in no logo being drawn rather than a broken PDF.
 */
final class LogoImageProvider {

	private const CACHE_TTL = 12 * HOUR_IN_SECONDS;
	private const MAX_BYTES = 5 * 1024 * 1024;

	/** @return array{data:string,width:int,height:int}|null */
	public function fetch( string $logoUrl ): ?array {
		$logoUrl = trim( $logoUrl );
		if ( $logoUrl === '' || ! function_exists( 'imagecreatefromstring' ) ) {
			return null;
		}

		$cacheKey = 'nimble_ltc_logo_' . md5( $logoUrl );
		$cached   = get_transient( $cacheKey );
		if ( is_array( $cached ) && array_key_exists( 'data', $cached ) ) {
			// Stored base64: raw image bytes are not valid UTF-8, and wpdb strips the
			// invalid bytes out of the serialised option, so the cache never read back
			// and every render re-fetched over HTTP.
			$cached['data'] = $cached['data'] !== '' ? (string) base64_decode( (string) $cached['data'], true ) : '';
			return $cached['data'] === '' ? null : $cached; // phpcs:ignore -- cached shape matches the return type below.
		}

		$prepared = $this->prepare( $logoUrl );
		$storable = $prepared === null
			? array( 'data' => '', 'width' => 0, 'height' => 0 )
			: array( 'data' => base64_encode( $prepared['data'] ), 'width' => $prepared['width'], 'height' => $prepared['height'] );
		set_transient( $cacheKey, $storable, self::CACHE_TTL );
		return $prepared;
	}

	/** @return array{data:string,width:int,height:int}|null */
	private function prepare( string $logoUrl ): ?array {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}
		$response = wp_remote_get(
			$logoUrl,
			array(
				'timeout'             => 8,
				'limit_response_size' => self::MAX_BYTES,
			)
		);
		if ( is_wp_error( $response ) || (int) wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( $body === '' || strlen( $body ) > self::MAX_BYTES ) {
			return null;
		}

		$source = @imagecreatefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- deliberately tolerant of unsupported/corrupt image data.
		if ( $source === false ) {
			return null;
		}
		$width  = imagesx( $source );
		$height = imagesy( $source );
		if ( $width < 1 || $height < 1 ) {
			imagedestroy( $source );
			return null;
		}

		$flattened = imagecreatetruecolor( $width, $height );
		$white     = imagecolorallocate( $flattened, 255, 255, 255 );
		if ( $white !== false ) {
			imagefill( $flattened, 0, 0, $white );
		}
		imagealphablending( $flattened, true );
		imagecopy( $flattened, $source, 0, 0, 0, 0, $width, $height );
		imagedestroy( $source );

		ob_start();
		imagejpeg( $flattened, null, 85 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $flattened );
		if ( $jpeg === '' ) {
			return null;
		}

		return array(
			'data'   => $jpeg,
			'width'  => $width,
			'height' => $height,
		);
	}
}
