<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.
use RuntimeException;

/**
 * Persists the price catalog: the fixed default price list an operator draws
 * on when building a quote's line items. Holds no personal data, so unlike
 * most repositories in this plugin nothing here is encrypted.
 */
final class PriceCatalogRepository {

	/** @return list<array<string,mixed>> */
	public function list( bool $includeInactive = false ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_price_catalog_items';
		$sql   = 'SELECT * FROM %i WHERE company_id = 1';
		$args  = array( $table );
		if ( ! $includeInactive ) {
			$sql .= ' AND is_active = 1';
		}
		$sql   .= ' ORDER BY category ASC, sort_order ASC, id ASC';
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return array_values( array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() ) );
	}

	/** @param array<string,mixed> $data @return array<string,mixed> */
	public function create( array $data ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_price_catalog_items';
		$now   = current_time( 'mysql', true );
		$next  = $this->sanitize( $data );
		$maxOrder = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(sort_order),-1)+1 FROM %i WHERE company_id = 1', $table ) );
		$ok = $wpdb->insert(
			$table,
			array(
				'public_id'        => wp_generate_uuid4(),
				'company_id'       => 1,
				'category'         => $next['category'],
				'name'             => $next['name'],
				'unit'             => $next['unit'],
				'unit_price_minor' => $next['unit_price_minor'],
				'flags'            => $next['flags'],
				'sort_order'       => $maxOrder,
				'is_active'        => 1,
				'created_at'       => $now,
				'updated_at'       => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s', '%s' )
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The price catalog item could not be created.' );
		}
		return $this->get( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT public_id FROM %i WHERE id = %d', $table, $wpdb->insert_id ) ) );
	}

	/** @param array<string,mixed> $changes @return array<string,mixed> */
	public function update( string $publicId, array $changes ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_price_catalog_items';
		$id    = $this->internalId( $publicId );
		if ( $id < 1 ) {
			return array();
		}
		$fields  = array();
		$formats = array();
		if ( array_key_exists( 'category', $changes ) ) {
			$fields['category'] = sanitize_text_field( (string) $changes['category'] );
			$formats[]          = '%s';
		}
		if ( array_key_exists( 'name', $changes ) ) {
			$fields['name'] = sanitize_text_field( (string) $changes['name'] );
			$formats[]      = '%s';
		}
		if ( array_key_exists( 'unit', $changes ) ) {
			$fields['unit'] = sanitize_text_field( (string) $changes['unit'] );
			$formats[]      = '%s';
		}
		if ( array_key_exists( 'unit_price_minor', $changes ) ) {
			$fields['unit_price_minor'] = max( 0, (int) $changes['unit_price_minor'] );
			$formats[]                  = '%d';
		}
		if ( array_key_exists( 'flags', $changes ) ) {
			$flags          = sanitize_text_field( (string) $changes['flags'] );
			$fields['flags'] = $flags === '' ? null : $flags;
			$formats[]       = '%s';
		}
		if ( array_key_exists( 'sort_order', $changes ) ) {
			$fields['sort_order'] = (int) $changes['sort_order'];
			$formats[]            = '%d';
		}
		if ( array_key_exists( 'is_active', $changes ) ) {
			$fields['is_active'] = ! empty( $changes['is_active'] ) ? 1 : 0;
			$formats[]           = '%d';
		}
		if ( $fields === array() ) {
			return $this->get( $publicId );
		}
		$fields['updated_at'] = current_time( 'mysql', true );
		$formats[]            = '%s';
		$updated = $wpdb->update( $table, $fields, array( 'id' => $id ), $formats, array( '%d' ) );
		if ( $updated === false ) {
			throw new RuntimeException( 'The price catalog item could not be updated.' );
		}
		return $this->get( $publicId );
	}

	public function delete( string $publicId ): bool {
		global $wpdb;
		$id = $this->internalId( $publicId );
		if ( $id < 1 ) {
			return false;
		}
		return $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_price_catalog_items',
			array( 'is_active' => 0, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		) !== false;
	}

	/**
	 * Deactivates every active price catalog item, leaving the list empty.
	 * Soft-deleted like the single-item delete(), so history is kept.
	 *
	 * @return int The number of items that were deactivated.
	 */
	public function clear(): int {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_price_catalog_items';
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = 1 AND is_active = 1', $table ) );
		if ( $count > 0 ) {
			$wpdb->update(
				$table,
				array( 'is_active' => 0, 'updated_at' => current_time( 'mysql', true ) ),
				array( 'company_id' => 1, 'is_active' => 1 ),
				array( '%d', '%s' ),
				array( '%d', '%d' )
			);
		}
		return $count;
	}

	/**
	 * Replaces the whole catalog with the given rows: clears everything
	 * active first, then creates each row fresh. Rows that fail to
	 * validate (e.g. an empty name) are skipped rather than aborting the
	 * whole import.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	public function replaceAll( array $rows ): array {
		$this->clear();
		foreach ( $rows as $row ) {
			try {
				$this->create( $row );
			} catch ( RuntimeException ) {
				continue;
			}
		}
		return $this->list();
	}

	/**
	 * Persists a new relative order for the given public IDs (top to bottom).
	 * Unknown IDs are ignored; IDs not included keep their existing order.
	 *
	 * @param list<string> $orderedPublicIds
	 */
	public function reorder( array $orderedPublicIds ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_price_catalog_items';
		$order = 0;
		foreach ( $orderedPublicIds as $publicId ) {
			$id = $this->internalId( (string) $publicId );
			if ( $id < 1 ) {
				continue;
			}
			$wpdb->update( $table, array( 'sort_order' => $order ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
			++$order;
		}
	}

	/** @return array<string,mixed> */
	public function get( string $publicId ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1', $wpdb->prefix . 'nimble_ltc_price_catalog_items', $publicId ),
			ARRAY_A
		);
		return is_array( $row ) ? $this->hydrate( $row ) : array();
	}

	private function internalId( string $publicId ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1', $wpdb->prefix . 'nimble_ltc_price_catalog_items', $publicId )
		);
	}

	/** @param array<string,mixed> $data @return array<string,mixed> */
	private function sanitize( array $data ): array {
		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( $name === '' ) {
			throw new RuntimeException( 'The price catalog item needs a name.' );
		}
		$flags = sanitize_text_field( (string) ( $data['flags'] ?? '' ) );
		return array(
			'category'         => sanitize_text_field( (string) ( $data['category'] ?? '' ) ),
			'name'             => $name,
			'unit'             => sanitize_text_field( (string) ( $data['unit'] ?? 'stk.' ) ) ?: 'stk.',
			'unit_price_minor' => max( 0, (int) ( $data['unit_price_minor'] ?? 0 ) ),
			'flags'            => $flags === '' ? null : $flags,
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		return array(
			'public_id'        => (string) $row['public_id'],
			'category'         => (string) $row['category'],
			'name'             => (string) $row['name'],
			'unit'             => (string) $row['unit'],
			'unit_price_minor' => (int) $row['unit_price_minor'],
			'flags'            => $row['flags'] !== null ? (string) $row['flags'] : '',
			'sort_order'       => (int) $row['sort_order'],
			'is_active'        => (bool) $row['is_active'],
			'created_at'       => (string) $row['created_at'],
			'updated_at'       => (string) $row['updated_at'],
		);
	}
}
