<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Responsibilities are plugin-owned relational data and must be authoritative.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
use RuntimeException;
use WP_User;

final class ResponsibilityRepository {

	private const ENTITY_TYPES = array( 'lead', 'contact', 'job' );

	/** @var array<string,list<array{id:int,name:string}>> */
	private array $cache = array();

	/** @return list<array{id:int,name:string}> */
	public function availableUsers(): array {
		$users = get_users(
			array(
				'capability' => 'nimble_ltc_access',
				'fields'     => array( 'ID', 'display_name', 'user_login' ),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
			)
		);

		$out = array();
		foreach ( $users as $user ) {
			$record = get_user_by( 'id', (int) $user->ID );
			if ( ! $record instanceof WP_User || ! $this->isEligible( $record ) ) {
				continue;
			}
			$out[] = array(
				'id'   => (int) $record->ID,
				'name' => (string) ( $record->display_name ?: $record->user_login ),
			);
		}
		return $out;
	}

	public function defaultUserId( int $preferredUserId = 0 ): int {
		if ( $preferredUserId > 0 ) {
			$user = get_user_by( 'id', $preferredUserId );
			if ( $user instanceof WP_User && $this->isEligible( $user ) ) {
				return $preferredUserId;
			}
		}

		$settings = get_option( 'nimble_ltc_company_settings', array() );
		$default  = is_array( $settings ) ? (int) ( $settings['default_responsible_user_id'] ?? 0 ) : 0;
		if ( $default > 0 ) {
			$user = get_user_by( 'id', $default );
			if ( $user instanceof WP_User && $this->isEligible( $user ) ) {
				return $default;
			}
		}

		$managers = get_users(
			array(
				'capability' => 'nimble_ltc_manage',
				'fields'     => array( 'ID' ),
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'number'     => 20,
			)
		);
		foreach ( $managers as $candidate ) {
			$user = get_user_by( 'id', (int) $candidate->ID );
			if ( $user instanceof WP_User && $this->isEligible( $user ) ) {
				return (int) $user->ID;
			}
		}

		$available = $this->availableUsers();
		return (int) ( $available[0]['id'] ?? 0 );
	}

