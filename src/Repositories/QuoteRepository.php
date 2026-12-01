<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;

final class QuoteRepository {

	public function __construct(
		private readonly Crypto $crypto,
		private readonly EventRepository $events,
		private readonly CompanySettings $settings
	) {}

	/** @return list<array<string,mixed>> */
	public function list(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT q.*,c.public_id AS contact_public_id,l.public_id AS lead_public_id
             FROM {$wpdb->prefix}nimble_ltc_quotes q
             INNER JOIN {$wpdb->prefix}nimble_ltc_contacts c ON c.id=q.contact_id AND c.company_id=q.company_id
             LEFT JOIN {$wpdb->prefix}nimble_ltc_leads l ON l.id=q.lead_id AND l.company_id=q.company_id
             WHERE q.company_id=1" . AccessScope::clauseFor( 'quotes', 'q' ) . " ORDER BY q.created_at DESC,q.id DESC",
			ARRAY_A
		);
		return array_values( array_map( fn( array $row ): array => $this->hydrate( $row, false ), is_array( $rows ) ? $rows : array() ) );
	}

	/** @return array<string,mixed> */
	public function getByPublicId( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_quotes WHERE public_id=%s AND company_id=1" . AccessScope::clauseFor( 'quotes' ) . " LIMIT 1", $publicId ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row, true ) : array();
	}

	public function internalId( string $publicId ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}nimble_ltc_quotes WHERE public_id=%s AND company_id=1" . AccessScope::clauseFor( 'quotes' ), $publicId ) );
	}

	/** @return array<string,mixed> */
	public function create( array $input, int $userId ): array {
		global $wpdb;
		$contactId = $this->resolveContact( (string) ( $input['customer_id'] ?? '' ) );
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The customer was not found.' );
		}
		$leadId   = $this->resolveLead( (string) ( $input['lead_id'] ?? '' ), $contactId );
		$customer = $this->customer( $contactId );
		$snapshot = $this->sanitizeSnapshot( array_merge( array( 'customer' => $customer ), $input ) );
		$totals   = $this->totals( $snapshot['lines'] );
		$now      = current_time( 'mysql', true );
		$ok       = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_quotes',
			array(
				'public_id'       => wp_generate_uuid4(),
				'company_id'      => 1,
				'lead_id'         => $leadId ?: null,
				'contact_id'      => $contactId,
				'status'          => 'draft',
				'currency'        => $this->currency(),
				'subtotal_minor'  => $totals['subtotal'],
				'vat_minor'       => $totals['vat'],
				'total_minor'     => $totals['total'],
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'valid_until'     => $snapshot['valid_until'] ?: null,
				'created_by'      => max( 0, $userId ),
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s' )
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The quote draft could not be created.' );
		}
		$id = (int) $wpdb->insert_id;
		$this->events->add( 'quote', $id, 'quote.created', array( 'status' => 'draft' ), $userId );
		$this->advanceLeadStatus( (int) $leadId, 'quote_drafting', $userId );
		return $this->getByInternalalId( $id );
	}

	/** @return array<string,mixed> */
	public function update( string $publicId, array $input, int $userId ): array {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() ) {
			return array();
		}
		if ( $row['status'] !== 'draft' ) {
			throw new RuntimeException( 'Only quote drafts can be edited.' );
		}
		$contactId = array_key_exists( 'customer_id', $input )
			? $this->resolveContact( (string) $input['customer_id'] )
			: (int) $row['contact_id'];
		if ( $contactId < 1 ) {
			throw new RuntimeException( 'The customer was not found.' );
		}
		$leadId = array_key_exists( 'lead_id', $input )
			? $this->resolveLead( (string) $input['lead_id'], $contactId )
			: ( $contactId === (int) $row['contact_id'] ? ( (int) ( $row['lead_id'] ?? 0 ) ?: 0 ) : 0 );
		$old      = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		$snapshot = $this->sanitizeSnapshot( array_merge( $old, $input, array( 'customer' => $this->customer( $contactId ) ) ) );
		$totals   = $this->totals( $snapshot['lines'] );
		$updated = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_quotes',
			array(
				'contact_id'      => $contactId,
				'lead_id'         => $leadId ?: null,
				'subtotal_minor'  => $totals['subtotal'],
				'vat_minor'       => $totals['vat'],
				'total_minor'     => $totals['total'],
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'valid_until'     => $snapshot['valid_until'] ?: null,
				'updated_at'      => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] ),
			array( '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( $updated === false ) {
			throw new RuntimeException( 'The quote draft could not be updated.' );
		}
		$this->events->add( 'quote', (int) $row['id'], 'quote.updated', array(), $userId );
		return $this->getByInternalalId( (int) $row['id'] );
	}

	/** @return array<string,mixed> */
	/**
	 * Advances the enquiry a quote belongs to.
	 *
	 * Creating a quote means the enquiry is being quoted; sending it means the
	 * quote is out. Kept here rather than in the browser so it also holds for
	 * quotes made from the customer record or by an integration.
	 *
	 * Only ever moves forward, and never past a decision: an enquiry already
	 * won or lost keeps its status, and a second draft does not undo
	 * "quote sent".
	 */
	private function advanceLeadStatus( int $leadId, string $target, int $userId ): void {
		if ( $leadId < 1 ) {
			return;
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'nimble_ltc_leads';
		$current = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT status FROM %i WHERE id = %d AND company_id = 1' . AccessScope::clauseFor( 'leads' ) . ' LIMIT 1', $table, $leadId )
		);
		if ( $current === '' || $current === $target || in_array( $current, array( 'won', 'lost' ), true ) ) {
			return;
		}
		if ( $target === 'quote_drafting' && $current === 'quote_sent' ) {
			return;
		}

		$updated = $wpdb->update(
			$table,
			array(
				'status'     => $target,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'         => $leadId,
				'company_id' => 1,
			),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);

		if ( $updated ) {
			$this->events->add(
				'lead',
				$leadId,
				'status_changed',
				array(
					'from' => $current,
					'to'   => $target,
				),
				$userId
			);
			// The same signal as a hand-set status: a listener must not have to
			// know whether a person or the quote flow moved the enquiry.
			do_action( 'nimble_ltc_lead_status_changed', $leadId, $current, $target, $userId );
		}
	}

	public function transition( string $publicId, string $target, int $userId ): array {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() ) {
			return array();
		}
		$target = array( 'accepted' => 'won', 'rejected' => 'lost' )[ $target ] ?? $target;
		$current = array( 'accepted' => 'won', 'rejected' => 'lost' )[ (string) $row['status'] ] ?? (string) $row['status'];
		/*
		 * Annulleret: sendt, men det tæller ikke.
		 *
		 * Et tilbud sendt til den forkerte, med den forkerte pris, eller som
		 * prøve, er hverken vundet, tabt eller udløbet. Uden den mulighed
		 * tvinger systemet nogen til at kalde det noget, det ikke er - og så
		 * lyver tallene. Rækken bliver stående, for mailen gik ud af huset;
		 * den tælles bare ingen steder.
		 */
		$allowed = array(
			'draft' => array( 'sent' ),
			'sent'  => array( 'won', 'lost', 'expired', 'cancelled' ),
			// Også bagefter: at opdage fejlen dagen efter er det almindelige.
			'won'      => array( 'cancelled' ),
			'lost'     => array( 'cancelled' ),
			'expired'  => array( 'cancelled' ),
		);
		if ( ! isset( $allowed[ $current ] ) || ! in_array( $target, $allowed[ $current ], true ) ) {
			throw new RuntimeException( 'The quote status cannot be changed that way.' );
		}
		$field = array(
			'sent'    => 'sent_at',
			'won'     => 'accepted_at',
			'lost'    => 'rejected_at',
			'expired' => 'expired_at',
		)[ $target ] ?? '';
		$now    = current_time( 'mysql', true );
		$update = array(
			'status'     => $target,
			'updated_at' => $now,
		);
		$formats = array( '%s', '%s' );
		if ( $field !== '' ) {
			$update[ $field ] = $now;
			$formats[]        = '%s';
		}
		if ( $target === 'cancelled' ) {
			/*
			 * Tidspunktet står i øjebliksbilledet og ikke i en ny kolonne.
			 * Et felt mere i tabellen skal migreres hos alle, der har
			 * pluginnet, og det er en høj pris for en dato, kun denne ene
			 * status bruger.
			 */
			$snapshot                  = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
			$snapshot['cancelled_at']  = $now;
			$update['snapshot_cipher'] = $this->crypto->encryptArray( $snapshot );
			$formats[]                 = '%s';
		}
		if ( $target === 'sent' && $current === 'draft' ) {
			$snapshot = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
			$this->validateFinal( $snapshot, (int) $row['total_minor'] );
			$snapshot['issuer']       = $this->settings->invoiceSnapshot();
			$update['quote_number']   = trim( (string) ( $row['quote_number'] ?? '' ) ) !== '' ? (string) $row['quote_number'] : $this->nextNumber();
			$update['snapshot_cipher'] = $this->crypto->encryptArray( $snapshot );
			$formats[]                = '%s';
			$formats[]                = '%s';
		}
		/*
		 * The quote number comes from MAX(...)+1 and the column is unique, so
		 * two people sending a quote in the same second would both compute the
		 * same number and one write would fail. Retry with a freshly read
		 * number, the way invoice finalisation already does.
		 */
		$assigningNumber = array_key_exists( 'quote_number', $update )
			&& trim( (string) ( $row['quote_number'] ?? '' ) ) === '';
		$attempts        = $assigningNumber ? 4 : 1;
		$updated         = false;
		for ( $attempt = 0; $attempt < $attempts; ++$attempt ) {
			if ( $assigningNumber && $attempt > 0 ) {
				$update['quote_number'] = $this->nextNumber();
			}
			$updated = $wpdb->update(
				$wpdb->prefix . 'nimble_ltc_quotes',
				$update,
				array( 'id' => (int) $row['id'] ),
				$formats,
				array( '%d' )
			);
			if ( $updated !== false ) {
				break;
			}
		}
		if ( $updated === false ) {
			throw new RuntimeException( 'The quote status could not be updated.' );
		}
		if ( $target === 'sent' ) {
			$this->advanceLeadStatus( (int) ( $row['lead_id'] ?? 0 ), 'quote_sent', $userId );
		}
		if ( $target === 'won' ) {
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_contacts',
				array(
					'status'     => 'customer',
					'updated_at' => $now,
				),
				array( 'id' => (int) $row['contact_id'] ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}
		if ( (int) $row['lead_id'] > 0 && in_array( $target, array( 'won', 'lost' ), true ) ) {
			$leadId     = (int) $row['lead_id'];
			$leadBefore = (string) ( $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}nimble_ltc_leads WHERE id=%d", $leadId ) ) ?: '' );
			$leadUpdate = array(
				'status'     => $target,
				'updated_at' => $now,
			);
			$leadUpdate[ $target === 'won' ? 'won_at' : 'lost_at' ] = $now;
			$where = array( 'id' => $leadId );
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_leads',
				$leadUpdate,
				$where
			);
			if ( $leadBefore !== $target ) {
				/*
				 * Mirrors the status_changed event LeadRepository::update() logs
				 * for a direct status change - without this, a lead won or lost
				 * via quote acceptance/rejection (rather than via the enquiry
				 * dialog's own status field) never gets this event, leaving a
				 * gap in the resulting customer's activity timeline.
				 */
				$this->events->add(
					'lead',
					$leadId,
					'status_changed',
					array(
						'from' => $leadBefore,
						'to'   => $target,
					),
					$userId
				);
			}
		}
		$this->events->add( 'quote', (int) $row['id'], 'quote.' . $target, array(), $userId );
		return $this->getByInternalalId( (int) $row['id'] );
	}

	/** @return array<string,mixed> */
	public function duplicate( string $publicId, int $userId, bool $revision = false ): array {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() ) {
			return array();
		}
		$snapshot = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		unset( $snapshot['issuer'] );
		$now    = current_time( 'mysql', true );
		$parent = $revision ? ( (int) ( $row['parent_quote_id'] ?: $row['id'] ) ) : null;
		$rev    = $revision ? ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(revision_no),0)+1 FROM {$wpdb->prefix}nimble_ltc_quotes WHERE id=%d OR parent_quote_id=%d", $parent, $parent ) ) ) : 1;
		$wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_quotes',
			array(
				'public_id'       => wp_generate_uuid4(),
				'company_id'      => 1,
				'lead_id'         => $row['lead_id'] ?: null,
				'contact_id'      => (int) $row['contact_id'],
				'parent_quote_id' => $parent,
				'revision_no'     => $rev,
				'status'          => 'draft',
				'currency'        => $this->currency(),
				'subtotal_minor'  => (int) $row['subtotal_minor'],
				'vat_minor'       => (int) $row['vat_minor'],
				'total_minor'     => (int) $row['total_minor'],
				'snapshot_cipher' => $this->crypto->encryptArray( $snapshot ),
				'valid_until'     => $row['valid_until'],
				'created_by'      => $userId,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		if ( ! $wpdb->insert_id ) {
			throw new RuntimeException( 'The quote could not be duplicated.' );
		}
		$this->events->add( 'quote', (int) $wpdb->insert_id, $revision ? 'quote.revised' : 'quote.copied', array( 'source' => $publicId ), $userId );
		return $this->getByInternalalId( (int) $wpdb->insert_id );
	}

	public function lockForSending( string $publicId, int $userId ): array {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() ) {
			return array();
		}
		if ( ! in_array( $row['status'], array( 'draft', 'sent' ), true ) ) {
			throw new RuntimeException( 'The quote cannot be sent in this status.' );
		}
		$snap = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		if ( $row['status'] === 'draft' ) {
			$this->validateFinal( $snap, (int) $row['total_minor'] );
			$number         = $this->nextNumber();
			$snap['issuer'] = $this->settings->invoiceSnapshot();
			$now            = current_time( 'mysql', true );
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_quotes',
				array(
					'quote_number'    => $number,
					'snapshot_cipher' => $this->crypto->encryptArray( $snap ),
					'updated_at'      => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
		}
		return $this->getByInternalalId( (int) $row['id'] );
	}

	public function completeSend( string $publicId, int $userId ): array {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() ) {
			return array();
		}
		if ( $row['status'] === 'draft' ) {
			$now = current_time( 'mysql', true );
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_quotes',
				array(
					'status'     => 'sent',
					'sent_at'    => $now,
					'updated_at' => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
			$this->events->add( 'quote', (int) $row['id'], 'quote.sent', array( 'quote_number' => $row['quote_number'] ), $userId );
			$this->advanceLeadStatus( (int) ( $row['lead_id'] ?? 0 ), 'quote_sent', $userId );} else {
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_quotes',
				array(
					'sent_at'    => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $row['id'] )
			);}
			return $this->getByInternalalId( (int) $row['id'] );
	}

	public function rollbackFailedFirstSend( string $publicId ): void {
		global $wpdb;
		$row = $this->raw( $publicId );
		if ( $row === array() || $row['status'] !== 'draft' ) {
			return;
		}
		$snap = $this->crypto->decryptArray( (string) $row['snapshot_cipher'] );
		unset( $snap['issuer'] );
		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_quotes',
			array(
				'quote_number'    => null,
				'snapshot_cipher' => $this->crypto->encryptArray( $snap ),
				'updated_at'      => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);
	}

	public function recordSend( int $id, array $payload, int $userId ): void {
		$this->events->add( 'quote', $id, 'quote.email', $payload, $userId ); }

	/** @return array<string,mixed> */
	private function raw( string $publicId ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_quotes WHERE public_id=%s AND company_id=1" . AccessScope::clauseFor( 'quotes' ), $publicId ), ARRAY_A );
		return is_array( $r ) ? $r : array(); }
	private function getByInternalalId( int $id ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}nimble_ltc_quotes WHERE id=%d", $id ), ARRAY_A );
		return is_array( $r ) ? $this->hydrate( $r, true ) : array(); }
	private function resolveContact( string $id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}nimble_ltc_contacts WHERE public_id=%s AND company_id=1" . AccessScope::clauseFor( 'contacts' ), $id ) ); }
	private function resolveLead( string $id, int $contact ): int {
		if ( $id === '' ) {
			return 0;
		}
		global $wpdb;
		$leadId = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}nimble_ltc_leads WHERE public_id=%s AND contact_id=%d AND company_id=1" . AccessScope::clauseFor( 'leads' ), $id, $contact ) );
		if ( $leadId < 1 ) {
			throw new RuntimeException( 'The selected enquiry does not belong to this customer.' );
		}
		return $leadId; }
	private function customer( int $id ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT pii_cipher FROM {$wpdb->prefix}nimble_ltc_contacts WHERE id=%d", $id ), ARRAY_A );
		return is_array( $r ) ? $this->crypto->decryptArray( (string) $r['pii_cipher'] ) : array(); }

	private function sanitizeSnapshot( array $in ): array {
		$lines = is_array( $in['lines'] ?? null ) ? $in['lines'] : array();
		if ( count( $lines ) > 50 ) {
			throw new RuntimeException( 'A quote may have no more than 50 lines.' );
		}
		$clean = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			} $desc = sanitize_text_field( (string) ( $line['description'] ?? '' ) );
			if ( $desc === '' ) {
				continue;
			} $qty    = round( (float) ( $line['quantity'] ?? 1 ), 3 );
			$price    = (int) ( $line['unit_price_minor'] ?? 0 );
			$discount = max( 0, min( 100, (float) ( $line['discount_percent'] ?? 0 ) ) );
			$vat      = (int) ( $line['vat_rate'] ?? $this->defaultVatRate() );
			if ( $qty <= 0 || $price < 0 || ! in_array( $vat, $this->vatRates(), true ) ) {
				throw new RuntimeException( 'A quote line is invalid.' );
			} $clean[] = array(
				'description'      => $desc,
				'quantity'         => $qty,
				'unit'             => sanitize_text_field( (string) ( $line['unit'] ?? 'hours' ) ),
				'unit_price_minor' => $price,
				'discount_percent' => $discount,
				'vat_rate'         => $vat,
			); }
		return array(
			/*
			 * To slags tilbud.
			 *
			 * Som regel er tilbuddet det dokument, LTC tegner af linjerne
			 * nedenfor. Men nogle gange ligger det i filer, der allerede
			 * findes - en tegning, et overslag fra en leverandoer - og saa er
			 * linjer, adresser og betalingsbetingelser felter, ingen udfylder,
			 * og et dokument, der ville modsige vedhaeftningerne.
			 *
			 * Valget staar paa tilbuddet og ikke paa afsendelsen, fordi det er
			 * ved oprettelsen, det afgoer hvad der overhovedet skal udfyldes.
			 */
			'attachments_only' => ! empty( $in['attachments_only'] ),
			/*
			 * Den korte besked, filerne sendes med.
			 *
			 * Den hoerer til paa tilbuddet og ikke i Send-dialogen: det er ved
			 * oprettelsen, man ved hvad filerne er, og det er den samme
			 * saetning, der skal med, hvis tilbuddet sendes igen. Tom = husets
			 * almindelige tilbudsbesked bruges.
			 */
			'cover_message'   => sanitize_textarea_field( (string) ( $in['cover_message'] ?? '' ) ),
			'title'           => sanitize_text_field( (string) ( $in['title'] ?? '' ) ),
			'quote_date'      => $this->date( (string) ( $in['quote_date'] ?? gmdate( 'Y-m-d' ) ) ),
			'valid_until'     => $this->date( (string) ( $in['valid_until'] ?? '' ), true ),
			'introduction'    => sanitize_textarea_field( (string) ( $in['introduction'] ?? '' ) ),
			'history_text'    => sanitize_textarea_field( (string) ( $in['history_text'] ?? '' ) ),
			'architect'       => sanitize_text_field( (string) ( $in['architect'] ?? '' ) ),
			'contractor'      => sanitize_text_field( (string) ( $in['contractor'] ?? '' ) ),
			'phases'          => $this->sanitizePhases( $in['phases'] ?? array() ),
			'includes'        => $this->sanitizeIncludes( $in['includes'] ?? array() ),
			...$this->addresses( $in ),
			'payment_terms'   => sanitize_textarea_field( (string) ( $in['payment_terms'] ?? '' ) ),
			'terms'           => sanitize_textarea_field( (string) ( $in['terms'] ?? '' ) ),
			'responsible'     => sanitize_text_field( (string) ( $in['responsible'] ?? '' ) ),
			'customer'        => ContactPii::normalize( is_array( $in['customer'] ?? null ) ? $in['customer'] : array() ),
			'lines'           => $clean,
		);
	}

	/** @return list<array{title:string,description:string}> */
	/**
	 * The quote's own addresses, which may differ from the customer's.
	 *
	 * Both the composed and the split form are stored: the letter renderer
	 * prints the composed one, while accounting and the form fields use the
	 * parts. Whichever the caller supplies, the other is derived.
	 *
	 * @param array<string,mixed> $in
	 * @return array<string,string>
	 */
	private function addresses( array $in ): array {
		$customer = is_array( $in['customer'] ?? null ) ? $in['customer'] : array();
		$source   = array();
		foreach ( array( 'billing', 'work' ) as $prefix ) {
			$suffixes = array( '_address', '_street', '_postcode', '_city', '_country' );
			/*
			 * Fall back to the customer's address only when the quote states no
			 * address at all. Testing key by key would resurrect an address the
			 * user deliberately cleared, since a cleared field is sent as ''.
			 */
			$stated = false;
			foreach ( $suffixes as $suffix ) {
				if ( array_key_exists( $prefix . $suffix, $in ) ) {
					$stated = true;
					break;
				}
			}
			foreach ( $suffixes as $suffix ) {
				$key            = $prefix . $suffix;
				$source[ $key ] = $stated ? ( $in[ $key ] ?? '' ) : ( $customer[ $key ] ?? '' );
			}
		}

		$clean  = ContactPii::normalize( $source );
		$fields = array();
		foreach ( array( 'billing', 'work' ) as $prefix ) {
			foreach ( array( '_address', '_street', '_postcode', '_city', '_country' ) as $suffix ) {
				$fields[ $prefix . $suffix ] = $clean[ $prefix . $suffix ];
			}
		}

		return $fields;
	}

	private function sanitizePhases( mixed $phases ): array {
		$clean = array();
		foreach ( is_array( $phases ) ? $phases : array() as $phase ) {
			if ( ! is_array( $phase ) ) {
				continue;
			}
			$title = sanitize_text_field( (string) ( $phase['title'] ?? '' ) );
			if ( $title === '' ) {
				continue;
			}
			$clean[] = array(
				'title'       => $title,
				'description' => sanitize_textarea_field( (string) ( $phase['description'] ?? '' ) ),
			);
			if ( count( $clean ) >= 40 ) {
				break;
			}
		}
		return $clean;
	}

	/** @return list<array{label:string,included:bool}> */
	private function sanitizeIncludes( mixed $includes ): array {
		$clean = array();
		foreach ( is_array( $includes ) ? $includes : array() as $include ) {
			if ( ! is_array( $include ) ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $include['label'] ?? '' ) );
			if ( $label === '' ) {
				continue;
			}
			$clean[] = array(
				'label'    => $label,
				'included' => ! empty( $include['included'] ),
			);
			if ( count( $clean ) >= 60 ) {
				break;
			}
		}
		return $clean;
	}
	private function date( string $v, bool $blank = false ): string {
		$v = trim( $v );
		if ( $v === '' && $blank ) {
			return '';
		} $d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $v );
		if ( ! $d || $d->format( 'Y-m-d' ) !== $v ) {
			throw new RuntimeException( 'The date is invalid.' );
		} return $v; }
	private function totals( array &$lines ): array {
		$s = 0;
		$v = 0;
		foreach ( $lines as &$l ) {
			$gross                    = (int) round( $l['quantity'] * $l['unit_price_minor'] );
			$net                      = (int) round( $gross * ( 1 - $l['discount_percent'] / 100 ) );
			$vat                      = (int) round( $net * $l['vat_rate'] / 100 );
			$l['line_subtotal_minor'] = $net;
			$l['line_vat_minor']      = $vat;
			$l['line_total_minor']    = $net + $vat;
			$s                       += $net;
			$v                       += $vat;
		} return array(
			'subtotal' => $s,
			'vat'      => $v,
			'total'    => $s + $v,
		); }
	private function validateFinal( array $s, int $total ): void {
		if ( trim( (string) ( $s['title'] ?? '' ) ) === '' ) {
			throw new RuntimeException( 'The title is required.' );
		}
		/*
		 * Et tilbud, der ER de vedhæftede filer, har ingen linjer.
		 *
		 * Det er hele meningen med den slags: prisen står i tegningen eller i
		 * det brev, nogen allerede har skrevet, og linjerne blev aldrig
		 * udfyldt. Kravet om mindst én linje og en positiv total gjorde derfor
		 * den type tilbud umulig at sende overhovedet - fejlen kom først, når
		 * man trykkede send, og sagde noget andet end det, der var galt.
		 *
		 * At der skal være en fil med, bliver stadig krævet - af afsendelsen,
		 * som er det eneste sted, man kan vide det.
		 */
		if ( empty( $s['attachments_only'] ) && ( ( $s['lines'] ?? array() ) === array() || $total <= 0 ) ) {
			throw new RuntimeException( 'The quote must have at least one line and a positive total.' );
		} if ( trim( (string) ( $s['customer']['name'] ?? '' ) ) === '' ) {
			throw new RuntimeException( 'The customer name is required.' );
		} if ( $this->settings->missingForSending() !== array() ) {
			throw new RuntimeException( 'Company settings are not ready for delivery.' );
		} }
	private function nextNumber(): string {
		global $wpdb;
		$year   = gmdate( 'Y' );
		$prefix = (string) ( $this->settings->get()['quote_prefix'] ?? 'QUO' ) . '-' . $year . '-';
		$start  = strlen( $prefix ) + 1;
		$max    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(CAST(SUBSTRING(quote_number, %d) AS UNSIGNED)) FROM {$wpdb->prefix}nimble_ltc_quotes WHERE quote_number LIKE %s", $start, $wpdb->esc_like( $prefix ) . '%' ) );
		$n      = $max + 1;
		return $prefix . str_pad( (string) $n, 5, '0', STR_PAD_LEFT ); }
	private function currency(): string {
		$currency = strtoupper( (string) ( $this->settings->get()['currency'] ?? 'EUR' ) );
		return preg_match( '/^[A-Z]{3}$/', $currency ) === 1 ? $currency : 'EUR'; }
	/** @return list<int> */
	private function vatRates(): array {
		$rates = $this->settings->get()['vat_rates'] ?? array( 0 );
		return is_array( $rates ) ? array_map( 'intval', $rates ) : array( 0 ); }
	private function defaultVatRate(): int {
		return (int) ( $this->settings->get()['default_vat_rate'] ?? 0 ); }
	private function hydrate( array $r, bool $includeJobs = false ): array {
		$s          = $this->crypto->decryptArray( (string) $r['snapshot_cipher'] );
		$internalId = (int) ( $r['id'] ?? 0 );
		$contactId  = (int) ( $r['contact_id'] ?? 0 );
		$leadId     = (int) ( $r['lead_id'] ?? 0 );
		$customerId = array_key_exists( 'contact_public_id', $r )
			? (string) ( $r['contact_public_id'] ?? '' )
			: $this->publicId( 'contacts', $contactId );
		$leadPublic = array_key_exists( 'lead_public_id', $r )
			? (string) ( $r['lead_public_id'] ?? '' )
			: $this->publicId( 'leads', $leadId );
		$status     = array( 'accepted' => 'won', 'rejected' => 'lost' )[ (string) ( $r['status'] ?? '' ) ] ?? (string) ( $r['status'] ?? '' );
		$jobs       = $includeJobs ? $this->quoteJobs( $internalId ) : array();
		unset( $r['id'], $r['snapshot_cipher'], $r['contact_id'], $r['contact_public_id'], $r['lead_public_id'] );
		$r['status']      = $status;
		$r['lead_id']     = $leadPublic;
		$r['customer_id'] = $customerId;
		return array_merge(
			$r,
			$s,
			array(
				'status'         => $status,
				'lead_id'        => $leadPublic,
				'customer_id'    => $customerId,
				'subtotal_minor' => (int) $r['subtotal_minor'],
				'vat_minor'      => (int) $r['vat_minor'],
				'total_minor'    => (int) $r['total_minor'],
				'revision_no'    => (int) $r['revision_no'],
				'jobs'           => $jobs,
				'job_count'      => count( $jobs ),
			)
		); }

	/** @return list<array<string,mixed>> */
	private function quoteJobs( int $quoteId ): array {
		if ( $quoteId < 1 ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT j.public_id,j.job_number,j.status,j.due_at,j.completed_at,j.details_cipher,
				        (SELECT COUNT(*) FROM {$wpdb->prefix}nimble_ltc_invoices i WHERE i.company_id=j.company_id AND i.job_id=j.id) AS invoice_count
				 FROM {$wpdb->prefix}nimble_ltc_jobs j
				 WHERE j.company_id=1 AND j.quote_id=%d" . AccessScope::clauseFor( 'jobs', 'j' ) . "
				 ORDER BY j.created_at DESC,j.id DESC",
				$quoteId
			),
			ARRAY_A
		);
		return array_values(
			array_map(
				function ( array $row ): array {
					$details = $this->crypto->decryptArray( (string) $row['details_cipher'] );
					return array(
						'public_id'     => (string) $row['public_id'],
						'job_number'    => (string) ( $row['job_number'] ?: 'Job' ),
						'title'         => (string) ( $details['title'] ?? '' ),
						'status'        => (string) $row['status'],
						'due_at'        => $row['due_at'] ?: null,
						'completed_at'  => $row['completed_at'] ?: null,
						'invoice_count' => (int) ( $row['invoice_count'] ?? 0 ),
					);
				},
				is_array( $rows ) ? $rows : array()
			)
		);
	}
	private function publicId( string $table, int $id ): string {
		if ( $id < 1 || ! in_array( $table, array( 'contacts', 'leads' ), true ) ) {
			return '';
		}
		global $wpdb;
		$tableName = $wpdb->prefix . 'nimble_ltc_' . $table;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT public_id FROM %i WHERE id=%d AND company_id=1' . AccessScope::clauseFor( $table ) . ' LIMIT 1', $tableName, $id ) ); }
}
