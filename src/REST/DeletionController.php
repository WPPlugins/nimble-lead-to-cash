<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletion endpoints perform authoritative multi-table cleanup on plugin-owned data; caching is not applicable.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Repositories\ContactRepository;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\Crypto;
use NimblePlugins\LeadToCash\Services\PurgeLog;
use NimblePlugins\LeadToCash\Auth\SessionService;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class DeletionController {

	/*
	 * Archiving (LeadRepository::update()'s 'archived' field) is the normal way
	 * to get an enquiry out of the way and is what the UI offers first: nothing
	 * is lost and it can be undone. Deleting an enquiry is still possible, but
	 * only as a deliberate choice: the enquiry row *is* the customer's history,
	 * so removing it leaves the customer record without the enquiry, its
	 * actions and its activity timeline. Linked quotes, jobs, invoices and
	 * mileage records are kept and simply lose their reference to the enquiry.
	 */
	private const ENTITIES = array( 'leads', 'customers', 'quotes', 'jobs', 'invoices', 'reviews' );

	/**
	 * Addresses the administrator has answered for, for the re-check inside the
	 * transaction.
	 *
	 * @var list<string>
	 */
	private array $acknowledged = array();

	public function __construct( private readonly SessionService $sessions ) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/delete/(?P<entity>leads|customers|quotes|jobs|invoices|reviews)/(?P<id>[a-f0-9\-]{36})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'delete' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/purge/invoices/(?P<id>[a-f0-9\-]{36})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'purgeInvoice' ),
				'permission_callback' => array( $this, 'canPurge' ),
			)
		);
	}

	/**
	 * Remove an invoice that never left the building.
	 *
	 * Finalised invoices are kept on purpose - the bookkeeping act requires it,
	 * and the ordinary delete route refuses them. But a system being set up
	 * produces test invoices that must not follow the company into production,
	 * and there is no way back to draft. This is the deliberate exception, and
	 * it is deliberately narrow: only a WordPress administrator may call it, and
	 * an invoice that has been transferred to an accounting system is refused
	 * outright, with no way round it.
	 *
	 * Email is different. Sending a test invoice to your own private address is
	 * the ordinary way to try the system out, and the plugin cannot tell that
	 * address from a customer's - so where it does not recognise a recipient it
	 * names it and asks. The administrator's answer is what allows the removal,
	 * and both the address and the answer are kept in the purge log.
	 */
	public function purgeInvoice( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$publicId = (string) $request['id'];
			$invoice  = $this->assertNeverLeftTheBuilding( $publicId );

			$this->acknowledged = $this->acknowledgedFrom( $request );
			$outstanding        = array_values(
				array_diff( $this->externalRecipients( (int) $invoice['id'] ), $this->acknowledged )
			);
			if ( $outstanding !== array() ) {
				$addresses = implode( ', ', $outstanding );
				return new WP_Error(
					'nimble_ltc_purge_recipients',
					$this->isDanish()
						? sprintf( 'Fakturaen er sendt på mail til %s, som ikke er en af firmaets egne adresser.', $addresses )
						: sprintf( 'The invoice was emailed to %s, which is not one of the company\'s own addresses.', $addresses ),
					array(
						'status'     => 409,
						'recipients' => $outstanding,
					)
				);
			}

			/*
			 * Written before the delete, not after: the row is about to take its
			 * number, its total and its whole event history with it, and this line
			 * is the only thing left behind. Recording a purge that then fails
			 * costs nothing - the number is counted as used either way.
			 */
			$user  = $this->sessions->currentUser();
			$entry = ( new PurgeLog() )->record( $invoice, (int) ( $user?->ID ?? 0 ), $this->acknowledged );

			$this->deleteEntity( 'invoices', $publicId, true );
			return new WP_REST_Response(
				array(
					'deleted' => true,
					'entity'  => 'invoices',
					'purged'  => $entry,
				)
			);
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'nimble_ltc_purge_blocked', $exception->getMessage(), array( 'status' => 409 ) );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_purge_failed', 'The invoice could not be removed.', array( 'status' => 500 ) );
		}
	}

	/**
	 * Throws unless the invoice was never exported to accounting and never emailed.
	 *
	 * @return array<string,mixed> The invoice row, for the purge log.
	 */
	private function assertNeverLeftTheBuilding( string $publicId ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1',
				$prefix . 'invoices',
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'The record was not found.' );
		}
		$id = (int) $row['id'];

		if ( trim( (string) ( $row['provider_invoice_id'] ?? '' ) ) !== '' ) {
			throw new RuntimeException( 'The invoice exists in an accounting system and cannot be removed.' );
		}

		/*
		 * A missing table means the export history cannot be consulted, not that
		 * there is none - so it blocks rather than waves the invoice through.
		 */
		if ( ! $this->tableExists( $prefix . 'accounting_exports' ) ) {
			throw new RuntimeException( 'The accounting history could not be checked, so the invoice cannot be removed.' );
		}

		$exports = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE invoice_id = %d',
				$prefix . 'accounting_exports',
				$id
			)
		);
		if ( $exports > 0 ) {
			throw new RuntimeException( 'The invoice has been transferred to an accounting system and cannot be removed.' );
		}

		return $row;
	}

	/**
	 * Addresses this invoice was emailed to that the plugin does not recognise
	 * as the company's own.
	 *
	 * @return list<string>
	 */
	private function externalRecipients( int $id ): array {
		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';

		$deliveries = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT payload_cipher FROM %i WHERE company_id = 1 AND entity_type = %s AND entity_id = %d AND event_type IN (%s, %s)',
				$prefix . 'events',
				'invoice',
				$id,
				'invoice_email_sent',
				'invoice_email_resent'
			),
			ARRAY_A
		);
		if ( ! is_array( $deliveries ) || $deliveries === array() ) {
			return array();
		}

		$internal = $this->internalAddresses();
		$crypto   = new Crypto();
		$external = array();
		foreach ( $deliveries as $delivery ) {
			$payload   = $crypto->decryptArray( $delivery['payload_cipher'] ?? null );
			$recipient = strtolower( trim( (string) ( is_array( $payload ) ? ( $payload['recipient'] ?? '' ) : '' ) ) );
			if ( $recipient === '' ) {
				// Unreadable is not the same as in-house, and it cannot be named
				// for the administrator to answer for either.
				throw new RuntimeException( 'The invoice has been emailed and the recipient cannot be read, so it cannot be removed.' );
			}
			if ( ! in_array( $recipient, $internal, true ) ) {
				$external[] = $recipient;
			}
		}

		return array_values( array_unique( $external ) );
	}

	/**
	 * The addresses the administrator has answered for in this request.
	 *
	 * @return list<string>
	 */
	private function acknowledgedFrom( WP_REST_Request $request ): array {
		$raw = $request->get_param( 'acknowledged_recipients' );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$addresses = array();
		foreach ( $raw as $value ) {
			$address = strtolower( trim( sanitize_email( (string) $value ) ) );
			if ( $address !== '' ) {
				$addresses[] = $address;
			}
		}

		return array_values( array_unique( $addresses ) );
	}

	/**
	 * Addresses that belong to the company itself: its own, the one it sends
	 * from, the site administrator's, and every user who can sign in to Lead to
	 * Cash. Mail to any of these is testing, not delivery.
	 *
	 * @return list<string>
	 */
	private function internalAddresses(): array {
		$settings  = ( new CompanySettings() )->get();
		$addresses = array(
			(string) ( $settings['email'] ?? '' ),
			(string) ( $settings['sender_email'] ?? '' ),
			(string) get_option( 'admin_email', '' ),
		);

		/*
		 * The administrator asking for the removal, first and by hand: the
		 * capability query below depends on how the capability was granted, and
		 * "I sent the test invoice to myself" is the whole point of this.
		 */
		$current = $this->sessions->currentUser();
		if ( $current && isset( $current->user_email ) ) {
			$addresses[] = (string) $current->user_email;
		}

		foreach ( array( 'nimble_ltc_access', 'nimble_ltc_manage' ) as $capability ) {
			$users = get_users(
				array(
					'capability' => $capability,
					'fields'     => array( 'user_email' ),
				)
			);
			foreach ( is_array( $users ) ? $users : array() as $user ) {
				$addresses[] = (string) ( is_object( $user ) ? ( $user->user_email ?? '' ) : '' );
			}
		}

		// Anyone holding the plugin's own role, however the capability resolves.
		$byRole = get_users(
			array(
				'role'   => 'nimble_ltc_operator',
				'fields' => array( 'user_email' ),
			)
		);
		foreach ( is_array( $byRole ) ? $byRole : array() as $user ) {
			$addresses[] = (string) ( is_object( $user ) ? ( $user->user_email ?? '' ) : '' );
		}

		$normalised = array();
		foreach ( $addresses as $address ) {
			$address = strtolower( trim( $address ) );
			if ( $address !== '' ) {
				$normalised[] = $address;
			}
		}

		return array_values( array_unique( $normalised ) );
	}

	private function isDanish(): bool {
		return ( ( new CompanySettings() )->get()['locale'] ?? 'en_US' ) === 'da_DK';
	}

	/** A WordPress administrator, not merely a user who may change data. */
	public function canPurge( WP_REST_Request $request ): bool|WP_Error {
		$user = $this->sessions->currentUser();
		if ( ! $user ) {
			return SessionService::sessionExpired();
		}
		if ( ! user_can( $user, 'nimble_ltc_manage' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) || ! user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'Only an administrator may remove a finalised invoice.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$entity = sanitize_key( (string) $request['entity'] );
			if ( ! in_array( $entity, self::ENTITIES, true ) ) {
				throw new RuntimeException( 'This record type cannot be deleted.' );
			}
			$this->deleteEntity( $entity, (string) $request['id'] );
			return new WP_REST_Response(
				array(
					'deleted' => true,
					'entity'  => $entity,
				)
			);
		} catch ( RuntimeException $exception ) {
			return new WP_Error( 'nimble_ltc_delete_blocked', $exception->getMessage(), array( 'status' => 409 ) );
		} catch ( Throwable ) {
			return new WP_Error( 'nimble_ltc_delete_failed', 'The record could not be deleted.', array( 'status' => 500 ) );
		}
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();
		if ( ! $user ) {
			return SessionService::sessionExpired();
		}
		if ( ! user_can( $user, 'nimble_ltc_manage' ) || ! user_can( $user, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to delete data.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	/**
	 * The contact plus any historical duplicates that resolve to it.
	 *
	 * @return list<int>
	 */
	private function relatedContactIds( string $publicId, int $fallbackId ): array {
		$ids = ( new ContactRepository( new Crypto() ) )->relatedInternalIdsByPublicId( $publicId );
		return $ids !== array() ? $ids : array( $fallbackId );
	}

	private function tableExists( string $table ): bool {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}

	private function deleteEntity( string $entity, string $publicId, bool $allowRetained = false ): void {
		global $wpdb;
		$prefix = $wpdb->prefix . 'nimble_ltc_';
		$table  = match ( $entity ) {
			'customers' => 'contacts',
			'reviews' => 'review_requests',
			default => $entity,
		};
		$tableName = $prefix . $table;
		$row       = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE public_id = %s AND company_id = 1',
				$tableName,
				$publicId
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			throw new RuntimeException( 'The record was not found.' );
		}
		$id = (int) $row['id'];

		if ( $entity === 'customers' ) {
			foreach ( array(
				'leads'           => 'enquiries',
				'quotes'          => 'quotes',
				'jobs'            => 'jobs',
				'invoices'        => 'invoices',
				'review_requests' => 'reviews',
			) as $related => $label ) {
				$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE contact_id = %d AND company_id = 1', $prefix . $related, $id ) );
				if ( $count > 0 ) {
					throw new RuntimeException(
						sprintf(
							/* translators: %s is the type of related record that must be deleted first. */
							esc_html__( 'The customer has related %s. Delete them first.', 'nimble-lead-to-cash' ),
							esc_html( $label )
						)
					);
				}
			}
		}
		if ( $entity === 'quotes' && (string) $row['status'] !== 'draft' ) {
			throw new RuntimeException( 'Only quote drafts can be deleted. Sent and closed quotes must be retained as history.' );
		}
		if ( $entity === 'invoices' && ! $allowRetained && (string) $row['status'] !== 'draft' ) {
			throw new RuntimeException( 'Only invoice drafts can be deleted. Finalised, sent and paid invoices must be retained.' );
		}

		$wpdb->query( 'START TRANSACTION' );
		/*
		 * Checked again inside the transaction. Between the first check and this
		 * point another request can have emailed the invoice or queued it for
		 * accounting - and the delete below would then remove the very row that
		 * records it.
		 */
		if ( $allowRetained && $entity === 'invoices' ) {
			$this->assertNeverLeftTheBuilding( $publicId );
			if ( array_diff( $this->externalRecipients( $id ), $this->acknowledged ) !== array() ) {
				throw new RuntimeException( 'The invoice was emailed while it was being removed, so it was left in place.' );
			}
		}
		if ( $entity === 'customers' ) {
			$wpdb->delete( $prefix . 'responsibilities', array( 'entity_type' => 'contact', 'entity_id' => $id, 'company_id' => 1 ), array( '%s', '%d', '%d' ) );
			// An access grant outlives nothing: the record it pointed at is gone.
			$wpdb->delete( $prefix . 'access_grants', array( 'entity_type' => 'contact', 'entity_id' => $id, 'company_id' => 1 ), array( '%s', '%d', '%d' ) );
		}
		$quoteStorageNames    = array();
		$documentStorageNames = array();
		if ( in_array( $entity, array( 'leads', 'customers' ), true ) && $this->tableExists( $prefix . 'documents' ) ) {
			/*
			 * Uploaded documents belong to the record; deleting it takes the
			 * files too. A customer card shows the documents of its historical
			 * duplicate contacts as well, so deletion has to cover the same set
			 * - otherwise a file the user saw disappear stays on disk.
			 */
			if ( $entity === 'leads' ) {
				$documentOwnerColumn = 'lead_id';
				$documentOwnerIds    = array( $id );
			} else {
				$documentOwnerColumn = 'contact_id';
				$documentOwnerIds    = $this->relatedContactIds( $publicId, $id );
			}

			$documentPlaceholders = implode( ',', array_fill( 0, count( $documentOwnerIds ), '%d' ) );
			// The placeholder list is built from a count; every value is bound.
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$documentStorageNames = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT storage_name FROM %i WHERE company_id = 1 AND ' . $documentOwnerColumn . ' IN (' . $documentPlaceholders . ')',
					...array_merge( array( $prefix . 'documents' ), $documentOwnerIds )
				)
			);
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM %i WHERE company_id = 1 AND ' . $documentOwnerColumn . ' IN (' . $documentPlaceholders . ')',
					...array_merge( array( $prefix . 'documents' ), $documentOwnerIds )
				)
			);
		}
		try {
			if ( $entity === 'quotes' ) {
				$quoteStorageNames = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT storage_name FROM %i WHERE quote_id = %d AND company_id = 1',
						$prefix . 'quote_documents',
						$id
					)
				);
				$wpdb->update(
					$prefix . 'jobs',
					array( 'quote_id' => null ),
					array(
						'quote_id'   => $id,
						'company_id' => 1,
					),
					array( '%d' ),
					array( '%d', '%d' )
				);
				$wpdb->update(
					$prefix . 'invoices',
					array( 'quote_id' => null ),
					array(
						'quote_id'   => $id,
						'company_id' => 1,
					),
					array( '%d' ),
					array( '%d', '%d' )
				);
				$wpdb->delete(
					$prefix . 'quote_documents',
					array(
						'quote_id'   => $id,
						'company_id' => 1,
					),
					array( '%d', '%d' )
				);
				$this->clearCalendarRelationship( 'quote', $publicId );
				$this->deleteEvents( 'quote', $id );
			} elseif ( $entity === 'jobs' ) {
				$wpdb->delete(
					$prefix . 'responsibilities',
					array( 'entity_type' => 'job', 'entity_id' => $id, 'company_id' => 1 ),
					array( '%s', '%d', '%d' )
				);
				// Visits have no meaning without their job, so they go with it.
				if ( $this->tableExists( $prefix . 'job_visits' ) ) {
					$wpdb->delete(
						$prefix . 'job_visits',
						array( 'job_id' => $id, 'company_id' => 1 ),
						array( '%d', '%d' )
					);
				}
				$wpdb->delete(
					$prefix . 'access_grants',
					array( 'entity_type' => 'job', 'entity_id' => $id, 'company_id' => 1 ),
					array( '%s', '%d', '%d' )
				);
				$wpdb->update(
					$prefix . 'invoices',
					array( 'job_id' => null ),
					array(
						'job_id'     => $id,
						'company_id' => 1,
					),
					array( '%d' ),
					array( '%d', '%d' )
				);
				$wpdb->update(
					$prefix . 'review_requests',
					array( 'job_id' => null ),
					array(
						'job_id'     => $id,
						'company_id' => 1,
					),
					array( '%d' ),
					array( '%d', '%d' )
				);
				$this->clearCalendarRelationship( 'job', $publicId );
				$this->deleteEvents( 'job', $id );
			} elseif ( $entity === 'invoices' ) {
				$wpdb->update(
					$prefix . 'review_requests',
					array( 'invoice_id' => null ),
					array(
						'invoice_id' => $id,
						'company_id' => 1,
					),
					array( '%d' ),
					array( '%d', '%d' )
				);
				$wpdb->delete(
					$prefix . 'accounting_exports',
					array(
						'invoice_id' => $id,
						'company_id' => 1,
					),
					array( '%d', '%d' )
				);
				$this->clearCalendarRelationship( 'invoice', $publicId );
				$this->deleteEvents( 'invoice', $id );
			} elseif ( $entity === 'leads' ) {
				$wpdb->delete(
					$prefix . 'lead_actions',
					array(
						'lead_id'    => $id,
						'company_id' => 1,
					),
					array( '%d', '%d' )
				);
				$wpdb->delete(
					$prefix . 'responsibilities',
					array( 'entity_type' => 'lead', 'entity_id' => $id, 'company_id' => 1 ),
					array( '%s', '%d', '%d' )
				);
				$wpdb->delete(
					$prefix . 'access_grants',
					array( 'entity_type' => 'lead', 'entity_id' => $id, 'company_id' => 1 ),
					array( '%s', '%d', '%d' )
				);
				// Money and work records outlive the enquiry; they only lose the link.
				foreach ( array( 'quotes', 'jobs', 'invoices', 'mileage_records' ) as $related ) {
					if ( ! $this->tableExists( $prefix . $related ) ) {
						continue;
					}
					$wpdb->update(
						$prefix . $related,
						array( 'lead_id' => null ),
						array(
							'lead_id'    => $id,
							'company_id' => 1,
						),
						array( '%d' ),
						array( '%d', '%d' )
					);
				}
				// Mileage rows also carry the enquiry as a context reference
				// ('inquiry' + the enquiry's public id). Clear it rather than leave it
				// pointing at a row that no longer exists; the trip keeps its
				// contact_id, so it stays attached to the customer.
				if ( $this->tableExists( $prefix . 'mileage_records' ) ) {
					$wpdb->update(
						$prefix . 'mileage_records',
						array(
							'context_type'      => '',
							'context_public_id' => '',
						),
						array(
							'context_type'      => 'inquiry',
							'context_public_id' => $publicId,
							'company_id'        => 1,
						),
						array( '%s', '%s' ),
						array( '%s', '%s', '%d' )
					);
				}
				$this->clearCalendarRelationship( 'lead', $publicId );
				$this->deleteEvents( 'lead', $id );
			} elseif ( $entity === 'customers' ) {
				$this->clearCalendarRelationship( 'contact', $publicId );
				$this->deleteEvents( 'contact', $id );
			}

			$deleted = $wpdb->delete(
				$prefix . $table,
				array(
					'id'         => $id,
					'company_id' => 1,
				),
				array( '%d', '%d' )
			);
			if ( $deleted !== 1 ) {
				throw new RuntimeException( 'The record could not be deleted.' );
			}
			$wpdb->query( 'COMMIT' );
			if ( $documentStorageNames !== array() ) {
				$upload = wp_upload_dir();
				foreach ( $documentStorageNames as $storageName ) {
					$path = trailingslashit( (string) $upload['basedir'] ) . 'nimble-ltc-private/documents/' . basename( (string) $storageName );
					if ( is_file( $path ) ) {
						wp_delete_file( $path );
					}
				}
			}
			if ( $quoteStorageNames !== array() ) {
				$upload = wp_upload_dir();
				foreach ( $quoteStorageNames as $storageName ) {
					$path = trailingslashit( (string) $upload['basedir'] ) . 'nimble-ltc-private/quotes/' . basename( (string) $storageName );
					if ( is_file( $path ) ) {
						wp_delete_file( $path );
					}
				}
			}
			/*
			 * Responsibility on a customer is the sum of its enquiries and jobs,
			 * so removing one of them can leave a colleague standing on the
			 * customer with nothing to be responsible for. Recompute once the
			 * deletion is committed.
			 */
			if ( in_array( $entity, array( 'leads', 'jobs' ), true ) && (int) ( $row['contact_id'] ?? 0 ) > 0 ) {
				( new ResponsibilityRepository() )->syncContact( (int) $row['contact_id'] );
			}
		} catch ( Throwable $exception ) {
			$wpdb->query( 'ROLLBACK' );
			throw $exception;
		}
	}

	private function deleteEvents( string $entityType, int $entityId ): void {
		global $wpdb;
		$wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_events',
			array(
				'company_id'  => 1,
				'entity_type' => $entityType,
				'entity_id'   => $entityId,
			),
			array( '%d', '%s', '%d' )
		);
	}

	private function clearCalendarRelationship( string $entityType, string $publicId ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_calendar_events',
			array(
				'entity_type'      => null,
				'entity_public_id' => null,
			),
			array(
				'company_id'       => 1,
				'entity_type'      => $entityType,
				'entity_public_id' => $publicId,
			),
			array( null, null ),
			array( '%d', '%s', '%s' )
		);
	}
}