	/**
	 * @param mixed $raw
	 * @return list<int>
	 */
	public function normalizeUserIds( mixed $raw, int $preferredUserId = 0, bool $requireOne = true ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,;]+/', $raw ) ?: array();
		}
		if ( ! is_array( $raw ) ) {
			$raw = $raw === null ? array() : array( $raw );
		}

		$ids = array();
		foreach ( $raw as $value ) {
			$id = (int) $value;
			if ( $id < 1 || isset( $ids[ $id ] ) ) {
				continue;
			}
			$user = get_user_by( 'id', $id );
			if ( $user instanceof WP_User && $this->isEligible( $user ) ) {
				$ids[ $id ] = $id;
			}
		}

		if ( $ids === array() && $requireOne ) {
			$fallback = $this->defaultUserId( $preferredUserId );
			if ( $fallback > 0 ) {
				$ids[ $fallback ] = $fallback;
			}
		}

		if ( $ids === array() && $requireOne ) {
			throw new RuntimeException( 'At least one responsible user is required.' );
		}

		return array_values( $ids );
	}

	/**
	 * @param list<int> $userIds
	 */
	public function replace( string $entityType, int $entityId, array $userIds, ?int $primaryUserId = null ): void {
		global $wpdb;
		$this->assertEntity( $entityType, $entityId );

		$userIds = $this->normalizeUserIds( $userIds, $primaryUserId ?? 0, true );
		$primary = $primaryUserId !== null && in_array( $primaryUserId, $userIds, true )
			? $primaryUserId
			: (int) $userIds[0];

		$table = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$now   = current_time( 'mysql', true );

		/*
		 * Upsert the complete desired set before removing obsolete rows. This
		 * deliberately avoids a delete-first window where an entity could have
		 * no responsible users if a later insert fails.
		 */
		foreach ( $userIds as $userId ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					'INSERT INTO %i (company_id,entity_type,entity_id,user_id,is_primary,created_at)
					 VALUES (1,%s,%d,%d,%d,%s)
					 ON DUPLICATE KEY UPDATE is_primary=VALUES(is_primary)',
					$table,
					$entityType,
					$entityId,
					$userId,
					$userId === $primary ? 1 : 0,
					$now
				)
			);
			if ( $result === false ) {
				throw new RuntimeException( 'The responsible users could not be saved.' );
			}
		}

		$placeholders = implode( ',', array_fill( 0, count( $userIds ), '%d' ) );
		$sql = 'DELETE FROM %i WHERE company_id=1 AND entity_type=%s AND entity_id=%d AND user_id NOT IN (' . $placeholders . ')';
		// The NOT IN placeholders are generated only from validated integer user IDs.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->query(
			$wpdb->prepare( $sql, ...array_merge( array( $table, $entityType, $entityId ), $userIds ) )
		);
		if ( $result === false ) {
			throw new RuntimeException( 'The responsible users could not be saved.' );
		}

		unset( $this->cache[ $this->key( $entityType, $entityId ) ] );
	}

	/**
	 * Recomputes a customer's responsibility from its enquiries and jobs.
	 *
	 * Responsibility on a customer is not something anybody sets: it is the sum
	 * of who is responsible on that customer's enquiries and jobs, and it has to
	 * be recomputed every time one of those changes. An earlier version added to
	 * the customer without ever taking away, so moving an enquiry from one
	 * colleague to another left the first one standing on the customer for good,
	 * with no screen anywhere to remove them from.
	 *
	 * A customer with no enquiries and no jobs has nobody responsible, and the
	 * rows go away rather than being kept alive by a fallback.
	 */
	public function syncContact( int $contactId ): void {
		global $wpdb;
		if ( $contactId < 1 ) {
			return;
		}

		$table = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$leads = $wpdb->prefix . 'nimble_ltc_leads';
		$jobs  = $wpdb->prefix . 'nimble_ltc_jobs';

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT r.user_id
				 FROM %i r
				 LEFT JOIN %i l ON r.entity_type='lead' AND l.id=r.entity_id AND l.company_id=r.company_id
				 LEFT JOIN %i j ON r.entity_type='job' AND j.id=r.entity_id AND j.company_id=r.company_id
				 WHERE r.company_id=1
				   AND ( ( r.entity_type='lead' AND l.contact_id=%d ) OR ( r.entity_type='job' AND j.contact_id=%d ) )
				 ORDER BY r.user_id ASC",
				$table,
				$leads,
				$jobs,
				$contactId,
				$contactId
			)
		);

		$userIds = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', is_array( $rows ) ? $rows : array() ),
					static fn ( int $id ): bool => $id > 0
				)
			)
		);

		if ( $userIds === array() ) {
			$this->deleteForEntity( 'contact', $contactId );
			return;
		}

		$this->replace( 'contact', $contactId, $userIds, $userIds[0] );
	}

	/**
	 * Saetter den samme ansvarlige paa alt, kunden har.
	 *
	 * Ansvaret paa en kunde kan ikke saettes direkte - det er summen af hendes
	 * henvendelser og opgaver, og syncContact() regner det forfra, hver gang
	 * en af dem aendrer sig. Et felt paa kunden selv ville derfor blive visket
	 * ud ved den foerste aendring et andet sted.
	 *
	 * Saa er det sagerne, der aendres. Skaermen spoerger foerst, fordi det
	 * ogsaa flytter, hvem der kan se dem: ansvar er det, en konsulents adgang
	 * er bygget paa.
	 *
	 * @param list<int> $userIds
	 * @return array{leads:int,jobs:int}
	 */
	public function applyToContactWork( int $contactId, array $userIds ): array {
		global $wpdb;
		$userIds = array_values(
			array_unique(
				array_filter( array_map( 'intval', $userIds ), static fn ( int $id ): bool => $id > 0 )
			)
		);
		if ( $contactId < 1 || $userIds === array() ) {
			return array( 'leads' => 0, 'jobs' => 0 );
		}

		$ids = static function ( string $table ) use ( $wpdb, $contactId ): array {
			$rows = $wpdb->get_col(
				$wpdb->prepare( 'SELECT id FROM %i WHERE company_id=1 AND contact_id=%d ORDER BY id ASC', $table, $contactId )
			);
			return array_values(
				array_filter( array_map( 'intval', is_array( $rows ) ? $rows : array() ), static fn ( int $id ): bool => $id > 0 )
			);
		};

		$leadIds = $ids( $wpdb->prefix . 'nimble_ltc_leads' );
		$jobIds  = $ids( $wpdb->prefix . 'nimble_ltc_jobs' );
		foreach ( $leadIds as $leadId ) {
			$this->replace( 'lead', $leadId, $userIds, $userIds[0] );
		}
		foreach ( $jobIds as $jobId ) {
			$this->replace( 'job', $jobId, $userIds, $userIds[0] );
		}

		// Og saa staar kundens eget felt rigtigt, fordi det er aflaest herfra.
		$this->syncContact( $contactId );

		return array( 'leads' => count( $leadIds ), 'jobs' => count( $jobIds ) );
	}

	/** @return list<int> */
	public function userIdsForEntity( string $entityType, int $entityId ): array {
		return array_map(
			static fn ( array $user ): int => (int) $user['id'],
			$this->usersForEntity( $entityType, $entityId )
		);
	}

	/** @return list<array{id:int,name:string}> */
	public function usersForEntity( string $entityType, int $entityId ): array {
		$this->assertEntity( $entityType, $entityId );
		$key = $this->key( $entityType, $entityId );
		if ( array_key_exists( $key, $this->cache ) ) {
			return $this->cache[ $key ];
		}

		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.user_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS display_name
				 FROM %i r
				 INNER JOIN {$wpdb->users} u ON u.ID=r.user_id
				 WHERE r.company_id=1 AND r.entity_type=%s AND r.entity_id=%d
				 ORDER BY r.is_primary DESC,u.display_name ASC,r.user_id ASC",
				$table,
				$entityType,
				$entityId
			),
			ARRAY_A
		);

		$users = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$users[] = array(
				'id'   => (int) $row['user_id'],
				'name' => (string) $row['display_name'],
			);
		}
		$this->cache[ $key ] = $users;
		return $users;
	}

	/**
	 * Preload responsibility records for a list page to avoid one query per entity.
	 *
	 * @param list<int> $entityIds
	 */
	public function prime( string $entityType, array $entityIds ): void {
		global $wpdb;
		if ( ! in_array( $entityType, self::ENTITY_TYPES, true ) ) {
			return;
		}
		$entityIds = array_values( array_unique( array_filter( array_map( 'intval', $entityIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $entityIds === array() ) {
			return;
		}

		foreach ( $entityIds as $entityId ) {
			$this->cache[ $this->key( $entityType, $entityId ) ] = array();
		}

		$table        = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$placeholders = implode( ',', array_fill( 0, count( $entityIds ), '%d' ) );
		$sql = "SELECT r.entity_id,r.user_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS display_name
			FROM %i r
			INNER JOIN {$wpdb->users} u ON u.ID=r.user_id
			WHERE r.company_id=1 AND r.entity_type=%s AND r.entity_id IN ({$placeholders})
			ORDER BY r.entity_id ASC,r.is_primary DESC,u.display_name ASC,r.user_id ASC";
		// The IN placeholders are generated only from integer entity IDs.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, ...array_merge( array( $table, $entityType ), $entityIds ) ),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = $this->key( $entityType, (int) $row['entity_id'] );
			$this->cache[ $key ][] = array(
				'id'   => (int) $row['user_id'],
				'name' => (string) $row['display_name'],
			);
		}
	}

	/**
	 * Union of direct customer responsibility and responsibilities on every
	 * enquiry/job that belongs to any of the related historical contact rows.
	 *
	 * @param list<int> $contactIds
	 * @return list<array{id:int,name:string}>
	 */
	public function usersForContacts( array $contactIds ): array {
		global $wpdb;
		$contactIds = array_values( array_unique( array_filter( array_map( 'intval', $contactIds ), static fn ( int $id ): bool => $id > 0 ) ) );
		if ( $contactIds === array() ) {
			return array();
		}

		$responsibilityTable = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$leadsTable          = $wpdb->prefix . 'nimble_ltc_leads';
		$jobsTable           = $wpdb->prefix . 'nimble_ltc_jobs';
		$placeholders        = implode( ',', array_fill( 0, count( $contactIds ), '%d' ) );

		$sql = "SELECT DISTINCT r.user_id,COALESCE(NULLIF(u.display_name,''),u.user_login) AS display_name
			FROM %i r
			INNER JOIN {$wpdb->users} u ON u.ID=r.user_id
			LEFT JOIN %i l ON r.entity_type='lead' AND l.id=r.entity_id AND l.company_id=r.company_id
			LEFT JOIN %i j ON r.entity_type='job' AND j.id=r.entity_id AND j.company_id=r.company_id
			WHERE r.company_id=1
			  AND (
			      (r.entity_type='contact' AND r.entity_id IN ({$placeholders}))
			      OR (r.entity_type='lead' AND l.contact_id IN ({$placeholders}))
			      OR (r.entity_type='job' AND j.contact_id IN ({$placeholders}))
			  )
			ORDER BY u.display_name ASC,r.user_id ASC";
		$args = array_merge(
			array( $responsibilityTable, $leadsTable, $jobsTable ),
			$contactIds,
			$contactIds,
			$contactIds
		);
		// IN placeholders are generated from integer contact IDs only.
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'   => (int) $row['user_id'],
				'name' => (string) $row['display_name'],
			);
		}
		return $out;
	}

	public function primaryUserId( string $entityType, int $entityId ): int {
		$users = $this->usersForEntity( $entityType, $entityId );
		return (int) ( $users[0]['id'] ?? 0 );
	}

	public function deleteForEntity( string $entityType, int $entityId ): void {
		global $wpdb;
		if ( ! in_array( $entityType, self::ENTITY_TYPES, true ) || $entityId < 1 ) {
			return;
		}
		$wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_responsibilities',
			array(
				'company_id'  => 1,
				'entity_type' => $entityType,
				'entity_id'   => $entityId,
			),
			array( '%d', '%s', '%d' )
		);
		unset( $this->cache[ $this->key( $entityType, $entityId ) ] );
	}

	private function isEligible( WP_User $user ): bool {
		return user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' );
	}

	private function assertEntity( string $entityType, int $entityId ): void {
		if ( ! in_array( $entityType, self::ENTITY_TYPES, true ) || $entityId < 1 ) {
			throw new RuntimeException( 'The responsibility target is invalid.' );
		}
	}

	private function key( string $entityType, int $entityId ): string {
		return $entityType . ':' . $entityId;
	}
}
