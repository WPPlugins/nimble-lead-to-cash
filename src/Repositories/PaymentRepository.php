<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

use RuntimeException;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned transactional table.
final class PaymentRepository {
	public const METHODS = array( 'unknown', 'bank_transfer', 'mobilepay', 'card', 'cash', 'other' );

	/**
	 * Record or enrich the payment attached to an invoice.
	 *
	 * The default idempotency key is invoice-scoped because LTC currently marks
	 * invoices paid only after full settlement. Integrations that later support
	 * partial payments can provide their own stable idempotency_key per payment.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function recordForInvoice( string $invoicePublicId, array $input = array() ): array {
		global $wpdb;
		$invoice = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,public_id,total_minor,currency,paid_at FROM %i WHERE public_id=%s AND company_id=1 LIMIT 1',
				$wpdb->prefix . 'nimble_ltc_invoices',
				$invoicePublicId
			), ARRAY_A
		);
		if ( ! is_array( $invoice ) ) {
			throw new RuntimeException( 'The invoice was not found.' );
		}
		$gross = isset( $input['gross_minor'] ) ? max( 0, (int) $input['gross_minor'] ) : max( 0, (int) $invoice['total_minor'] );
		if ( $gross < 1 ) {
			return array();
		}
		$method = sanitize_key( (string) ( $input['method'] ?? 'unknown' ) );
		if ( ! in_array( $method, self::METHODS, true ) ) {
			$method = 'other';
		}
		$provider = sanitize_key( (string) ( $input['provider'] ?? '' ) );
		$provider = $provider !== '' ? mb_substr( $provider, 0, 60 ) : null;
		$source = sanitize_key( (string) ( $input['source'] ?? 'system' ) ) ?: 'system';
		$source = mb_substr( $source, 0, 40 );
		$external = sanitize_text_field( (string) ( $input['external_transaction_id'] ?? '' ) );
		$external = $external !== '' ? mb_substr( $external, 0, 190 ) : null;
		$fee = null;
		if ( array_key_exists( 'fee_minor', $input ) && $input['fee_minor'] !== null && $input['fee_minor'] !== '' ) {
			$fee = max( 0, min( $gross, (int) $input['fee_minor'] ) );
		}
		$net = $fee === null ? null : $gross - $fee;
		$paidAt = $this->dateTime( $input['paid_at'] ?? $invoice['paid_at'] ?? null );
		$rawKey = trim( (string) ( $input['idempotency_key'] ?? '' ) );
		$key = $rawKey !== '' ? hash( 'sha256', $rawKey ) : hash( 'sha256', 'invoice-paid|' . $invoicePublicId );
		$table = $wpdb->prefix . 'nimble_ltc_payments';
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT id,public_id,method,provider,source,fee_minor FROM %i WHERE company_id=1 AND idempotency_key=%s LIMIT 1', $table, $key ), ARRAY_A );
		$now = current_time( 'mysql', true );
		$data = array(
			'invoice_id' => (int) $invoice['id'],
			'method' => $method,
			'provider' => $provider,
			'source' => $source,
			'gross_minor' => $gross,
			'fee_minor' => $fee,
			'net_minor' => $net,
			'currency' => strtoupper( sanitize_text_field( (string) ( $input['currency'] ?? $invoice['currency'] ?? 'EUR' ) ) ),
			'external_transaction_id' => $external,
			'paid_at' => $paidAt,
			'updated_at' => $now,
		);
		if ( is_array( $existing ) ) {
			// A later provider callback may enrich the fallback "unknown" record.
			if ( $method === 'unknown' && (string) $existing['method'] !== 'unknown' ) { $data['method'] = (string) $existing['method']; }
			if ( $provider === null && ! empty( $existing['provider'] ) ) { $data['provider'] = (string) $existing['provider']; }
			if ( $source === 'system' && ! empty( $existing['source'] ) ) { $data['source'] = (string) $existing['source']; }
			if ( $fee === null && $existing['fee_minor'] !== null ) {
				$data['fee_minor'] = (int) $existing['fee_minor'];
				$data['net_minor'] = $gross - (int) $existing['fee_minor'];
			}
			$wpdb->update( $table, $data, array( 'id' => (int) $existing['id'], 'company_id' => 1 ) );
			$data['public_id'] = (string) $existing['public_id'];
			/**
			 * A payment has been written down.
			 *
			 * Lead to Cash records what was paid; what that means elsewhere is
			 * not its business. An accounting add-on can register the payment
			 * with the bookkeeping system from here without this plugin knowing
			 * that any such system exists. Deliberately a different hook from
			 * nimble_ltc_record_payment, which is the way IN: firing that one
			 * here would call straight back into this method.
			 */
			\NimblePlugins\LeadToCash\Services\OpenBalances::forget();
			do_action( 'nimble_ltc_payment_recorded', $invoicePublicId, $data + array( 'is_final' => $key === hash( 'sha256', 'invoice-paid|' . $invoicePublicId ) ) );
			return $data;
		}
		$publicId = wp_generate_uuid4();
		$wpdb->insert( $table, array_merge( $data, array(
			'public_id' => $publicId,
			'company_id' => 1,
			'idempotency_key' => $key,
			'created_at' => $now,
		) ) );
		if ( (int) $wpdb->insert_id < 1 ) {
			throw new RuntimeException( 'The payment could not be recorded.' );
		}
		$data['public_id'] = $publicId;
		/** This document is described on the update branch above. */
		\NimblePlugins\LeadToCash\Services\OpenBalances::forget();
		do_action( 'nimble_ltc_payment_recorded', $invoicePublicId, $data + array( 'is_final' => $key === hash( 'sha256', 'invoice-paid|' . $invoicePublicId ) ) );
		return $data;
	}

	/**
	 * What has been paid on each invoice so far, in minor units.
	 *
	 * @return array<int,int> invoice id => sum of gross
	 */
	public function paidByInvoice(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT invoice_id, SUM(gross_minor) paid FROM %i WHERE company_id=1 GROUP BY invoice_id', $wpdb->prefix . 'nimble_ltc_payments' ),
			ARRAY_A
		);
		$sums = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sums[ (int) $row['invoice_id'] ] = (int) $row['paid'];
		}
		return $sums;
	}

	public function paidForInvoice( int $invoiceId ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COALESCE(SUM(gross_minor),0) FROM %i WHERE company_id=1 AND invoice_id=%d', $wpdb->prefix . 'nimble_ltc_payments', $invoiceId )
		);
	}

	/** @return list<array<string,mixed>> Payments on one invoice, oldest first. */
	/**
	 * Retter gebyret på en betaling, der allerede er registreret.
	 *
	 * Gebyret kommer fra betalingsudbyderen eller fra et felt i dialogen, og
	 * begge kan tage fejl. Indtil nu fandtes der ingen vej tilbage: tallet var
	 * skrevet én gang og stod derefter fast, mens rapporten holdt det op mod
	 * regnskabet og meldte en difference, ingen kunne lukke.
	 *
	 * Bruttobeløbet røres ikke. Det er, hvad kunden betalte, og det hører ikke
	 * til i en gebyrrettelse - skal det ændres, er det en anden handling med
	 * andre følger.
	 *
	 * @return array<string,mixed> Den rettede betaling, eller en tom liste hvis den ikke findes.
	 */
	public function correctFee( string $paymentPublicId, int $feeMinor ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_payments';

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id,public_id,invoice_id,gross_minor,fee_minor FROM %i WHERE public_id=%s AND company_id=1 LIMIT 1',
				$table,
				$paymentPublicId
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return array();
		}

		$fee = max( 0, $feeMinor );
		if ( $fee > (int) $row['gross_minor'] ) {
			throw new RuntimeException( 'The fee cannot be larger than the payment.' );
		}

		$result = $wpdb->update(
			$table,
			array(
				'fee_minor'  => $fee,
				'net_minor'  => (int) $row['gross_minor'] - $fee,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'         => (int) $row['id'],
				'company_id' => 1,
			),
			array( '%d', '%d', '%s' ),
			array( '%d', '%d' )
		);
		if ( false === $result ) {
			throw new RuntimeException( 'The fee could not be saved.' );
		}

		return array(
			'public_id'      => (string) $row['public_id'],
			'invoice_id'     => (int) $row['invoice_id'],
			'gross_minor'    => (int) $row['gross_minor'],
			'fee_minor'      => $fee,
			'previous_minor' => $row['fee_minor'] === null ? null : (int) $row['fee_minor'],
		);
	}

	public function forInvoice( int $invoiceId ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT public_id,method,source,gross_minor,fee_minor,currency,paid_at FROM %i WHERE company_id=1 AND invoice_id=%d ORDER BY paid_at ASC, id ASC', $wpdb->prefix . 'nimble_ltc_payments', $invoiceId ),
			ARRAY_A
		);
		return array_map(
			static fn ( array $r ): array => array(
				'public_id'   => (string) $r['public_id'],
				'method'      => (string) $r['method'],
				'source'      => (string) $r['source'],
				'gross_minor' => (int) $r['gross_minor'],
				'fee_minor'   => $r['fee_minor'] === null ? null : (int) $r['fee_minor'],
				'currency'    => (string) $r['currency'],
				'paid_at'     => (string) $r['paid_at'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/** @param mixed $value */
	private function dateTime( mixed $value ): string {
		$raw = trim( (string) $value );
		if ( preg_match( '/^\\d{4}-\\d{2}-\\d{2}$/', $raw ) === 1 ) { return $raw . ' 12:00:00'; }
		if ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $raw ) === 1 ) { return $raw; }
		if ( $raw !== '' ) {
			$ts = strtotime( $raw );
			if ( $ts !== false ) { return gmdate( 'Y-m-d H:i:s', $ts ); }
		}
		return current_time( 'mysql', true );
	}
}
