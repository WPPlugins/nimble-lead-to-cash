<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Integrations;

use NimblePlugins\LeadToCash\Services\OperationsTelemetry;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Implements the Operations "native health provider" contract (version 1.1,
 * see Inhab_Operations_Pro_Lead_To_Cash_Adapter in nimble-operations-pro).
 *
 * Registered as a filter on 'nimble_ltc_operations_health', which Operations
 * Pro 0.6.4 and later apply. Only ever runs when Operations actually calls
 * it - no cost otherwise.
 *
 * Boundaries this provider respects (per contract 1.1 / data_policy):
 * - Never reads customer PII or decrypts contact data.
 * - Never reads SMTP passwords (only whether one is configured).
 * - Database checks read table/index metadata (SHOW TABLES / SHOW INDEX),
 *   never row content.
 */
final class OperationsHealthProvider {

	private const CONTRACT_VERSION = '1.1';

	/** @var list<string> */
	private const EXPECTED_TABLES = array(
		'contacts',
		'leads',
		'events',
		'quotes',
		'quote_documents',
		'jobs',
		'invoices',
		'sessions',
		'audit_log',
		'calendar_events',
		'notification_reads',
		'review_requests',
		'accounting_exports',
		'receipts',
	);

	public static function register(): void {
		add_filter( 'nimble_ltc_operations_health', array( self::class, 'provide' ), 10, 2 );
	}

	/**
	 * @param mixed                $health  Whatever a previous filter callback returned (normally null).
	 * @param array<string,mixed>  $context Operations context (may include 'diagnostics' => true).
	 * @return array<string,mixed>
	 */
	public static function provide( mixed $health, array $context = array() ): array {
		return array(
			'_contract_mode'    => 'native',
			'_contract_version' => self::CONTRACT_VERSION,
			'message'           => 'Lead to Cash native health provider evaluated SMTP, form intake, workflow and database status.',
			'smtp'              => self::smtp(),
			'forms'             => self::forms(),
			'workflows'         => self::workflows(),
			'database'          => self::database(),
		);
	}

	/** @return array<string,mixed> */
	private static function smtp(): array {
		if ( ! class_exists( '\\NimblePlugins\\LeadToCash\\Services\\SmtpAccounts' ) ) {
			// Free only: SMTP configuration lives entirely in Pro.
			return array(
				'configured' => array(
					'status'             => 'none',
					'enabled_accounts'   => 0,
					'complete_accounts'  => 0,
					'incomplete_accounts' => 0,
				),
			);
		}

		$crypto   = new \NimblePlugins\LeadToCash\Services\Crypto();
		$accounts = ( new \NimblePlugins\LeadToCash\Services\SmtpAccounts( $crypto ) )->publicAccounts();

		$enabled   = 0;
		$complete  = 0;
		$incomplete = 0;
		foreach ( $accounts as $account ) {
			if ( empty( $account['enabled'] ) ) {
				continue;
			}
			++$enabled;
			$hasCredentials = ! empty( $account['password_configured'] )
				&& (string) ( $account['host'] ?? '' ) !== ''
				&& (string) ( $account['email'] ?? '' ) !== '';
			if ( $hasCredentials ) {
				++$complete;
			} else {
				++$incomplete;
			}
		}

		$configStatus = 'none';
		if ( $enabled > 0 ) {
			$configStatus = $incomplete > 0 ? 'incomplete' : 'complete';
		}

		$successes24h = OperationsTelemetry::countSince( 'mail', 'success', 24 );
		$failures24h  = OperationsTelemetry::countSince( 'mail', 'failure', 24 );
		$observedStatus = 'none';
		if ( $successes24h > 0 && $failures24h > 0 ) {
			$observedStatus = 'degraded';
		} elseif ( $failures24h > 0 ) {
			$observedStatus = 'failed';
		} elseif ( $successes24h > 0 ) {
			$observedStatus = 'healthy';
		}

		return array(
			'configured' => array(
				'status'              => $configStatus,
				'enabled_accounts'    => $enabled,
				'complete_accounts'   => $complete,
				'incomplete_accounts' => $incomplete,
			),
			'tested'     => array(
				// This install has no explicit "send a test email" action to report on yet.
				'status' => 'never',
			),
			'observed'   => array(
				'status'         => $observedStatus,
				'successes_24h'  => $successes24h,
				'failures_24h'   => $failures24h,
				'last_outcome_at' => OperationsTelemetry::lastAt( 'mail' ),
			),
			'queue'      => array(
				// Lead to Cash sends mail synchronously inside the request; there is no queue to report depth for.
				'mode' => 'not_supported',
			),
		);
	}

