<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;

final class EventRepository {

	public function __construct( private readonly Crypto $crypto ) {
	}

	/** @param array<string,mixed> $payload */
	public function add( string $entityType, int $entityId, string $eventType, array $payload, int $actorUserId ): void {
		global $wpdb;
		$ok = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_events',
			array(
				'public_id'      => wp_generate_uuid4(),
				'company_id'     => 1,
				'entity_type'    => sanitize_key( $entityType ),
				'entity_id'      => $entityId,
				'event_type'     => sanitize_key( $eventType ),
				'payload_cipher' => $payload === array() ? null : $this->crypto->encryptArray( $payload ),
				'actor_user_id'  => $actorUserId,
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%s' )
		);

		if ( $ok === false ) {
			throw new RuntimeException( 'The activity could not be saved.' );
		}
	}

	/**
	 * Finds the action_type of the most recent 'lead_action_added' event
	 * for this entity whose scheduled_at matches the given value
	 * (typically the entity's current next_action_at). Falls back to the
	 * single most recent lead_action_added event's type if no exact match
	 * is found, so a useful label still shows even when next_action_at
	 * was set through some other path than the normal "add action" flow.
	 */
	public function latestActionType( string $entityType, int $entityId, ?string $scheduledAt ): ?string {
		if ( $scheduledAt === null ) {
			return null;
		}
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT payload_cipher FROM {$wpdb->prefix}nimble_ltc_events WHERE entity_type = %s AND entity_id = %d AND event_type = 'lead_action_added' ORDER BY created_at DESC, id DESC LIMIT 10",
				sanitize_key( $entityType ),
				$entityId
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return null;
		}

		$fallback = null;
		foreach ( $rows as $row ) {
			$payload = $this->crypto->decryptArray( (string) ( $row['payload_cipher'] ?? '' ) );
			$type    = isset( $payload['action_type'] ) ? sanitize_key( (string) $payload['action_type'] ) : null;
			if ( $fallback === null ) {
				$fallback = $type;
			}
			if ( isset( $payload['scheduled_at'] ) && (string) $payload['scheduled_at'] === $scheduledAt ) {
				return $type;
			}
		}

		return $fallback;
	}

	/** @return list<array<string,mixed>> */
	public function timelineForContact( int $contactId ): array {
		return $this->timelineForContacts( array( $contactId ) );
	}

	/**
	 * @param list<int> $contactIds
	 * @return list<array<string,mixed>>
	 */
	public function timelineForContacts( array $contactIds ): array {
		global $wpdb;
		$contactIds = array_values( array_unique( array_filter( array_map( 'intval', $contactIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $contactIds === array() ) {
			return array();
		}

		$eventsTable = $wpdb->prefix . 'nimble_ltc_events';
		$leadsTable  = $wpdb->prefix . 'nimble_ltc_leads';
		$placeholders = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );
		$sql = 'SELECT e.public_id,e.event_type,e.entity_type,e.entity_id,e.payload_cipher,e.actor_user_id,e.created_at,
			l.public_id AS lead_public_id,l.details_cipher AS lead_details_cipher
			FROM %i e
			LEFT JOIN %i l ON e.entity_type = \'lead\' AND l.id = e.entity_id AND l.company_id = e.company_id
			WHERE e.company_id = 1
			AND ((e.entity_type = \'contact\' AND e.entity_id IN (' . $placeholders . '))
			 OR (e.entity_type = \'lead\' AND l.contact_id IN (' . $placeholders . ')))
			ORDER BY e.created_at DESC,e.id DESC';
		$args = array_merge( array( $eventsTable, $leadsTable ), $contactIds, $contactIds );
		// The IN placeholders are generated from integer contact IDs only.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$payload = $this->crypto->decryptArray( $row['payload_cipher'] ?? null );
			$actor   = get_user_by( 'id', (int) ( $row['actor_user_id'] ?? 0 ) );
			$item    = array(
				'public_id'   => (string) $row['public_id'],
				'event_type'  => (string) $row['event_type'],
				'entity_type' => (string) $row['entity_type'],
				'payload'     => $payload,
				'actor_name'  => $actor ? (string) ( $actor->display_name ?: $actor->user_login ) : 'System',
				'created_at'  => (string) $row['created_at'],
			);
			if ( (string) $row['entity_type'] === 'lead' ) {
				$leadDetails = $this->crypto->decryptArray( (string) ( $row['lead_details_cipher'] ?? '' ) );
				$item['lead_public_id'] = (string) ( $row['lead_public_id'] ?? '' );
				$item['lead_subject']   = (string) ( $leadDetails['subject'] ?? '' );
			}
			$items[] = $item;
		}
		return $items;
	}

	/** @return list<array<string,mixed>> */
	public function timeline( string $entityType, int $entityId ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT public_id,event_type,payload_cipher,actor_user_id,created_at FROM {$wpdb->prefix}nimble_ltc_events WHERE entity_type = %s AND entity_id = %d ORDER BY created_at DESC, id DESC",
				sanitize_key( $entityType ),
				$entityId
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			$row['payload'] = $this->crypto->decryptArray( $row['payload_cipher'] ?? null );
			unset( $row['payload_cipher'] );
			$actor             = get_user_by( 'id', (int) ( $row['actor_user_id'] ?? 0 ) );
			$row['actor_name'] = $actor ? (string) ( $actor->display_name ?: $actor->user_login ) : 'System';
			unset( $row['actor_user_id'] );
		}
		unset( $row );

		return $rows;
	}
}
