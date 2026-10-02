<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Privacy;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export/erase operations must read authoritative plugin-owned table data and must not serve cached personal data.
use NimblePlugins\LeadToCash\Services\ContactPii;
use NimblePlugins\LeadToCash\Services\Crypto;

final class PrivacyIntegration {

	public function __construct( private readonly Crypto $crypto ) {
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'registerExporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'registerEraser' ) );
		add_action( 'admin_init', array( $this, 'addPolicyText' ) );
	}

	/** @param array<string,mixed> $exporters @return array<string,mixed> */
	public function registerExporter( array $exporters ): array {
		$exporters['nimble-lead-to-cash'] = array(
			'exporter_friendly_name' => __( 'Lead to Cash by NimblePlugins', 'nimble-lead-to-cash' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/** @param array<string,mixed> $erasers @return array<string,mixed> */
	public function registerEraser( array $erasers ): array {
		$erasers['nimble-lead-to-cash'] = array(
			'eraser_friendly_name' => __( 'Lead to Cash by NimblePlugins', 'nimble-lead-to-cash' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/** @return array{data:list<array<string,mixed>>,done:bool} */
	public function export( string $emailAddress, int $page = 1 ): array {
		global $wpdb;
		if ( $page > 1 || ! is_email( $emailAddress ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$index = $this->crypto->blindIndex( $emailAddress, 'email' );
		if ( $index === null ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$prefix   = $wpdb->prefix . 'nimble_ltc_';
		$contacts = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,public_id,status,pii_cipher,created_at,updated_at FROM %i WHERE company_id = 1 AND email_bidx = %s',
				$prefix . 'contacts',
				$index
			),
			ARRAY_A
		);
		$data     = array();
		foreach ( is_array( $contacts ) ? $contacts : array() as $contact ) {
			$pii       = $this->crypto->decryptArray( (string) $contact['pii_cipher'] );
			$data[]    = array(
				'group_id'    => 'nimble-ltc-contacts',
				'group_label' => __( 'Lead to Cash contacts', 'nimble-lead-to-cash' ),
				'item_id'     => 'contact-' . (string) $contact['public_id'],
				'data'        => $this->exportFields(
					$pii + array(
						'status'     => (string) $contact['status'],
						'created_at' => (string) $contact['created_at'],
						'updated_at' => (string) $contact['updated_at'],
					)
				),
			);
			$contactId = (int) $contact['id'];
			$leads     = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id,public_id,status,source,details_cipher,created_at,updated_at FROM %i WHERE company_id = 1 AND contact_id = %d',
					$prefix . 'leads',
					$contactId
				),
				ARRAY_A
			);
			foreach ( is_array( $leads ) ? $leads : array() as $lead ) {
				$details = $this->crypto->decryptArray( (string) $lead['details_cipher'] );
				$data[]  = array(
					'group_id'    => 'nimble-ltc-leads',
					'group_label' => __( 'Lead to Cash enquiries', 'nimble-lead-to-cash' ),
					'item_id'     => 'lead-' . (string) $lead['public_id'],
					'data'        => $this->exportFields(
						$details + array(
							'status'     => (string) $lead['status'],
							'source'     => (string) $lead['source'],
							'created_at' => (string) $lead['created_at'],
							'updated_at' => (string) $lead['updated_at'],
						)
					),
				);

				$actions = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT public_id,action_type,details_cipher,scheduled_at,completed_at,created_at,updated_at FROM %i WHERE company_id = 1 AND lead_id = %d ORDER BY created_at DESC,id DESC',
						$prefix . 'lead_actions',
						(int) $lead['id']
					),
					ARRAY_A
				);
				foreach ( is_array( $actions ) ? $actions : array() as $action ) {
					$actionDetails = $this->crypto->decryptArray( (string) $action['details_cipher'] );
					unset( $action['details_cipher'] );
					$data[] = array(
						'group_id'    => 'nimble-ltc-lead-actions',
						'group_label' => __( 'Lead to Cash enquiry actions', 'nimble-lead-to-cash' ),
						'item_id'     => 'lead-action-' . (string) $action['public_id'],
						'data'        => $this->exportFields( $actionDetails + $action ),
					);
				}
			}
			foreach ( array(
				'quotes'   => __( 'Quotes', 'nimble-lead-to-cash' ),
				'invoices' => __( 'Invoices', 'nimble-lead-to-cash' ),
			) as $table => $label ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT public_id,status,total_minor,currency,created_at FROM %i WHERE company_id = 1 AND contact_id = %d',
						$prefix . $table,
						$contactId
					),
					ARRAY_A
				);
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$data[] = array(
						'group_id'    => 'nimble-ltc-' . $table,
						'group_label' => $label,
						'item_id'     => rtrim( $table, 's' ) . '-' . (string) $row['public_id'],
						'data'        => $this->exportFields( $row ),
					);
				}
			}
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/** @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool} */
	public function erase( string $emailAddress, int $page = 1 ): array {
		global $wpdb;
		if ( $page > 1 || ! is_email( $emailAddress ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$index    = $this->crypto->blindIndex( $emailAddress, 'email' );
		$prefix   = $wpdb->prefix . 'nimble_ltc_';
		$contacts = $index === null ? array() : $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE company_id = 1 AND email_bidx = %s',
				$prefix . 'contacts',
				$index
			),
			ARRAY_A
		);
		$removed  = false;
		$retained = false;
		$messages = array();
		foreach ( is_array( $contacts ) ? $contacts : array() as $contact ) {
			$contactId    = (int) $contact['id'];
			$legalRecords = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE company_id = 1 AND contact_id = %d AND status IN ('finalized','booked','sent','paid')",
					$prefix . 'invoices',
					$contactId
				)
			);
			if ( $legalRecords > 0 ) {
				$retained   = true;
				$messages[] = __( 'Financial records were retained because they may be subject to statutory bookkeeping requirements.', 'nimble-lead-to-cash' );
			}
			$anonymous         = array_fill_keys( ContactPii::fields(), '' );
			$anonymous['name'] = __( 'Anonymised contact', 'nimble-lead-to-cash' );
			$wpdb->update(
				$prefix . 'contacts',
				array(
					'pii_cipher' => $this->crypto->encryptArray( $anonymous ),
					'email_bidx' => null,
					'phone_bidx' => null,
					'updated_at' => current_time( 'mysql', true ),
				),
				array(
					'id'         => $contactId,
					'company_id' => 1,
				),
				array( '%s', null, null, '%s' ),
				array( '%d', '%d' )
			);
			$leads = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id,details_cipher FROM %i WHERE company_id = 1 AND contact_id = %d',
					$prefix . 'leads',
					$contactId
				),
				ARRAY_A
			);
			foreach ( is_array( $leads ) ? $leads : array() as $lead ) {
				$details = $this->crypto->decryptArray( (string) $lead['details_cipher'] );
				foreach ( array( 'description', 'internal_note', 'source_page', 'form_name' ) as $field ) {
					$details[ $field ] = '';
				}
				$wpdb->update(
					$prefix . 'leads',
					array(
						'details_cipher' => $this->crypto->encryptArray( $details ),
						'updated_at'     => current_time( 'mysql', true ),
					),
					array(
						'id'         => (int) $lead['id'],
						'company_id' => 1,
					),
					array( '%s', '%s' ),
					array( '%d', '%d' )
				);
				$wpdb->update(
					$prefix . 'lead_actions',
					array(
						'details_cipher' => $this->crypto->encryptArray( array( 'custom_title' => '', 'note' => '' ) ),
						'updated_at'     => current_time( 'mysql', true ),
					),
					array(
						'company_id' => 1,
						'lead_id'    => (int) $lead['id'],
					),
					array( '%s', '%s' ),
					array( '%d', '%d' )
				);
			}
			$removed = true;
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => array_values( array_unique( $messages ) ),
			'done'           => true,
		);
	}

	public function addPolicyText(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Lead to Cash by NimblePlugins', 'nimble-lead-to-cash' ),
			wp_kses_post(
				'<p>' . __( 'This Website uses Lead to Cash by NimblePlugins to manage enquiries and customers. Contact details, correspondence notes, quotes, invoices and activity history are stored in this WordPress database. Sensitive fields are encrypted locally. Lead to Cash does not contact NimblePlugins and sends no telemetry.', 'nimble-lead-to-cash' ) . '</p>' .
				'<p>' . __( 'The site owner determines retention periods. Financial documents may need to be retained under applicable bookkeeping law. WordPress privacy export and erasure tools include Lead to Cash data.', 'nimble-lead-to-cash' ) . '</p>'
			)
		);
	}

	/** @param array<string,mixed> $values @return list<array{name:string,value:string}> */
	private function exportFields( array $values ): array {
		$fields = array();
		foreach ( $values as $name => $value ) {
			if ( is_scalar( $value ) && (string) $value !== '' ) {
				$fields[] = array(
					'name'  => ucwords( str_replace( '_', ' ', (string) $name ) ),
					'value' => (string) $value,
				);
			}
		}
		return $fields;
	}
}
