<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * The payment QR code shown on invoices.
 *
 * Lead to Cash has no idea which payment provider the code belongs to. It offers
 * the slot; a separately installed integration (the MobilePay add-on, say) fills
 * it through the `nimble_ltc_payment_qr` filter:
 *
 *     add_filter( 'nimble_ltc_payment_qr', fn () => array(
 *         'url'   => 'https://example.dk/wp-content/uploads/qr.png',
 *         'label' => 'MobilePay 119121',
 *     ) );
 *
 * The URL must point at a PNG or JPG; an SVG cannot be drawn into the PDF.
 */
final class PaymentQr {

	/** @return array{url:string,label:string} */
	public static function get(): array {
		$qr = apply_filters( 'nimble_ltc_payment_qr', array( 'url' => '', 'label' => '' ) );
		if ( ! is_array( $qr ) ) {
			$qr = array();
		}

		return array(
			'url'   => esc_url_raw( trim( (string) ( $qr['url'] ?? '' ) ) ),
			'label' => sanitize_text_field( trim( (string) ( $qr['label'] ?? '' ) ) ),
		);
	}
}
