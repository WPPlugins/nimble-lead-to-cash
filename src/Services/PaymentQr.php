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
 *     add_filter( 'nimble_ltc_payment_qr', fn ( $qr, $invoice ) => array(
 *         'url'   => 'https://example.dk/wp-content/uploads/qr.png',
 *         'label' => 'MobilePay 119121',
 *     ), 10, 2 );
 *
 * The second argument is the invoice being rendered, so a provider can build a
 * code for that one bill. It is an empty array where no invoice is in hand.
 *
 * The URL must point at a PNG or JPG; an SVG cannot be drawn into the PDF.
 */
final class PaymentQr {

	/**
	 * The invoice is passed on, because a code that is to be scanned for one
	 * particular bill cannot be built without knowing which bill it is. It is
	 * optional: callers with no invoice in hand, such as the app bootstrap,
	 * still get whatever a provider offers without one.
	 *
	 * @param array<string,mixed> $invoice
	 * @return array{url:string,label:string}
	 */
	public static function get( array $invoice = array() ): array {
		$qr = apply_filters( 'nimble_ltc_payment_qr', array( 'url' => '', 'label' => '' ), $invoice );
		if ( ! is_array( $qr ) ) {
			$qr = array();
		}

		return array(
			'url'   => esc_url_raw( trim( (string) ( $qr['url'] ?? '' ) ) ),
			'label' => sanitize_text_field( trim( (string) ( $qr['label'] ?? '' ) ) ),
		);
	}
}
