<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;

final class AuditRepository {

	public function __construct( private readonly Crypto $crypto ) {
	}

	/** @param array<string,mixed> $metadata */
	public function record(
		string $action,
		?string $entityType,
		?string $entityPublicId,
		int $actorUserId,
		string $result,
		array $metadata = array()
	): void {
		global $wpdb;

		$ok = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_audit_log',
			array(
				'company_id'       => 1,
				'public_id'        => wp_generate_uuid4(),
				'actor_user_id'    => $actorUserId > 0 ? $actorUserId : null,
				'action'           => preg_replace( '/[^a-z0-9_.-]/', '', strtolower( $action ) ) ?: 'system.changed',
				'entity_type'      => $entityType !== null ? sanitize_key( $entityType ) : null,
				'entity_public_id' => $entityPublicId !== null ? sanitize_text_field( $entityPublicId ) : null,
				'result'           => in_array( $result, array( 'success', 'failed' ), true ) ? $result : 'success',
				'metadata_cipher'  => $metadata === array() ? null : $this->crypto->encryptArray( $metadata ),
				'created_at'       => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( $ok === false ) {
			throw new RuntimeException( 'The audit log could not be saved.' );
		}
	}

	/** @param array<string,mixed> $filters @return array<string,mixed> */
	public function list( array $filters ): array {
		global $wpdb;

		$page    = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$perPage = min( 100, max( 10, (int) ( $filters['per_page'] ?? 50 ) ) );
		$where   = array( 'company_id = 1' );
		$args    = array();

		foreach ( array( 'action', 'entity_type', 'result' ) as $field ) {
			$rawValue = strtolower( (string) ( $filters[ $field ] ?? '' ) );
			$value    = $field === 'action'
				? ( preg_replace( '/[^a-z0-9_.-]/', '', $rawValue ) ?: '' )
				: sanitize_key( $rawValue );
			if ( $value !== '' ) {
				$where[] = "{$field} = %s";
				$args[]  = $value;
			}
		}
		$userId = (int) ( $filters['user_id'] ?? 0 );
		if ( $userId > 0 ) {
			$where[] = 'actor_user_id = %d';
			$args[]  = $userId;
		}
		foreach ( array(
			'from' => '>=',
			'to'   => '<=',
		) as $field => $operator ) {
			$date = sanitize_text_field( (string) ( $filters[ $field ] ?? '' ) );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				$where[] = "created_at {$operator} %s";
				$args[]  = $date . ( $field === 'to' ? ' 23:59:59' : ' 00:00:00' );
			}
		}

		$whereSql   = implode( ' AND ', $where );
		$table      = $wpdb->prefix . 'nimble_ltc_audit_log';
		$action     = preg_replace( '/[^a-z0-9_.-]/', '', strtolower( (string) ( $filters['action'] ?? '' ) ) ) ?: '';
		$entityType = sanitize_key( (string) ( $filters['entity_type'] ?? '' ) );
		$result     = sanitize_key( (string) ( $filters['result'] ?? '' ) );
		$from       = sanitize_text_field( (string) ( $filters['from'] ?? '' ) );
		$to         = sanitize_text_field( (string) ( $filters['to'] ?? '' ) );
		$from       = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ? $from . ' 00:00:00' : '';
		$to         = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to ) ? $to . ' 23:59:59' : '';

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
                 WHERE company_id = 1
                   AND (%s = %s OR action = %s)
                   AND (%s = %s OR entity_type = %s)
                   AND (%s = %s OR result = %s)
                   AND (%d = 0 OR actor_user_id = %d)
                   AND (%s = %s OR created_at >= %s)
                   AND (%s = %s OR created_at <= %s)',
				$table,
				$action,
				'',
				$action,
				$entityType,
				'',
				$entityType,
				$result,
				'',
				$result,
				$userId,
				$userId,
				$from,
				'',
				$from,
				$to,
				'',
				$to
			)
		);

		$queryArgs = array_merge( $args, array( $perPage, ( $page - 1 ) * $perPage ) );
		$sql       = "SELECT public_id,actor_user_id,action,entity_type,entity_public_id,result,metadata_cipher,created_at
                FROM %i
                WHERE {$whereSql}
                ORDER BY created_at DESC,id DESC
                LIMIT %d OFFSET %d";
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( array( $table ), $queryArgs ) ), ARRAY_A );
		$items = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$actor    = get_user_by( 'id', (int) ( $row['actor_user_id'] ?? 0 ) );
			$metadata = $this->crypto->decryptArray( $row['metadata_cipher'] ?? null );
			$items[]  = array(
				'public_id'        => (string) $row['public_id'],
				'actor'            => $actor ? (string) ( $actor->display_name ?: $actor->user_login ) : 'System',
				'actor_user_id'    => (int) ( $row['actor_user_id'] ?? 0 ),
				'action'           => (string) $row['action'],
				'entity_type'      => (string) ( $row['entity_type'] ?? '' ),
				'entity_public_id' => (string) ( $row['entity_public_id'] ?? '' ),
				'result'           => (string) $row['result'],
				'changed_fields'   => array_values( array_filter( array_map( 'sanitize_key', (array) ( $metadata['changed_fields'] ?? array() ) ) ) ),
				'changes'          => $this->safeChanges( (array) ( $metadata['changes'] ?? array() ) ),
				'summary'          => sanitize_text_field( (string) ( $metadata['summary'] ?? '' ) ),
				'created_at'       => (string) $row['created_at'],
			);
		}

		return array(
			'items'    => $items,
			'page'     => $page,
			'per_page' => $perPage,
			'total'    => $total,
			'pages'    => max( 1, (int) ceil( $total / $perPage ) ),
			'users'    => array_map(
				static fn ( $user ): array => array(
					'id'   => (int) $user->ID,
					'name' => (string) ( $user->display_name ?: $user->user_login ),
				),
				get_users(
					array(
						'fields'  => array( 'ID', 'display_name', 'user_login' ),
						'orderby' => 'display_name',
					)
				)
			),
			'actions'  => array_values(
				array_filter(
					array_map(
						'strval',
						(array) $wpdb->get_col( "SELECT DISTINCT action FROM {$wpdb->prefix}nimble_ltc_audit_log WHERE company_id = 1 ORDER BY action ASC" )
					)
				)
			),
		);
	}

	/** @param array<string,mixed> $changes @return array<string,array{before:string,after:string}> */
	private function safeChanges( array $changes ): array {
		$safe = array();
		foreach ( $changes as $field => $values ) {
			$key = sanitize_key( (string) $field );
			if ( $key === '' || ! is_array( $values ) ) {
				continue;
			}
			$safe[ $key ] = array(
				'before' => sanitize_text_field( (string) ( $values['before'] ?? '' ) ),
				'after'  => sanitize_text_field( (string) ( $values['after'] ?? '' ) ),
			);
		}
		return $safe;
	}
}
