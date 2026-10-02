<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * A permanent record of every invoice removed by the purge route.
 *
 * Removing a finalised invoice is the one deliberate exception to the rule that
 * they are retained, and deleting the row takes its number, its total and its
 * whole event history with it. This keeps a short, indelible line behind: what
 * the invoice was, who removed it and when. It lives in an option rather than a
 * table so that it survives the deletion of everything the invoice touched.
 *
 * It is also what stops a number from being reused: nextInvoiceNumber() counts
 * purged numbers as taken.
 */
final class PurgeLog {

	private const OPTION = 'nimble_ltc_purged_invoices';

	/** Enough to cover a setup phase many times over; older entries are kept, not rotated. */
	private const MAX_ENTRIES = 2000;

	/**
	 * @param array<string,mixed> $invoice The invoice row, as read before deletion.
	 * @param list<string> $acknowledged Addresses the administrator answered for.
	 * @return array<string,mixed> The recorded entry.
	 */
	public function record( array $invoice, int $userId, array $acknowledged = array() ): array {
		$entry = array(
			'public_id'      => sanitize_text_field( (string) ( $invoice['public_id'] ?? '' ) ),
			'invoice_number' => sanitize_text_field( (string) ( $invoice['invoice_number'] ?? '' ) ),
			'status'         => sanitize_text_field( (string) ( $invoice['status'] ?? '' ) ),
			'currency'       => sanitize_text_field( (string) ( $invoice['currency'] ?? '' ) ),
			'total_minor'    => (int) ( $invoice['total_minor'] ?? 0 ),
			'contact_id'     => (int) ( $invoice['contact_id'] ?? 0 ),
			'created_at'     => sanitize_text_field( (string) ( $invoice['created_at'] ?? '' ) ),
			'purged_at'      => current_time( 'mysql', true ),
			'purged_by'      => max( 0, $userId ),
			// The addresses the invoice had been emailed to that the plugin did
			// not recognise, and which the administrator answered for.
			'acknowledged'   => array_values(
				array_filter(
					array_map( static fn( $address ) => sanitize_email( (string) $address ), $acknowledged )
				)
			),
		);

		$entries   = $this->entries();
		$entries[] = $entry;
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES );
		}
		update_option( self::OPTION, $entries, false );

		return $entry;
	}

	/** @return list<array<string,mixed>> */
	public function entries(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_values( array_filter( $stored, 'is_array' ) );
	}

	/**
	 * The highest sequence number ever used under this prefix, purged ones
	 * included, so a removed invoice's number is never handed out again.
	 */
	public function highestNumberFor( string $prefix ): int {
		$highest = 0;
		$length  = strlen( $prefix );
		foreach ( $this->entries() as $entry ) {
			$number = (string) ( $entry['invoice_number'] ?? '' );
			if ( $number === '' || strncmp( $number, $prefix, $length ) !== 0 ) {
				continue;
			}
			$sequence = (int) preg_replace( '/\D+/', '', substr( $number, $length ) );
			$highest  = max( $highest, $sequence );
		}
		return $highest;
	}
}
