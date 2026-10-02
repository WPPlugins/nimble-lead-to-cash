<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Pdf;

/**
 * Fetches the payment QR code (see PaymentQr) and turns it
 * into lossless black-and-white samples for PdfCanvas::registerGrayImage().
 *
 * Deliberately not the JPEG path LogoImageProvider uses: a QR code is nothing
 * but hard edges, and JPEG ringing around them is what makes a printed code
 * refuse to scan. Every pixel is pushed to pure black or pure white, so the
 * result is exactly two tones and deflates to a few kilobytes.
 *
 * Anything that fails - no GD, unreachable URL, a file that is not an image -
 * results in no QR being drawn rather than a broken PDF.
 */
final class QrImageProvider {

	private const CACHE_TTL  = 12 * HOUR_IN_SECONDS;
	private const MAX_BYTES  = 5 * 1024 * 1024;
	/** Beyond this the extra pixels are invisible in a 72pt square on paper. */
	private const MAX_PIXELS = 600;
	/**
	 * A ceiling on what is decoded at all. GD allocates about four bytes per pixel
	 * outside PHP's memory_limit, so a 5 MB PNG of flat colour would be tens of
	 * megapixels and kill the request before MAX_PIXELS ever applied. A QR from a
	 * payment portal is a fraction of this.
	 */
	private const MAX_DECODE_PIXELS = 4000000;

	/** @return array{data:string,width:int,height:int}|null */
	public function fetch( string $url ): ?array {
		$url = trim( $url );
		if ( $url === '' || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'gzcompress' ) ) {
			return null;
		}

		$cacheKey = 'nimble_ltc_qr_' . md5( $url );
		$cached   = get_transient( $cacheKey );
		if ( is_array( $cached ) && array_key_exists( 'data', $cached ) ) {
			// Stored base64: raw image bytes are not valid UTF-8, and wpdb strips the
			// invalid bytes out of the serialised option, so the cache never read back
			// and every render re-fetched over HTTP.
			$cached['data'] = $cached['data'] !== '' ? (string) base64_decode( (string) $cached['data'], true ) : '';
			return $cached['data'] === '' ? null : $cached; // phpcs:ignore -- cached shape matches the return type.
		}

		$prepared = $this->prepare( $url );
		$storable = $prepared === null
			? array( 'data' => '', 'width' => 0, 'height' => 0 )
			: array( 'data' => base64_encode( $prepared['data'] ), 'width' => $prepared['width'], 'height' => $prepared['height'] );
		set_transient( $cacheKey, $storable, self::CACHE_TTL );
		return $prepared;
	}

	/** @return array{data:string,width:int,height:int}|null */
	private function prepare( string $url ): ?array {
		if ( ! function_exists( 'wp_remote_get' ) ) {
			return null;
		}
		$response = wp_remote_get(
			$url,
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

		$size = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $body ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a file that is not an image simply yields no QR.
		if ( ! is_array( $size ) || (int) ( $size[0] ?? 0 ) < 1 || (int) ( $size[1] ?? 0 ) < 1 ) {
			return null;
		}
		if ( (int) $size[0] * (int) $size[1] > self::MAX_DECODE_PIXELS ) {
			return null;
		}

		$source = @imagecreatefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- deliberately tolerant of unsupported/corrupt image data.
		if ( $source === false ) {
			return null;
		}
		$width  = imagesx( $source );
		$height = imagesy( $source );
		if ( $width < 8 || $height < 8 ) {
			imagedestroy( $source );
			return null;
		}

		// Flatten first: a transparent PNG would otherwise read as black.
		$flat  = imagecreatetruecolor( $width, $height );
		$white = imagecolorallocate( $flat, 255, 255, 255 );
		if ( $white !== false ) {
			imagefill( $flat, 0, 0, $white );
		}
		imagealphablending( $flat, true );
		imagecopy( $flat, $source, 0, 0, 0, 0, $width, $height );
		imagedestroy( $source );

		if ( $width > self::MAX_PIXELS || $height > self::MAX_PIXELS ) {
			$scale     = self::MAX_PIXELS / max( $width, $height );
			$newWidth  = max( 8, (int) round( $width * $scale ) );
			$newHeight = max( 8, (int) round( $height * $scale ) );
			$resized   = imagecreatetruecolor( $newWidth, $newHeight );
			$fill      = imagecolorallocate( $resized, 255, 255, 255 );
			if ( $fill !== false ) {
				imagefill( $resized, 0, 0, $fill );
			}
			// Resampling before the threshold keeps module edges where they belong.
			imagecopyresampled( $resized, $flat, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height );
			imagedestroy( $flat );
			$flat   = $resized;
			$width  = $newWidth;
			$height = $newHeight;
		}

		$samples = '';
		for ( $y = 0; $y < $height; $y++ ) {
			for ( $x = 0; $x < $width; $x++ ) {
				$rgb       = imagecolorat( $flat, $x, $y );
				$luminance = ( ( ( $rgb >> 16 ) & 0xFF ) * 299 + ( ( $rgb >> 8 ) & 0xFF ) * 587 + ( $rgb & 0xFF ) * 114 ) / 1000;
				$samples  .= $luminance < 128 ? "\x00" : "\xFF";
			}
		}
		imagedestroy( $flat );

		$deflated = gzcompress( $samples, 9 );
		if ( $deflated === false ) {
			return null;
		}

		return array(
			'data'   => $deflated,
			'width'  => $width,
			'height' => $height,
		);
	}
}
