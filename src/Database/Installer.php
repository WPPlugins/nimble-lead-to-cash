<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Database;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema installation and migrations operate directly on plugin-owned tables; object caching is not applicable.
use NimblePlugins\LeadToCash\Repositories\LeadRepository;
use NimblePlugins\LeadToCash\Auth\AccessRole;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use NimblePlugins\LeadToCash\Services\Crypto;

final class Installer {

	public static function activate(): void {
		// Deactivation clears the backup schedule; reactivation puts it back as it was saved.
		\NimblePlugins\LeadToCash\REST\BackupScheduler::reschedule( ( new \NimblePlugins\LeadToCash\Services\BackupSettings() )->get() );
		$existingPage = get_page_by_path( NIMBLE_LTC_APP_SLUG, OBJECT, array( 'page' ) );
		if ( $existingPage instanceof \WP_Post ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: 1: the app URL path, 2: the PHP constant to define. */
						__( 'Lead to Cash cannot be activated because the /%1$s/ URL is already used by a WordPress page. Either rename that page, or give the app a different address by defining %2$s in wp-config.php before activating.', 'nimble-lead-to-cash' ),
						NIMBLE_LTC_APP_SLUG,
						"define( 'NIMBLE_LTC_APP_SLUG', 'your-slug' );"
					)
				),
				esc_html__( 'URL conflict', 'nimble-lead-to-cash' ),
				array( 'back_link' => true )
			);
		}
		self::installSchema();
		try {
			( new Crypto() )->ensureKey();
		} catch ( \Throwable $exception ) {
			wp_die(
				esc_html( self::cryptoSetupError( $exception ) ),
				esc_html__( 'Encryption could not be prepared', 'nimble-lead-to-cash' ),
				array( 'back_link' => true )
			);
		}
		self::normalizeCreditNoteDueDates();
		self::addCapabilities();
		AccessRole::migrateExistingUsers();
		self::ensureNewEnquiryNotificationCutoff();
		$isFreshInstall = ! get_option( 'nimble_ltc_installation_id' );
		if ( $isFreshInstall ) {
			add_option( 'nimble_ltc_installation_id', wp_generate_uuid4(), '', false );
			if ( false === get_option( 'nimble_ltc_onboarding_state', false ) ) {
				add_option(
					'nimble_ltc_onboarding_state',
					array(
						'status'     => 'pending',
						'step'       => 1,
						'version'    => NIMBLE_LTC_VERSION,
						'started_at' => current_time( 'mysql', true ),
					),
					'',
					false
				);
			}
		}
		update_option( 'nimble_ltc_db_version', NIMBLE_LTC_DB_VERSION, false );
		update_option( 'nimble_ltc_runtime_version', NIMBLE_LTC_VERSION, false );
		add_rewrite_rule( '^' . preg_quote( NIMBLE_LTC_APP_SLUG, '/' ) . '/?$', 'index.php?nimble_ltc_app=1', 'top' );
		flush_rewrite_rules( false );
	}

	public static function deactivate(): void {
		// Intentionally preserve data and capabilities. A scheduled backup with no plugin to run it would sit in cron for good.
		wp_clear_scheduled_hook( \NimblePlugins\LeadToCash\REST\BackupScheduler::HOOK );
		flush_rewrite_rules( false );
	}

	public static function maybeUpgrade(): void {
		$runtimeCurrent = (string) get_option( 'nimble_ltc_runtime_version', '' ) === NIMBLE_LTC_VERSION;
		$dbCurrent      = (string) get_option( 'nimble_ltc_db_version', '' ) === NIMBLE_LTC_DB_VERSION;
		$brandCurrent   = (string) get_option( 'nimble_ltc_rebrand_migrated', '' ) === '1';

		/*
		 * This method is called during plugin boot, so the normal path must be
		 * option reads only. Capability repair, migrations, key repair and dbDelta
		 * now run once per plugin/schema upgrade instead of on every WordPress hit.
		 */
		if ( $runtimeCurrent && $dbCurrent && $brandCurrent ) {
			return;
		}

		self::addCapabilities();
		AccessRole::migrateExistingUsers();
		self::ensureNewEnquiryNotificationCutoff();

		try {
			( new Crypto() )->ensureKey();
			delete_option( 'nimble_ltc_crypto_setup_error' );
		} catch ( \Throwable $exception ) {
			update_option( 'nimble_ltc_crypto_setup_error', self::cryptoSetupError( $exception ), false );
		}

		if ( ! $runtimeCurrent ) {
			self::normalizeCreditNoteDueDates();
			self::repairContactResponsibilities();
		}

		if ( ! $dbCurrent ) {
			self::installSchema();
			update_option( 'nimble_ltc_db_version', NIMBLE_LTC_DB_VERSION, false );
		}

		update_option( 'nimble_ltc_runtime_version', NIMBLE_LTC_VERSION, false );
	}


	/**
	 * Credit notes are negative sales documents, not receivables. Older builds
	 * copied the original invoice due date into the credit note, which made the
	 * UI/dashboard classify them as overdue. Clear that legacy date once on an
	 * upgrade; future credit notes are created with due_date = NULL.
	 */
	/**
	 * Takes colleagues off customers they are no longer responsible for.
	 *
	 * Responsibility on a customer is the sum of who is responsible on its
	 * enquiries and jobs. Earlier builds added to that sum without ever taking
	 * away, so moving an enquiry from one colleague to another left the first
	 * one on the customer permanently, with no screen to remove them from.
	 * Recompute every customer that carries such a row once, on upgrade.
	 */
	private static function repairContactResponsibilities(): void {
		if ( '1' === (string) get_option( 'nimble_ltc_contact_responsibility_repaired', '' ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_responsibilities';

		$contactIds = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT entity_id FROM %i WHERE company_id=1 AND entity_type='contact'",
				$table
			)
		);

		$repository = new ResponsibilityRepository();
		foreach ( is_array( $contactIds ) ? $contactIds : array() as $contactId ) {
			try {
				$repository->syncContact( (int) $contactId );
			} catch ( \Throwable ) {
				// One customer that cannot be recomputed must not stop the rest.
				continue;
			}
		}

		update_option( 'nimble_ltc_contact_responsibility_repaired', '1', false );
	}

	private static function normalizeCreditNoteDueDates(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_invoices';
		if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}
		try {
			$crypto = new Crypto();
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT id,snapshot_cipher FROM %i WHERE company_id=1 AND due_date IS NOT NULL', $table ),
				ARRAY_A
			);
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$snapshot = $crypto->decryptArray( (string) ( $row['snapshot_cipher'] ?? '' ) );
				if ( (string) ( $snapshot['document_type'] ?? 'invoice' ) !== 'credit_note' ) {
					continue;
				}
				$wpdb->update(
					$table,
					array( 'due_date' => null, 'updated_at' => current_time( 'mysql', true ) ),
					array( 'id' => (int) $row['id'], 'company_id' => 1 ),
					array( '%s', '%s' ),
					array( '%d', '%d' )
				);
			}
		} catch ( \Throwable ) {
			// Never block an upgrade. Hydration also suppresses legacy due dates,
			// so the next version upgrade can safely retry the cleanup.
		}
	}


	private static function cryptoSetupError( \Throwable $exception ): string {
		if ( $exception instanceof \RuntimeException && $exception->getMessage() !== '' ) {
			return $exception->getMessage();
		}

		return __( 'The encryption key could not be prepared automatically. Check the server PHP and file-permission configuration.', 'nimble-lead-to-cash' );
	}

	private static function addCapabilities(): void {
		$capabilities = array(
			'read'              => true,
			'nimble_ltc_access'  => true,
			'nimble_ltc_manage'  => true,
			'nimble_ltc_decrypt' => true,
		);

		$role = get_role( 'nimble_ltc_operator' );
		if ( ! $role ) {
			add_role( 'nimble_ltc_operator', 'Lead to Cash operator', $capabilities );
			$role = get_role( 'nimble_ltc_operator' );
		}
		if ( $role ) {
			foreach ( $capabilities as $capability => $granted ) {
				if ( $granted ) {
					$role->add_cap( $capability );
				}
			}
		}

		// Grant only the user who activates the plugin. Do not grant access to every administrator.
		$activatingUserId = get_current_user_id();
		if ( $activatingUserId > 0 ) {
			$user = get_user_by( 'id', $activatingUserId );
			if ( $user ) {
				foreach ( array_keys( $capabilities ) as $capability ) {
					if ( $capability !== 'read' ) {
						$user->add_cap( $capability );
					}
				}
			}
		}
	}

	/**
	 * New-enquiry notifications are intentionally prospective.
	 *
	 * The first runtime containing this feature stores a UTC cut-over timestamp,
	 * so upgrading an established installation does not turn historical enquiries
	 * into a wall of unread notifications.
	 */
	private static function ensureNewEnquiryNotificationCutoff(): void {
		if ( false !== get_option( 'nimble_ltc_new_enquiry_notifications_from', false ) ) {
			return;
		}

		add_option(
			'nimble_ltc_new_enquiry_notifications_from',
			current_time( 'mysql', true ),
			'',
			false
		);
	}

	private static function migrateLegacyLeadActions(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_lead_actions';
		$eventsTable = $wpdb->prefix . 'nimble_ltc_events';
		$leadsTable = $wpdb->prefix . 'nimble_ltc_leads';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id,e.entity_id,e.payload_cipher,e.actor_user_id,e.created_at
				 FROM %i e
				 INNER JOIN %i l ON l.id = e.entity_id AND l.company_id = e.company_id
				 LEFT JOIN %i a ON a.source_event_id = e.id
				 WHERE e.company_id = 1 AND e.entity_type = 'lead' AND e.event_type = 'lead_action_added' AND a.id IS NULL
				 ORDER BY e.id ASC",
				$eventsTable,
				$leadsTable,
				$table
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return;
		}
		$crypto = new Crypto();
		foreach ( $rows as $row ) {
			try {
				$payload = $crypto->decryptArray( $row['payload_cipher'] ?? null );
				$type = sanitize_key( (string) ( $payload['action_type'] ?? 'followup' ) );
				if ( ! in_array( $type, array( 'meeting', 'inspection', 'phone', 'email', 'followup', 'other' ), true ) ) {
					$type = 'other';
				}
				$scheduledAt = isset( $payload['scheduled_at'] ) && trim( (string) $payload['scheduled_at'] ) !== '' ? (string) $payload['scheduled_at'] : null;
				$wpdb->insert(
					$table,
					array(
						'public_id'       => wp_generate_uuid4(),
						'company_id'      => 1,
						'lead_id'         => (int) $row['entity_id'],
						'action_type'     => $type,
						'details_cipher'  => $crypto->encryptArray( array( 'custom_title' => '', 'note' => sanitize_textarea_field( (string) ( $payload['note'] ?? '' ) ) ) ),
						'scheduled_at'    => $scheduledAt,
						'completed_at'    => null,
						'completed_by'    => null,
						'created_by'      => (int) ( $row['actor_user_id'] ?? 0 ),
						'updated_by'      => (int) ( $row['actor_user_id'] ?? 0 ),
						'source_event_id' => (int) $row['id'],
						'created_at'      => (string) $row['created_at'],
						'updated_at'      => (string) $row['created_at'],
					),
					array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s' )
				);
			} catch ( \Throwable ) {
				// Keep the original immutable event even if one historical action cannot be migrated.
			}
		}
	}


	private static function migrateLegacyNextActionDates(): void {
		global $wpdb;
		$actionsTable = $wpdb->prefix . 'nimble_ltc_lead_actions';
		$leadsTable   = $wpdb->prefix . 'nimble_ltc_leads';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id,l.next_action_at,l.created_by,l.updated_at
				 FROM %i l
				 WHERE l.company_id = 1
				   AND l.next_action_at IS NOT NULL
				   AND NOT EXISTS (
				       SELECT 1 FROM %i a
				       WHERE a.company_id = l.company_id
				         AND a.lead_id = l.id
				         AND a.scheduled_at = l.next_action_at
				   )
				 ORDER BY l.id ASC",
				$leadsTable,
				$actionsTable
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $rows === array() ) {
			return;
		}

		$crypto = new Crypto();
		foreach ( $rows as $row ) {
			$createdAt = trim( (string) ( $row['updated_at'] ?? '' ) ) ?: current_time( 'mysql', true );
			$actorId   = max( 0, (int) ( $row['created_by'] ?? 0 ) );
			$wpdb->insert(
				$actionsTable,
				array(
					'public_id'       => wp_generate_uuid4(),
					'company_id'      => 1,
					'lead_id'         => (int) $row['id'],
					'action_type'     => 'followup',
					'details_cipher'  => $crypto->encryptArray( array( 'custom_title' => '', 'note' => '' ) ),
					'scheduled_at'    => (string) $row['next_action_at'],
					'completed_at'    => null,
					'completed_by'    => null,
					'created_by'      => $actorId,
					'updated_by'      => $actorId,
					'source_event_id' => null,
					'created_at'      => $createdAt,
					'updated_at'      => $createdAt,
				),
				array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
			);
		}
	}


	private static function synchronizeExistingLeadActionState(): void {
		global $wpdb;

		/*
		 * A one-off repair for enquiries that predate the actions table, and it
		 * must stay one-off. installSchema() runs on every activation and on
		 * every schema bump, so without this guard the pass re-ran and silently
		 * overwrote statuses a person had chosen since - no event, no trace, the
		 * enquiry simply back on its newest action. The runtime rules in
		 * LeadActionRepository and LeadRepository already keep status and actions
		 * in step; nothing here is needed a second time.
		 */
		if ( '1' === (string) get_option( 'nimble_ltc_lead_action_state_synced', '' ) ) {
			return;
		}

		/*
		 * An installation that has a schema version has activated this plugin
		 * before, and the pass therefore already ran on it - that is precisely
		 * what went wrong. Mark it done rather than running it one last time on
		 * the way out. Only a fresh install reaches the query, where there are
		 * no enquiries for it to touch.
		 */
		if ( '' !== (string) get_option( 'nimble_ltc_db_version', '' ) ) {
			update_option( 'nimble_ltc_lead_action_state_synced', '1', false );
			return;
		}

		$leadsTable   = $wpdb->prefix . 'nimble_ltc_leads';
		$actionsTable = $wpdb->prefix . 'nimble_ltc_lead_actions';

		/*
		 * Repair every existing non-terminal enquiry in one migration pass.
		 * The newest CREATED action determines status; the nearest pending
		 * scheduled action determines next_action_at.
		 */
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i l
				 SET l.status = COALESCE(
				     (
				         SELECT CASE a.action_type
				             WHEN 'meeting' THEN 'meeting'
				             WHEN 'inspection' THEN 'inspection_scheduled'
				             WHEN 'phone' THEN 'phone'
				             WHEN 'email' THEN 'email'
				             WHEN 'followup' THEN 'followup'
				             WHEN 'other' THEN 'other_action'
				             ELSE NULL
				         END
				         FROM %i a
				         WHERE a.company_id = l.company_id AND a.lead_id = l.id
				         ORDER BY a.created_at DESC, a.id DESC
				         LIMIT 1
				     ),
				     l.status
				 ),
				 l.next_action_at = (
				     SELECT MIN(p.scheduled_at)
				     FROM %i p
				     WHERE p.company_id = l.company_id
				       AND p.lead_id = l.id
				       AND p.completed_at IS NULL
				       AND p.scheduled_at IS NOT NULL
				 ),
				 l.updated_at = l.updated_at
				 WHERE l.company_id = 1
				   AND l.status NOT IN (" . LeadRepository::closedSqlList() . ",'quote_sent')
				   AND EXISTS (
				       SELECT 1 FROM %i x
				       WHERE x.company_id = l.company_id AND x.lead_id = l.id
				   )",
				$leadsTable,
				$actionsTable,
				$actionsTable,
				$actionsTable
			)
		);

		update_option( 'nimble_ltc_lead_action_state_synced', '1', false );
	}


	private static function migrateResponsibilities(): void {
		global $wpdb;

		$responsibilities = $wpdb->prefix . 'nimble_ltc_responsibilities';
		$leads            = $wpdb->prefix . 'nimble_ltc_leads';
		$jobs             = $wpdb->prefix . 'nimble_ltc_jobs';
		$now              = current_time( 'mysql', true );

		$settings = get_option( 'nimble_ltc_company_settings', array() );
		$defaultUserId = is_array( $settings ) ? (int) ( $settings['default_responsible_user_id'] ?? 0 ) : 0;
		$defaultUser = $defaultUserId > 0 ? get_user_by( 'id', $defaultUserId ) : false;
		if ( ! $defaultUser || ! user_can( $defaultUser, 'nimble_ltc_access' ) || ! user_can( $defaultUser, 'nimble_ltc_decrypt' ) ) {
			$defaultUserId = 0;
			$candidates = get_users(
				array(
					'capability' => 'nimble_ltc_manage',
					'fields'     => array( 'ID' ),
					'orderby'    => 'ID',
					'order'      => 'ASC',
				)
			);
			foreach ( $candidates as $candidate ) {
				$user = get_user_by( 'id', (int) $candidate->ID );
				if ( $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' ) ) {
					$defaultUserId = (int) $user->ID;
					break;
				}
			}
		}

		if ( $defaultUserId < 1 ) {
			$candidates = get_users(
				array(
					'capability' => 'nimble_ltc_access',
					'fields'     => array( 'ID' ),
					'orderby'    => 'ID',
					'order'      => 'ASC',
				)
			);
			foreach ( $candidates as $candidate ) {
				$user = get_user_by( 'id', (int) $candidate->ID );
				if ( $user && user_can( $user, 'nimble_ltc_decrypt' ) ) {
					$defaultUserId = (int) $user->ID;
					break;
				}
			}
		}

		if ( $defaultUserId > 0 && is_array( $settings ) && (int) ( $settings['default_responsible_user_id'] ?? 0 ) < 1 ) {
			$settings['default_responsible_user_id'] = $defaultUserId;
			update_option( 'nimble_ltc_company_settings', $settings, false );
		}

		$leadRows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,assigned_user_id,created_by,created_at FROM %i WHERE company_id=1 ORDER BY id ASC",
				$leads
			),
			ARRAY_A
		);
		foreach ( is_array( $leadRows ) ? $leadRows : array() as $row ) {
			$leadId = (int) $row['id'];
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE company_id=1 AND entity_type='lead' AND entity_id=%d",
					$responsibilities,
					$leadId
				)
			);
			if ( $exists > 0 ) {
				continue;
			}
			$userId = (int) ( $row['assigned_user_id'] ?? 0 );
			$user = $userId > 0 ? get_user_by( 'id', $userId ) : false;
			if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
				$userId = (int) ( $row['created_by'] ?? 0 );
				$user = $userId > 0 ? get_user_by( 'id', $userId ) : false;
			}
			if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
				$userId = $defaultUserId;
			}
			if ( $userId < 1 ) {
				continue;
			}
			$wpdb->insert(
				$responsibilities,
				array(
					'company_id'  => 1,
					'entity_type' => 'lead',
					'entity_id'   => $leadId,
					'user_id'     => $userId,
					'is_primary'  => 1,
					'created_at'  => (string) ( $row['created_at'] ?: $now ),
				),
				array( '%d', '%s', '%d', '%d', '%d', '%s' )
			);
			$wpdb->update( $leads, array( 'assigned_user_id' => $userId ), array( 'id' => $leadId ), array( '%d' ), array( '%d' ) );
		}

		$jobRows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,lead_id,assigned_user_id,created_by,created_at FROM %i WHERE company_id=1 ORDER BY id ASC",
				$jobs
			),
			ARRAY_A
		);
		foreach ( is_array( $jobRows ) ? $jobRows : array() as $row ) {
			$jobId = (int) $row['id'];
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE company_id=1 AND entity_type='job' AND entity_id=%d",
					$responsibilities,
					$jobId
				)
			);
			if ( $exists > 0 ) {
				continue;
			}

			$userIds = array();
			if ( (int) ( $row['lead_id'] ?? 0 ) > 0 ) {
				$userIds = array_map(
					'intval',
					$wpdb->get_col(
						$wpdb->prepare(
							"SELECT user_id FROM %i WHERE company_id=1 AND entity_type='lead' AND entity_id=%d ORDER BY is_primary DESC,id ASC",
							$responsibilities,
							(int) $row['lead_id']
						)
					) ?: array()
				);
			}
			if ( $userIds === array() ) {
				$userId = (int) ( $row['assigned_user_id'] ?? 0 );
				if ( $userId < 1 ) {
					$userId = (int) ( $row['created_by'] ?? 0 );
				}
				if ( $userId < 1 ) {
					$userId = $defaultUserId;
				}
				if ( $userId > 0 ) {
					$userIds[] = $userId;
				}
			}

			$primary = (int) ( $userIds[0] ?? 0 );
			foreach ( array_values( array_unique( array_filter( $userIds ) ) ) as $index => $userId ) {
				$wpdb->insert(
					$responsibilities,
					array(
						'company_id'  => 1,
						'entity_type' => 'job',
						'entity_id'   => $jobId,
						'user_id'     => (int) $userId,
						'is_primary'  => $index === 0 ? 1 : 0,
						'created_at'  => (string) ( $row['created_at'] ?: $now ),
					),
					array( '%d', '%s', '%d', '%d', '%d', '%s' )
				);
			}
			if ( $primary > 0 ) {
				$wpdb->update( $jobs, array( 'assigned_user_id' => $primary ), array( 'id' => $jobId ), array( '%d' ), array( '%d' ) );
			}
		}

		$contacts = $wpdb->prefix . 'nimble_ltc_contacts';
		$customerRows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE company_id=1 AND status='customer' ORDER BY id ASC",
				$contacts
			),
			ARRAY_A
		);
		foreach ( is_array( $customerRows ) ? $customerRows : array() as $customerRow ) {
			$contactId = (int) $customerRow['id'];
			$directExists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE company_id=1 AND entity_type='contact' AND entity_id=%d",
					$responsibilities,
					$contactId
				)
			);
			if ( $directExists > 0 ) {
				continue;
			}

			$userIds = array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT r.user_id
						 FROM %i r
						 LEFT JOIN %i l ON r.entity_type='lead' AND l.id=r.entity_id AND l.company_id=r.company_id
						 LEFT JOIN %i j ON r.entity_type='job' AND j.id=r.entity_id AND j.company_id=r.company_id
						 WHERE r.company_id=1
						   AND ((r.entity_type='lead' AND l.contact_id=%d) OR (r.entity_type='job' AND j.contact_id=%d))
						 ORDER BY r.is_primary DESC,r.id ASC",
						$responsibilities,
						$leads,
						$jobs,
						$contactId,
						$contactId
					)
				) ?: array()
			);
			if ( $userIds === array() && $defaultUserId > 0 ) {
				$userIds[] = $defaultUserId;
			}
			foreach ( array_values( array_unique( array_filter( $userIds ) ) ) as $index => $userId ) {
				$wpdb->insert(
					$responsibilities,
					array(
						'company_id'  => 1,
						'entity_type' => 'contact',
						'entity_id'   => $contactId,
						'user_id'     => (int) $userId,
						'is_primary'  => $index === 0 ? 1 : 0,
						'created_at'  => $now,
					),
					array( '%d', '%s', '%d', '%d', '%d', '%s' )
				);
			}
		}
	}

	private static function installSchema(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$prefix  = $wpdb->prefix . 'nimble_ltc_';

		$queries = array();

		$queries[] = "CREATE TABLE {$prefix}contacts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            status varchar(30) NOT NULL DEFAULT 'prospect',
            engagement_status varchar(20) NOT NULL DEFAULT 'active',
            excluded_from_figures tinyint(1) NOT NULL DEFAULT 0,
            pii_cipher longtext NOT NULL,
            email_bidx char(64) DEFAULT NULL,
            phone_bidx char(64) DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY email_bidx (email_bidx),
            KEY phone_bidx (phone_bidx),
            KEY company_status (company_id,status),
            KEY company_status_updated (company_id,status,updated_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}leads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            contact_id bigint(20) unsigned NOT NULL,
            status varchar(40) NOT NULL DEFAULT 'new',
            source varchar(80) NOT NULL DEFAULT 'Manual',
            medium varchar(80) DEFAULT NULL,
            campaign varchar(190) DEFAULT NULL,
            external_ref char(64) DEFAULT NULL,
            intake_received_at datetime DEFAULT NULL,
            assigned_user_id bigint(20) unsigned DEFAULT NULL,
            next_action_at datetime DEFAULT NULL,
            details_cipher longtext NOT NULL,
            won_at datetime DEFAULT NULL,
            lost_at datetime DEFAULT NULL,
            archived_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY external_ref (external_ref),
            KEY contact_id (contact_id),
            KEY company_status (company_id,status),
            KEY company_status_created (company_id,status,created_at),
            KEY company_status_next (company_id,status,next_action_at),
            KEY company_won (company_id,won_at),
            KEY company_archived (company_id,archived_at),
            KEY assigned_user_id (assigned_user_id),
            KEY next_action_at (next_action_at),
            KEY source_campaign (source,campaign)
        ) {$charset};";

		/*
		 * Access grants are deliberately NOT the responsibilities table.
		 *
		 * Responsibility says who is working on something and is written by
		 * ordinary product code from the request body - responsible_user_ids on
		 * a job or an enquiry. Authorisation must not be writable from there:
		 * sharing one table would let anyone who can name themselves as
		 * responsible for a customer grant themselves that customer. Only the
		 * access controller writes here.
		 */
		$queries[] = "CREATE TABLE {$prefix}access_grants (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            user_id bigint(20) unsigned NOT NULL,
            entity_type varchar(20) NOT NULL,
            entity_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY company_user_entity (company_id,user_id,entity_type,entity_id),
            KEY user_lookup (company_id,user_id,entity_type)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}responsibilities (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            entity_type varchar(20) NOT NULL,
            entity_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            is_primary tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY company_entity_user (company_id,entity_type,entity_id,user_id),
            KEY entity_lookup (company_id,entity_type,entity_id,is_primary),
            KEY user_entity (company_id,user_id,entity_type,entity_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}lead_actions (
	            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	            public_id char(36) NOT NULL,
	            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
	            lead_id bigint(20) unsigned NOT NULL,
	            action_type varchar(40) NOT NULL DEFAULT 'followup',
	            details_cipher longtext DEFAULT NULL,
	            scheduled_at datetime DEFAULT NULL,
	            completed_at datetime DEFAULT NULL,
	            completed_by bigint(20) unsigned DEFAULT NULL,
	            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
	            updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
	            source_event_id bigint(20) unsigned DEFAULT NULL,
	            created_at datetime NOT NULL,
	            updated_at datetime NOT NULL,
	            PRIMARY KEY  (id),
	            UNIQUE KEY public_id (public_id),
	            UNIQUE KEY source_event_id (source_event_id),
	            KEY lead_created (lead_id,created_at),
	            KEY lead_pending (lead_id,completed_at,scheduled_at),
	            KEY company_scheduled (company_id,completed_at,scheduled_at)
	        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            entity_type varchar(30) NOT NULL,
            entity_id bigint(20) unsigned NOT NULL,
            event_type varchar(60) NOT NULL,
            payload_cipher longtext DEFAULT NULL,
            actor_user_id bigint(20) unsigned DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY entity_timeline (entity_type,entity_id,created_at),
            KEY company_event (company_id,event_type)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}mileage_records (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            mileage_trip_id bigint(20) unsigned NOT NULL,
            context_type varchar(20) NOT NULL,
            context_public_id char(36) NOT NULL,
            job_id bigint(20) unsigned DEFAULT NULL,
            lead_id bigint(20) unsigned DEFAULT NULL,
            contact_id bigint(20) unsigned DEFAULT NULL,
            employee_user_id bigint(20) unsigned NOT NULL,
            distance_m bigint(20) unsigned NOT NULL DEFAULT 0,
            classification varchar(30) NOT NULL DEFAULT 'unclassified',
            reimbursement_amount decimal(12,2) NOT NULL DEFAULT 0.00,
            reimbursement_currency char(3) NOT NULL DEFAULT 'DKK',
            purpose varchar(255) DEFAULT NULL,
            started_at datetime DEFAULT NULL,
            ended_at datetime DEFAULT NULL,
            snapshot_hash char(64) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY company_trip (company_id,mileage_trip_id),
            KEY context_lookup (company_id,context_type,context_public_id),
            KEY job_id (job_id),
            KEY lead_id (lead_id),
            KEY contact_id (contact_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}quotes (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            lead_id bigint(20) unsigned DEFAULT NULL,
            contact_id bigint(20) unsigned NOT NULL,
            job_id bigint(20) unsigned DEFAULT NULL,
            parent_quote_id bigint(20) unsigned DEFAULT NULL,
            revision_no int(10) unsigned NOT NULL DEFAULT 1,
            quote_number varchar(60) DEFAULT NULL,
            status varchar(40) NOT NULL DEFAULT 'draft',
            currency char(3) NOT NULL DEFAULT 'EUR',
            subtotal_minor bigint(20) NOT NULL DEFAULT 0,
            vat_minor bigint(20) NOT NULL DEFAULT 0,
            total_minor bigint(20) NOT NULL DEFAULT 0,
            snapshot_cipher longtext NOT NULL,
            valid_until date DEFAULT NULL,
            sent_at datetime DEFAULT NULL,
            accepted_at datetime DEFAULT NULL,
            rejected_at datetime DEFAULT NULL,
            expired_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY quote_number (quote_number),
            KEY lead_id (lead_id),
            KEY contact_id (contact_id),
            KEY job_id (job_id),
            KEY parent_quote_id (parent_quote_id),
            KEY company_status (company_id,status),
            KEY company_status_created (company_id,status,created_at),
            KEY company_status_valid (company_id,status,valid_until)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}quote_documents (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            quote_id bigint(20) unsigned NOT NULL,
            filename varchar(190) NOT NULL,
            storage_name varchar(190) NOT NULL,
            mime_type varchar(120) NOT NULL,
            size_bytes bigint(20) unsigned NOT NULL,
            include_on_send tinyint(1) NOT NULL DEFAULT 1,
            uploaded_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY storage_name (storage_name),
            KEY quote_id (quote_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}documents (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            lead_id bigint(20) unsigned DEFAULT NULL,
            contact_id bigint(20) unsigned DEFAULT NULL,
            kind varchar(20) NOT NULL DEFAULT 'other',
            filename varchar(190) NOT NULL,
            storage_name varchar(190) NOT NULL,
            mime_type varchar(120) NOT NULL,
            size_bytes bigint(20) unsigned NOT NULL,
            uploaded_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY document_storage_name (storage_name),
            KEY lead_id (lead_id),
            KEY contact_id (contact_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            lead_id bigint(20) unsigned DEFAULT NULL,
            quote_id bigint(20) unsigned DEFAULT NULL,
            contact_id bigint(20) unsigned NOT NULL,
            job_number varchar(60) DEFAULT NULL,
            status varchar(40) NOT NULL DEFAULT 'planned',
            priority varchar(20) NOT NULL DEFAULT 'normal',
            assigned_user_id bigint(20) unsigned DEFAULT NULL,
            due_at datetime DEFAULT NULL,
            estimated_minutes int(10) unsigned NOT NULL DEFAULT 0,
            actual_minutes int(10) unsigned NOT NULL DEFAULT 0,
            budget_minor bigint(20) NOT NULL DEFAULT 0,
            hourly_rate_minor bigint(20) NOT NULL DEFAULT 0,
            details_cipher longtext NOT NULL,
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY job_number (job_number),
            KEY lead_id (lead_id),
            KEY quote_id (quote_id),
            KEY contact_id (contact_id),
            KEY assigned_user_id (assigned_user_id),
            KEY due_at (due_at),
            KEY company_status (company_id,status),
            KEY company_status_due (company_id,status,due_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}job_visits (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            job_id bigint(20) unsigned NOT NULL,
            visit_number int(10) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'planned',
            scheduled_at datetime DEFAULT NULL,
            performed_at datetime DEFAULT NULL,
            performed_by bigint(20) unsigned DEFAULT NULL,
            duration_minutes int(10) unsigned NOT NULL DEFAULT 0,
            details_cipher longtext NOT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY job_order (job_id,visit_number),
            KEY job_status (job_id,status),
            KEY company_scheduled (company_id,status,scheduled_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}invoices (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            contact_id bigint(20) unsigned NOT NULL,
            lead_id bigint(20) unsigned DEFAULT NULL,
            job_id bigint(20) unsigned DEFAULT NULL,
            quote_id bigint(20) unsigned DEFAULT NULL,
            provider varchar(40) DEFAULT NULL,
            provider_invoice_id varchar(190) DEFAULT NULL,
            invoice_number varchar(60) DEFAULT NULL,
            idempotency_key char(64) NOT NULL,
            status varchar(40) NOT NULL DEFAULT 'draft',
            currency char(3) NOT NULL DEFAULT 'EUR',
            subtotal_minor bigint(20) NOT NULL DEFAULT 0,
            vat_minor bigint(20) NOT NULL DEFAULT 0,
            total_minor bigint(20) NOT NULL DEFAULT 0,
            due_date date DEFAULT NULL,
            snapshot_cipher longtext NOT NULL,
            booked_at datetime DEFAULT NULL,
            sent_at datetime DEFAULT NULL,
            paid_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY idempotency_key (idempotency_key),
            UNIQUE KEY company_invoice_number (company_id,invoice_number),
            KEY provider_invoice (provider,provider_invoice_id),
            KEY contact_id (contact_id),
            KEY lead_id (lead_id),
            KEY job_id (job_id),
            KEY quote_id (quote_id),
            KEY company_status (company_id,status),
            KEY company_status_due (company_id,status,due_date),
            KEY company_status_created (company_id,status,created_at),
            KEY company_status_paid (company_id,status,paid_at),
            KEY company_booked (company_id,booked_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}payments (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            invoice_id bigint(20) unsigned NOT NULL,
            idempotency_key char(64) NOT NULL,
            method varchar(40) NOT NULL DEFAULT 'unknown',
            provider varchar(60) DEFAULT NULL,
            source varchar(40) NOT NULL DEFAULT 'system',
            gross_minor bigint(20) NOT NULL DEFAULT 0,
            fee_minor bigint(20) DEFAULT NULL,
            net_minor bigint(20) DEFAULT NULL,
            currency char(3) NOT NULL DEFAULT 'EUR',
            external_transaction_id varchar(190) DEFAULT NULL,
            paid_at datetime NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY company_idempotency (company_id,idempotency_key),
            KEY invoice_id (invoice_id),
            KEY company_paid (company_id,paid_at),
            KEY company_method_paid (company_id,method,paid_at),
            KEY provider_transaction (provider,external_transaction_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}sessions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            selector_hash char(64) NOT NULL,
            verifier_hash varchar(255) NOT NULL,
            csrf_hash char(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            expires_at datetime NOT NULL,
            last_seen_at datetime NOT NULL,
            revoked_at datetime DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY selector_hash (selector_hash),
            KEY user_active (user_id,revoked_at,expires_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}audit_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) DEFAULT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            actor_user_id bigint(20) unsigned DEFAULT NULL,
            action varchar(80) NOT NULL,
            entity_type varchar(30) DEFAULT NULL,
            entity_id bigint(20) unsigned DEFAULT NULL,
            entity_public_id char(36) DEFAULT NULL,
            result varchar(20) NOT NULL DEFAULT 'success',
            metadata_cipher longtext DEFAULT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY entity_audit (entity_type,entity_id,created_at),
            KEY entity_public_audit (entity_type,entity_public_id,created_at),
            KEY actor_created (actor_user_id,created_at),
            KEY company_action (company_id,action)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}calendar_events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            title varchar(190) NOT NULL,
            event_type varchar(40) NOT NULL DEFAULT 'meeting',
            color varchar(7) NOT NULL DEFAULT '#2f6fed',
            starts_at datetime NOT NULL,
            ends_at datetime NOT NULL,
            all_day tinyint(1) NOT NULL DEFAULT 0,
            assigned_user_id bigint(20) unsigned DEFAULT NULL,
            entity_type varchar(30) DEFAULT NULL,
            entity_public_id char(36) DEFAULT NULL,
            recurrence varchar(30) NOT NULL DEFAULT 'none',
            recurrence_until date DEFAULT NULL,
            reminder_minutes int(10) unsigned DEFAULT NULL,
            details_cipher longtext NOT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY company_range (company_id,starts_at,ends_at),
            KEY assigned_user_id (assigned_user_id),
            KEY entity_link (entity_type,entity_public_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}notification_reads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            user_id bigint(20) unsigned NOT NULL,
            notification_key char(64) NOT NULL,
            read_at datetime NOT NULL,
            dismissed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY user_notification (user_id,notification_key),
            KEY company_user (company_id,user_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}review_requests (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            contact_id bigint(20) unsigned NOT NULL,
            job_id bigint(20) unsigned DEFAULT NULL,
            invoice_id bigint(20) unsigned DEFAULT NULL,
            status varchar(30) NOT NULL DEFAULT 'draft',
            channel varchar(20) NOT NULL DEFAULT 'email',
            recipient_cipher longtext NOT NULL,
            subject_cipher longtext NOT NULL,
            message_cipher longtext NOT NULL,
            review_url varchar(500) NOT NULL DEFAULT '',
            sender_email varchar(190) DEFAULT NULL,
            rating tinyint(3) unsigned DEFAULT NULL,
            sent_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY contact_id (contact_id),
            KEY job_id (job_id),
            KEY invoice_id (invoice_id),
            KEY company_status (company_id,status),
            KEY sent_at (sent_at)
        ) {$charset};";

		/*
		 * What left the building on a channel that costs money per message.
		 *
		 * The number is kept as a blind index and never in clear text, and the
		 * message body is not stored at all - only which template was used and the
		 * values put into it, encrypted. idempotency_key is unique: a hook that
		 * fires twice cannot send twice, and that is the whole point of the row.
		 */
		$queries[] = "CREATE TABLE {$prefix}outbound_messages (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            channel varchar(20) NOT NULL DEFAULT 'sms',
            contact_id bigint(20) unsigned NOT NULL,
            entity_type varchar(20) NOT NULL DEFAULT '',
            entity_id bigint(20) unsigned DEFAULT NULL,
            template varchar(40) NOT NULL,
            recipient_bidx char(64) NOT NULL,
            values_cipher longtext NOT NULL,
            provider varchar(40) NOT NULL DEFAULT '',
            provider_message_id varchar(190) DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            error_code varchar(60) DEFAULT NULL,
            segments tinyint(3) unsigned NOT NULL DEFAULT 0,
            idempotency_key char(64) NOT NULL,
            created_at datetime NOT NULL,
            sent_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY contact_id (contact_id),
            KEY entity (entity_type,entity_id),
            KEY company_status (company_id,status),
            KEY template_created (template,created_at)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}accounting_exports (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            invoice_id bigint(20) unsigned NOT NULL,
            provider varchar(40) NOT NULL DEFAULT 'dinero',
            status varchar(30) NOT NULL DEFAULT 'pending',
            idempotency_key char(64) NOT NULL,
            external_id varchar(190) DEFAULT NULL,
            attempt_count int(10) unsigned NOT NULL DEFAULT 0,
            last_error varchar(500) DEFAULT NULL,
            requested_by bigint(20) unsigned NOT NULL,
            requested_at datetime NOT NULL,
            synced_at datetime DEFAULT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY invoice_provider (invoice_id,provider),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY company_status (company_id,status),
            KEY external_id (external_id)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}price_catalog_items (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            category varchar(191) NOT NULL DEFAULT '',
            name varchar(191) NOT NULL,
            unit varchar(32) NOT NULL DEFAULT '',
            unit_price_minor bigint(20) NOT NULL DEFAULT 0,
            flags varchar(191) DEFAULT NULL,
            sort_order int(10) NOT NULL DEFAULT 0,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            KEY company_active (company_id,is_active,sort_order),
            KEY company_category (company_id,category,sort_order)
        ) {$charset};";

		$queries[] = "CREATE TABLE {$prefix}receipts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            public_id char(36) NOT NULL,
            company_id bigint(20) unsigned NOT NULL DEFAULT 1,
            receipt_year smallint(4) unsigned NOT NULL,
            receipt_month tinyint(2) unsigned NOT NULL,
            display_name varchar(190) NOT NULL DEFAULT '',
            original_name varchar(190) NOT NULL,
            mime_type varchar(80) NOT NULL,
            file_size bigint(20) unsigned NOT NULL,
            storage_name varchar(190) NOT NULL,
            status varchar(30) NOT NULL DEFAULT 'inbox',
            dinero_external_id varchar(190) DEFAULT NULL,
            last_error varchar(500) DEFAULT NULL,
            uploaded_by bigint(20) unsigned NOT NULL,
            uploaded_at datetime NOT NULL,
            transferred_by bigint(20) unsigned DEFAULT NULL,
            transferred_at datetime DEFAULT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY public_id (public_id),
            UNIQUE KEY storage_name (storage_name),
            KEY company_month (company_id,receipt_year,receipt_month),
            KEY company_status (company_id,status),
            KEY company_uploaded (company_id,uploaded_at)
        ) {$charset};";

		foreach ( $queries as $query ) {
			dbDelta( $query );
		}

		self::migrateLegacyLeadActions();
		self::migrateLegacyNextActionDates();
		self::synchronizeExistingLeadActionState();
		self::migrateResponsibilities();

		// Repair legacy phase-1 rows created without an explicit status.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'new' WHERE status IS NULL OR TRIM(status) = ''",
				$prefix . 'leads'
			)
		);

		// A contact becomes a customer permanently when at least one lead is won.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i c
             INNER JOIN %i l ON l.contact_id = c.id AND l.company_id = c.company_id
             SET c.status = 'customer', c.updated_at = GREATEST(c.updated_at, l.updated_at)
             WHERE c.company_id = 1 AND l.status = 'won' AND c.status <> 'customer'",
				$prefix . 'contacts',
				$prefix . 'leads'
			)
		);

		// A contact with an invoice is also an established customer, even when the invoice was created before 0.8.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i c
             INNER JOIN %i i ON i.contact_id = c.id AND i.company_id = c.company_id
             SET c.status = 'customer', c.updated_at = GREATEST(c.updated_at, i.updated_at)
             WHERE c.company_id = 1 AND i.status IN ('finalized','booked','sent','paid') AND c.status <> 'customer'",
				$prefix . 'contacts',
				$prefix . 'invoices'
			)
		);

		// Normalize the earlier internal label "booked" to the user-facing lifecycle state "finalized".
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'finalized' WHERE status = 'booked'",
				$prefix . 'invoices'
			)
		);

		// Normalize the earlier quote outcome labels to the Lead to Cash won/lost terminology.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'won' WHERE status = 'accepted'",
				$prefix . 'quotes'
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'lost' WHERE status = 'rejected'",
				$prefix . 'quotes'
			)
		);
	}

}