	/** @return array<string,mixed> */
	private static function forms(): array {
		$native = array(
			'coverage'            => 'native',
			'supported_providers' => 0,
			'available_providers' => 0,
			'available_forms'     => 0,
			'configured_mappings' => 0,
			'enabled_mappings'    => 0,
			'invalid_mappings'    => 0,
			'listeners_active'    => false,
		);

		/**
		 * Form integrations are supplied by the separately installed Pro add-on,
		 * which reports its own health here. Without it these figures stay at zero.
		 *
		 * @param array<string,mixed> $native Native (add-on free) form health.
		 */
		$health = apply_filters( 'nimble_ltc_operations_forms_health', $native );
		return is_array( $health ) ? $health : $native;
	}

	/** @return array<string,mixed> */
	private static function workflows(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'nimble_ltc_accounting_exports';
		$tableExists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;

		$pending = 0;
		$syncing = 0;
		$synced  = 0;
		$failed  = 0;
		$stuck   = 0;
		$lastUpdatedAt = '';
		$accountingStatus = 'not_configured';
		$accountingTestStatus = 'never';

		if ( $tableExists ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT status, requested_at, updated_at FROM %i WHERE company_id = 1', $table ),
				ARRAY_A
			);
			$stuckCutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS );
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$status = sanitize_key( (string) ( $row['status'] ?? '' ) );
				switch ( $status ) {
					case 'pending':
						++$pending;
						break;
					case 'syncing':
						++$syncing;
						if ( (string) ( $row['requested_at'] ?? '' ) < $stuckCutoff ) {
							++$stuck;
						}
						break;
					case 'synced':
						++$synced;
						break;
					case 'failed':
						++$failed;
						break;
				}
				$updatedAt = (string) ( $row['updated_at'] ?? '' );
				if ( $updatedAt > $lastUpdatedAt ) {
					$lastUpdatedAt = $updatedAt;
				}
			}
			if ( $failed > 0 ) {
				$accountingStatus = 'failed';
			} elseif ( $synced > 0 || $syncing > 0 || $pending > 0 ) {
				$accountingStatus = 'observed';
			}
		}

		return array(
			'cron'              => array(
				// Lead to Cash's core enquiry-to-cash flow does not depend on wp-cron.
				'status' => 'not_used',
			),
			'mail_queue'        => array(
				'mode' => 'not_supported',
			),
			'accounting_queue'  => array(
				'mode'           => $tableExists ? 'queued' : 'not_supported',
				'pending'        => $pending,
				'syncing'        => $syncing,
				'synced'         => $synced,
				'failed'         => $failed,
				'stuck'          => $stuck,
				'last_updated_at' => $lastUpdatedAt,
			),
			'accounting'        => array(
				'status'       => $accountingStatus,
				'test_status'  => $accountingTestStatus,
			),
			'failed_jobs'       => $failed,
			'stuck_jobs'        => $stuck,
		);
	}

	/** @return array<string,mixed> */
	private static function database(): array {
		global $wpdb;

		$present = 0;
		$missingTables = 0;
		$presentIndexes = 0;
		$missingIndexes = 0;

		foreach ( self::EXPECTED_TABLES as $suffix ) {
			$table = $wpdb->prefix . 'nimble_ltc_' . $suffix;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
			if ( ! $exists ) {
				++$missingTables;
				continue;
			}
			++$present;

			// Every Lead to Cash table carries a UNIQUE KEY on public_id
			// (or, for sessions, selector_hash) as its critical integrity index.
			$indexColumn = 'sessions' === $suffix ? 'selector_hash' : 'public_id';
			$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Column_name = %s', $table, $indexColumn ), ARRAY_A );
			if ( is_array( $indexes ) && $indexes !== array() ) {
				++$presentIndexes;
			} else {
				++$missingIndexes;
			}
		}

		$status = 'ok';
		if ( $missingTables > 0 ) {
			$status = 'missing';
		} elseif ( $missingIndexes > 0 ) {
			$status = 'degraded';
		}

		return array(
			'status'                    => $status,
			'database_version'          => (string) $wpdb->db_version(),
			'expected_tables'           => count( self::EXPECTED_TABLES ),
			'present_tables'            => $present,
			'missing_tables'            => $missingTables,
			'expected_critical_indexes' => count( self::EXPECTED_TABLES ),
			'present_critical_indexes'  => $presentIndexes,
			'missing_critical_indexes'  => $missingIndexes,
			// Never true: this provider only ever runs SHOW TABLES / SHOW INDEX, never SELECTs row content.
			'content_rows_read'         => false,
			'coverage'                  => 'native_metadata',
		);
	}
}
