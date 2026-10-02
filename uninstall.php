<?php
/**
 * Remove plugin data when the administrator explicitly opted in.
 *
 * @package NimblePluginsLeadToCash
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Data deletion is deliberately opt-in. Deactivation and normal uninstall
// preserve the customer's records.
if ( true !== (bool) get_option( 'nimble_ltc_delete_data_on_uninstall', false ) ) {
	return;
}

global $wpdb;
$nimble_ltc_tables = array(
	'contacts',
	'leads',
	'lead_actions',
	'access_grants',
	'responsibilities',
	'events',
	'quotes',
	'quote_documents',
	'documents',
	'jobs',
	'invoices',
	'payments',
	'sessions',
	'audit_log',
	'calendar_events',
	'notification_reads',
	'review_requests',
	'accounting_exports',
	'receipts',
);
foreach ( $nimble_ltc_tables as $nimble_ltc_table ) {
	$nimble_ltc_table_name = $wpdb->prefix . 'nimble_ltc_' . $nimble_ltc_table;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $nimble_ltc_table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Required to remove plugin-owned custom tables after explicit opt-in.
}
foreach (
	array(
		'nimble_ltc_company_settings',
		'nimble_ltc_db_version',
		'nimble_ltc_installation_id',
		'nimble_ltc_onboarding_state',
		'nimble_ltc_runtime_version',
		'nimble_ltc_crypto_setup_error',
		'nimble_ltc_encryption_key',
		'nimble_ltc_delete_data_on_uninstall',
		'nimble_ltc_backup_settings',
		'nimble_ltc_document_archive_settings',
		// Licensing moved to Nimble Lead to Cash Pro. These two only exist on sites that
		// ran an earlier version of the free plugin, and are cleaned up here regardless.
		'nimble_ltc_product_key',
		'nimble_ltc_license_cache',
		'nimble_ltc_rebrand_migrated',
	) as $nimble_ltc_option
) {
	delete_option( $nimble_ltc_option );
}
foreach ( array( 'dropbox', 'google_drive', 'onedrive' ) as $nimble_ltc_provider ) {
	delete_transient( 'nimble_ltc_' . $nimble_ltc_provider . '_access_token' );
}
wp_clear_scheduled_hook( 'nimble_ltc_scheduled_backup' );
foreach ( get_users( array( 'fields' => 'ids' ) ) as $nimble_ltc_user_id ) {
	$nimble_ltc_user = get_user_by( 'id', $nimble_ltc_user_id );
	delete_user_meta( $nimble_ltc_user_id, 'nimble_ltc_nav_customers_seen_at' );
	delete_user_meta( $nimble_ltc_user_id, 'nimble_ltc_nav_completed_seen_at' );
	if ( $nimble_ltc_user ) {
		foreach ( array( 'nimble_ltc_access', 'nimble_ltc_manage', 'nimble_ltc_decrypt' ) as $nimble_ltc_capability ) {
			$nimble_ltc_user->remove_cap( $nimble_ltc_capability );
		}
	}
}
remove_role( 'nimble_ltc_operator' );

// Remove plugin-owned private files only after the administrator explicitly
// opted into full deletion before uninstalling.
if ( ! function_exists( 'WP_Filesystem' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
}
global $wp_filesystem;
if ( $wp_filesystem instanceof \WP_Filesystem_Base || WP_Filesystem() ) {
	$nimble_ltc_uploads = wp_upload_dir();

	$nimble_ltc_private_paths = array();
	if ( ! empty( $nimble_ltc_uploads['basedir'] ) ) {
		foreach ( array( 'nimble-ltc-private', 'nimble-ltc-private-receipts', 'nimble-ltc-backups' ) as $nimble_ltc_folder ) {
			$nimble_ltc_private_paths[] = trailingslashit( (string) $nimble_ltc_uploads['basedir'] ) . $nimble_ltc_folder;
		}
	}

	foreach ( array_unique( $nimble_ltc_private_paths ) as $nimble_ltc_private_path ) {
		if ( $wp_filesystem->exists( $nimble_ltc_private_path ) ) {
			$wp_filesystem->delete( $nimble_ltc_private_path, true );
		}
	}
}
