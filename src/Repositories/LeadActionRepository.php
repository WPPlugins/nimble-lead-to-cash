<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lead actions are transactional plugin-owned records.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant as the line above: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, and every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in one place.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\DateTimeNormalizer;
use RuntimeException;

final class LeadActionRepository {

	public const TYPES = array( 'meeting', 'inspection', 'phone', 'email', 'followup', 'other' );

	private const STATUS_BY_TYPE = array(
		'meeting'    => 'meeting',
		'inspection' => 'inspection_scheduled',
		'phone'      => 'phone',
		'email'      => 'email',
		'followup'   => 'followup',
		'other'      => 'other_action',
	);

	public function __construct(
		private readonly Crypto $crypto,
		private readonly EventRepository $events
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForLead( int $leadId ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_lead_actions
				 WHERE company_id = 1 AND lead_id = %d
				 ORDER BY created_at DESC, id DESC",
				$leadId
			),
			ARRAY_A
		);
		return array_map( fn ( array $row ): array => $this->hydrate( $row ), is_array( $rows ) ? $rows : array() );
	}

	/** @return list<array<string,mixed>> */
	public function listForContact( int $contactId ): array {
		return $this->listForContacts( array( $contactId ) );
	}

	/**
	 * @param list<int> $contactIds
	 * @return list<array<string,mixed>>
	 */
	public function listForContacts( array $contactIds ): array {
		global $wpdb;
		$contactIds = array_values( array_unique( array_filter( array_map( 'intval', $contactIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $contactIds === array() ) {
			return array();
		}

		$actionsTable = $wpdb->prefix . 'nimble_ltc_lead_actions';
		$leadsTable   = $wpdb->prefix . 'nimble_ltc_leads';
		$placeholders = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
		$sql = 'SELECT a.*,l.public_id AS lead_public_id,l.details_cipher AS lead_details_cipher
			FROM %i a
			INNER JOIN %i l ON l.id = a.lead_id AND l.company_id = a.company_id
			WHERE a.company_id = 1 AND l.contact_id IN (' . $placeholders . ')
			ORDER BY a.created_at DESC,a.id DESC';
		// The IN placeholders are generated from integer contact IDs only.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, ...array_merge( array( $actionsTable, $leadsTable ), $contactIds ) ),
			ARRAY_A
		);

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item        = $this->hydrate( $row );
			$leadDetails = $this->crypto->decryptArray( (string) ( $row['lead_details_cipher'] ?? '' ) );
			$item['lead_public_id'] = (string) ( $row['lead_public_id'] ?? '' );
			$item['lead_subject']   = (string) ( $leadDetails['subject'] ?? '' );
			$items[] = $item;
		}
		return $items;
	}

	/** @return array<string,mixed> */
	public function nextPendingForLead( int $leadId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_lead_actions
				 WHERE company_id = 1 AND lead_id = %d AND completed_at IS NULL AND scheduled_at IS NOT NULL
				 ORDER BY scheduled_at ASC, id ASC LIMIT 1",
				$leadId
			),
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	/**
	 * @param array<string,mixed> $input
	 * @param bool $deriveStatus Whether the action may move the enquiry's status.
	 *                           An automatic intake passes false: scheduling the
	 *                           call-back is the intake's own doing, not a step
	 *                           anybody has taken, and the enquiry must stay new
	 *                           until a person has actually touched it.
	 * @return array<string,mixed>
	 */
	public function create( int $leadId, array $input, int $userId, bool $deriveStatus = true ): array {
		global $wpdb;
		$this->assertLeadExists( $leadId );
		$data     = $this->sanitize( $input, true );
		$now      = current_time( 'mysql', true );
		$publicId = wp_generate_uuid4();
		/*
		 * En handling kan vaere sket allerede. Et modtaget opkald planlaegges
		 * ikke - det registreres - og saa er den udfoert i samme oejeblik, den
		 * gemmes. Tidspunktet for udfoerelsen er det tidspunkt, handlingen
		 * fandt sted, ikke det sekund nogen fik den skrevet ind.
		 */
		$udfoert     = ! empty( $input['completed'] );
		$completedAt = $udfoert ? ( $data['scheduled_at'] ?: $now ) : null;
		$completedBy = $udfoert ? $userId : null;
		$ok          = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_lead_actions',
			array(
				'public_id'      => $publicId,
				'company_id'     => 1,
				'lead_id'        => $leadId,
				'action_type'    => $data['action_type'],
				'details_cipher' => $this->crypto->encryptArray( array( 'custom_title' => $data['custom_title'], 'note' => $data['note'] ) ),
				'scheduled_at'   => $data['scheduled_at'],
				'completed_at'   => $completedAt,
				'completed_by'   => $completedBy,
				'created_by'     => $userId,
				'updated_by'     => $userId,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The action could not be created.' );
		}
		$action = $this->getForLead( $leadId, $publicId );
		$this->events->add(
			'lead',
			$leadId,
			// To forskellige ting, og de skal ikke staa ens i historikken:
			// noget er planlagt, eller noget er sket.
			$udfoert ? 'lead_action_logged' : 'lead_action_created',
			array(
				'action_id'    => $publicId,
				'action_type'  => $data['action_type'],
				'title'        => (string) ( $action['title'] ?? '' ),
				'scheduled_at' => $data['scheduled_at'],
				'completed_at' => (string) $completedAt,
				'note'         => $data['note'],
			),
			$userId
		);
		$this->syncLeadDerivedState( $leadId, $userId, $deriveStatus );
		return $this->getForLead( $leadId, $publicId );
	}

	/** @param list<array<string,mixed>> $actions */
	public function validateInitial( array $actions ): void {
		foreach ( array_slice( $actions, 0, 25 ) as $action ) {
			if ( is_array( $action ) ) {
				$this->sanitize( $action, true );
			}
		}
	}

	/** @param list<array<string,mixed>> $actions */
	public function createInitial( int $leadId, array $actions, int $userId, bool $deriveStatus = true ): void {
		foreach ( array_slice( $actions, 0, 25 ) as $action ) {
			if ( is_array( $action ) ) {
				$this->create( $leadId, $action, $userId, $deriveStatus );
			}
		}
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function update( int $leadId, string $publicId, array $changes, int $userId ): array {
		global $wpdb;
		$existing = $this->getForLead( $leadId, $publicId );
		if ( $existing === array() ) {
			return array();
		}
		// Postponing moves the action to a day counted from today, at the time of
		// day it already had. The existing value is stored in UTC.
		if ( array_key_exists( 'postpone_days', $changes ) ) {
			$days = max( 1, min( 365, (int) $changes['postpone_days'] ) );
			$old  = DateTimeNormalizer::utcSqlToLocal( (string) ( $existing['scheduled_at'] ?: current_time( 'mysql', true ) ) );
			$new  = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '+' . $days . ' days' )->setTime( (int) $old->format( 'H' ), (int) $old->format( 'i' ) );
			$changes['scheduled_at'] = $new->format( 'Y-m-d H:i' );
			unset( $changes['postpone_days'] );
			$postponed = $days;
		}
		$merged = array_merge( $existing, $changes );
		/*
		 * The stored date is UTC and the input format is local time. Merging the
		 * stored value into the input and converting it again moved an action back
		 * by the UTC offset every time it was completed or reopened. Only a date
		 * the caller actually sent is converted.
		 */
		if ( ! array_key_exists( 'scheduled_at', $changes ) ) {
			$merged['scheduled_at'] = '';
		}
		$data = $this->sanitize( $merged, false );
		if ( ! array_key_exists( 'scheduled_at', $changes ) ) {
			$data['scheduled_at'] = (string) ( $existing['scheduled_at'] ?? '' );
		} elseif ( '' === $data['scheduled_at'] ) {
			throw new RuntimeException( 'Date and time are required for an action.' );
		}
		$completedAt = $existing['completed_at'] ?: null;
		$completedBy = $existing['completed_by'] ?: null;
		$eventType   = isset( $postponed ) ? 'lead_action_postponed' : 'lead_action_updated';
		if ( array_key_exists( 'completed', $changes ) ) {
			$complete    = (bool) $changes['completed'];
			$completedAt = $complete ? current_time( 'mysql', true ) : null;
			$completedBy = $complete ? $userId : null;
			$eventType   = $complete ? 'lead_action_completed' : 'lead_action_reopened';
		}
		$result = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_lead_actions',
			array(
				'action_type'    => $data['action_type'],
				'details_cipher' => $this->crypto->encryptArray( array( 'custom_title' => $data['custom_title'], 'note' => $data['note'] ) ),
				'scheduled_at'   => $data['scheduled_at'],
				'completed_at'   => $completedAt,
				'completed_by'   => $completedBy,
				'updated_by'     => $userId,
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( 'company_id' => 1, 'lead_id' => $leadId, 'public_id' => $publicId ),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s' ),
			array( '%d', '%d', '%s' )
		);
		if ( $result === false ) {
			throw new RuntimeException( 'The action could not be updated.' );
		}
		$action = $this->getForLead( $leadId, $publicId );
		$this->events->add(
			'lead',
			$leadId,
			$eventType,
			array(
				'action_id'    => $publicId,
				'action_type'  => (string) ( $action['action_type'] ?? $data['action_type'] ),
				'title'        => (string) ( $action['title'] ?? $existing['title'] ?? '' ),
				'scheduled_at' => (string) ( $action['scheduled_at'] ?? $data['scheduled_at'] ),
				'note'         => (string) ( $action['note'] ?? $data['note'] ),
			),
			$userId
		);
		$this->syncLeadDerivedState( $leadId, $userId );
		return $this->getForLead( $leadId, $publicId );
	}

	public function delete( int $leadId, string $publicId, int $userId ): bool {
		global $wpdb;
		$existing = $this->getForLead( $leadId, $publicId );
		if ( $existing === array() ) {
			return false;
		}
		$deleted = $wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_lead_actions',
			array( 'company_id' => 1, 'lead_id' => $leadId, 'public_id' => $publicId ),
			array( '%d', '%d', '%s' )
		);
		if ( $deleted === false ) {
			throw new RuntimeException( 'The action could not be deleted.' );
		}
		$this->events->add(
			'lead',
			$leadId,
			'lead_action_deleted',
			array(
				'action_id'    => $publicId,
				'action_type'  => (string) ( $existing['action_type'] ?? '' ),
				'title'        => (string) ( $existing['title'] ?? '' ),
				'scheduled_at' => (string) ( $existing['scheduled_at'] ?? '' ),
			),
			$userId
		);
		$this->syncLeadDerivedState( $leadId, $userId );
		return $deleted > 0;
	}

	/** @return array<string,mixed> */
	/**
	 * Actions whose time has passed without anyone saying what happened, on
	 * active enquiries the user is responsible for. An enquiry with no
	 * responsible users at all falls back to its assigned user.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function overdueForUser( int $userId ): array {
		global $wpdb;
		if ( $userId < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.*, l.public_id AS lead_public_id, l.details_cipher AS lead_details_cipher, c.pii_cipher AS contact_pii_cipher
				 FROM %i a
				 INNER JOIN %i l ON l.id = a.lead_id AND l.company_id = a.company_id
				 INNER JOIN %i c ON c.id = l.contact_id AND c.company_id = l.company_id
				 WHERE a.company_id = 1 AND a.completed_at IS NULL AND a.scheduled_at IS NOT NULL AND a.scheduled_at < %s
				   AND l.archived_at IS NULL AND l.status NOT IN (\'won\',\'lost\')
				   AND ( EXISTS ( SELECT 1 FROM %i r WHERE r.company_id = 1 AND r.entity_type = \'lead\' AND r.entity_id = l.id AND r.user_id = %d )
				      OR ( l.assigned_user_id = %d AND NOT EXISTS ( SELECT 1 FROM %i r2 WHERE r2.company_id = 1 AND r2.entity_type = \'lead\' AND r2.entity_id = l.id ) ) )' . AccessScope::clauseFor( 'leads', 'l' ) . '
				 ORDER BY a.scheduled_at ASC, a.id ASC
				 LIMIT 100',
				$wpdb->prefix . 'nimble_ltc_lead_actions',
				$wpdb->prefix . 'nimble_ltc_leads',
				$wpdb->prefix . 'nimble_ltc_contacts',
				current_time( 'mysql', true ),
				$wpdb->prefix . 'nimble_ltc_responsibilities',
				$userId,
				$userId,
				$wpdb->prefix . 'nimble_ltc_responsibilities'
			),
			ARRAY_A
		);
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$item                   = $this->hydrate( $row );
			$lead                   = $this->crypto->decryptArray( (string) ( $row['lead_details_cipher'] ?? '' ) );
			$item['lead_public_id'] = (string) ( $row['lead_public_id'] ?? '' );
			$item['lead_subject']   = (string) ( $lead['subject'] ?? '' );
			$item['customer_name']  = ContactPii::displayName( ContactPii::normalize( $this->crypto->decryptArray( (string) ( $row['contact_pii_cipher'] ?? '' ) ) ) );
			$items[]                = $item;
		}
		return $items;
	}

	public function getForLead( int $leadId, string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_lead_actions WHERE company_id = 1 AND lead_id = %d AND public_id = %s LIMIT 1",
				$leadId,
				$publicId
			),
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	/** @param array<string,mixed> $input @return array{action_type:string,custom_title:string,note:string,scheduled_at:string} */
	private function sanitize( array $input, bool $requireDate ): array {
		$type = sanitize_key( (string) ( $input['action_type'] ?? 'followup' ) );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$type = 'other';
		}
		$rawDate = trim( (string) ( $input['scheduled_at'] ?? '' ) );
		if ( $requireDate && $rawDate === '' ) {
			throw new RuntimeException( 'Date and time are required for an action.' );
		}
		$scheduledAt = $rawDate === '' ? '' : DateTimeNormalizer::localInputToUtcSql( $rawDate, 'The action date is invalid.' );
		return array(
			'action_type'  => $type,
			'custom_title' => sanitize_text_field( (string) ( $input['custom_title'] ?? '' ) ),
			'note'         => sanitize_textarea_field( (string) ( $input['note'] ?? '' ) ),
			'scheduled_at' => $scheduledAt,
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		$details = $this->crypto->decryptArray( (string) ( $row['details_cipher'] ?? '' ) );
		$type    = sanitize_key( (string) ( $row['action_type'] ?? 'followup' ) );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			$type = 'other';
		}
		$completedByName = '';
		if ( ! empty( $row['completed_by'] ) ) {
			$user = get_user_by( 'id', (int) $row['completed_by'] );
			$completedByName = $user ? (string) ( $user->display_name ?: $user->user_login ) : '';
		}
		return array(
			'public_id'         => (string) $row['public_id'],
			'action_type'       => $type,
			'custom_title'      => (string) ( $details['custom_title'] ?? '' ),
			'title'             => $this->title( $type, (string) ( $details['custom_title'] ?? '' ) ),
			'note'              => (string) ( $details['note'] ?? '' ),
			'scheduled_at'      => $row['scheduled_at'] ?: null,
			'completed'         => ! empty( $row['completed_at'] ),
			'completed_at'      => $row['completed_at'] ?: null,
			'completed_by'      => $row['completed_by'] ? (int) $row['completed_by'] : null,
			'completed_by_name' => $completedByName,
			'created_at'        => (string) $row['created_at'],
			'updated_at'        => (string) $row['updated_at'],
		);
	}

	/**
	 * The newest CREATED action owns the enquiry's operational status.
	 * Won/Lost are handled by LeadRepository as terminal states.
	 */
	public function derivedStatusForLead( int $leadId ): ?string {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				' SELECT action_type FROM %i WHERE company_id = 1 AND lead_id = %d ORDER BY created_at DESC, id DESC LIMIT 1 ',
				$wpdb->prefix . 'nimble_ltc_lead_actions',
				$leadId
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$type = sanitize_key( (string) ( $row['action_type'] ?? '' ) );
		return self::STATUS_BY_TYPE[ $type ] ?? null;
	}

	private function syncLeadDerivedState( int $leadId, int $userId, bool $deriveStatus = true ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_lead_actions';
		$next  = $wpdb->get_var(
			$wpdb->prepare(
				' SELECT MIN(scheduled_at) FROM %i WHERE company_id = 1 AND lead_id = %d AND completed_at IS NULL AND scheduled_at IS NOT NULL ',
				$table,
				$leadId
			)
		);
		$derivedStatus = $this->derivedStatusForLead( $leadId );
		$lead = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status FROM %i WHERE company_id = 1 AND id = %d LIMIT 1', $wpdb->prefix . 'nimble_ltc_leads', $leadId ),
			ARRAY_A
		);
		if ( ! is_array( $lead ) ) {
			return;
		}
		$oldStatus = (string) ( $lead['status'] ?? 'new' );
		$newStatus = $oldStatus;
		if ( ! $deriveStatus ) {
			// The next-action date is still recorded; only the status is left
			// alone. Everything below reads $derivedStatus, so emptying it here
			// keeps the one rule in one place.
			$derivedStatus = null;
		}
		// 'quote_sent' is a milestone the quote itself sets; a later action
		// records activity but does not un-send the quote.
		if ( ! in_array( $oldStatus, array_merge( LeadRepository::CLOSED_STATUSES, array( 'quote_sent' ) ), true ) && $derivedStatus !== null ) {
			$newStatus = $derivedStatus;
		}
		$update = array(
			'next_action_at' => $next ?: null,
			'updated_at'     => current_time( 'mysql', true ),
		);
		$formats = array( '%s', '%s' );
		if ( $newStatus !== $oldStatus ) {
			$update['status'] = $newStatus;
			$formats[]        = '%s';
		}
		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_leads',
			$update,
			array( 'company_id' => 1, 'id' => $leadId ),
			$formats,
			array( '%d', '%d' )
		);
		if ( $newStatus !== $oldStatus ) {
			$this->events->add(
				'lead',
				$leadId,
				'status_changed',
				array( 'from' => $oldStatus, 'to' => $newStatus, 'reason' => 'latest_action' ),
				$userId
			);
			// Derived from the newest action rather than chosen by anyone. It can
			// never produce quote_sent, which is frozen above, but a listener on
			// other statuses must still hear it.
			do_action( 'nimble_ltc_lead_status_changed', $leadId, $oldStatus, $newStatus, $userId );
		}
	}

	private function assertLeadExists( int $leadId ): void {
		global $wpdb;
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = 1 AND id = %d', $wpdb->prefix . 'nimble_ltc_leads', $leadId )
		);
		if ( $exists !== 1 ) {
			throw new RuntimeException( 'The enquiry was not found.' );
		}
	}

	private function title( string $type, string $customTitle ): string {
		if ( $type === 'other' && trim( $customTitle ) !== '' ) {
			return trim( $customTitle );
		}
		return array(
			'meeting'    => 'Meeting',
			'inspection' => 'Inspection',
			'phone'      => 'Phone',
			'email'      => 'Email',
			'followup'   => 'Follow-up',
			'other'      => 'Other',
		)[ $type ] ?? 'Action';
	}
}
