<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Admin;

use NimblePlugins\LeadToCash\Services\CompanySettings;
use NimblePlugins\LeadToCash\Services\Crypto;

final class AdminPage {

	public function register(): void {
		add_submenu_page( 'nimbleplugins-lead-to-cash', __( 'Overview', 'nimble-lead-to-cash' ), __( 'Overview', 'nimble-lead-to-cash' ), 'nimble_ltc_manage', 'nimbleplugins-lead-to-cash', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'nimble_ltc_manage' ) ) {
			wp_die( esc_html__( 'Access denied.', 'nimble-lead-to-cash' ) );
		}
		$settings = new CompanySettings();
		$saved    = false;
		if ( isset( $_POST['nimble_ltc_save_profile'] ) ) {
			check_admin_referer( 'nimble_ltc_save_profile', 'nimble_ltc_nonce' );
			$raw = isset( $_POST['nimble_ltc_settings'] ) && is_array( $_POST['nimble_ltc_settings'] )
				? map_deep( wp_unslash( $_POST['nimble_ltc_settings'] ), 'sanitize_text_field' )
				: array();
			$settings->save( $raw );
			update_option( 'nimble_ltc_delete_data_on_uninstall', ! empty( $raw['delete_data_on_uninstall'] ), false );
			update_option( 'nimble_ltc_hide_faq', ! empty( $raw['hide_faq'] ), false );
			$saved = true;
		}

		$crypto     = new Crypto();
		$key_notice = '';
		if ( isset( $_POST['nimble_ltc_forget_db_key'] ) ) {
			check_admin_referer( 'nimble_ltc_forget_db_key', 'nimble_ltc_key_nonce' );
			$key_notice = $crypto->forgetDatabaseKey() ? 'removed' : 'refused';
		}
		$key_source = $crypto->keySource();
		$company = $settings->get();
		?>
		<div class="wrap nimble-ltc-admin-page">
			<h1><?php esc_html_e( 'Lead to Cash by NimblePlugins', 'nimble-lead-to-cash' ); ?></h1>
			<p><?php esc_html_e( 'A private sales pipeline inside WordPress. Your operational data stays on this site.', 'nimble-lead-to-cash' ); ?></p>
			<?php
			if ( $saved ) :
				?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'nimble-lead-to-cash' ); ?></p></div><?php endif; ?>
			<div class="nimble-ltc-hero"><div><h2><?php esc_html_e( 'From enquiry to paid invoice', 'nimble-lead-to-cash' ); ?></h2><p><?php esc_html_e( 'Free includes enquiries, customers, quotes, jobs, invoices, reports, an audit log and data export.', 'nimble-lead-to-cash' ); ?></p><a class="button button-primary" href="<?php echo esc_url( home_url( '/' . NIMBLE_LTC_APP_SLUG . '/' ) ); ?>"><?php esc_html_e( 'Open Lead to Cash', 'nimble-lead-to-cash' ); ?></a></div></div>
			<form method="post" style="max-width:760px">
				<?php wp_nonce_field( 'nimble_ltc_save_profile', 'nimble_ltc_nonce' ); ?>
				<h2><?php esc_html_e( 'Language and economic profile', 'nimble-lead-to-cash' ); ?></h2>
				<p><?php esc_html_e( 'Selecting Danish applies Danish defaults for DKK, 25% VAT, CVR and Danish document numbering. Existing documents keep their saved values.', 'nimble-lead-to-cash' ); ?></p>
				<table class="form-table" role="presentation">
					<tr><th><label for="nimble-ltc-admin-locale"><?php esc_html_e( 'Backend language', 'nimble-lead-to-cash' ); ?></label></th><td><select id="nimble-ltc-admin-locale" name="nimble_ltc_settings[admin_locale]"><option value="auto" <?php selected( $company['admin_locale'] ?? 'auto', 'auto' ); ?>><?php esc_html_e( 'Follow WordPress', 'nimble-lead-to-cash' ); ?></option><option value="en_US" <?php selected( $company['admin_locale'] ?? 'auto', 'en_US' ); ?>>English</option><option value="da_DK" <?php selected( $company['admin_locale'] ?? 'auto', 'da_DK' ); ?>>Dansk</option></select><p class="description"><?php esc_html_e( 'Language of the Lead to Cash admin screens. “Follow WordPress” uses your WordPress language. Each frontend user can still pick their own language.', 'nimble-lead-to-cash' ); ?></p></td></tr>
					<tr><th><label for="nimble-ltc-locale"><?php esc_html_e( 'Business & document language', 'nimble-lead-to-cash' ); ?></label></th><td><select id="nimble-ltc-locale" name="nimble_ltc_settings[locale]"><option value="en_US" <?php selected( $company['locale'], 'en_US' ); ?>>English (International)</option><option value="da_DK" <?php selected( $company['locale'], 'da_DK' ); ?>>Dansk (Danmark)</option></select><p class="description"><?php esc_html_e( 'Language and economic profile for quotes and invoices (currency, VAT, CVR). This is about the documents your customers receive, not the interface.', 'nimble-lead-to-cash' ); ?></p></td></tr>
					<tr id="nimble-ltc-currency-row"><th><label for="nimble-ltc-currency"><?php esc_html_e( 'Currency', 'nimble-lead-to-cash' ); ?></label></th><td><select id="nimble-ltc-currency" name="nimble_ltc_settings[currency]">
					<?php
					foreach ( array( 'EUR', 'USD', 'GBP', 'DKK', 'SEK', 'NOK' ) as $currency ) :
						?>
						<option value="<?php echo esc_attr( $currency ); ?>" <?php selected( $company['currency'], $currency ); ?>><?php echo esc_html( $currency ); ?></option><?php endforeach; ?></select><p id="nimble-ltc-currency-description" class="description"><?php esc_html_e( 'Danish uses DKK. With English, you can choose the currency used for new documents.', 'nimble-lead-to-cash' ); ?></p></td></tr>
					<tr id="nimble-ltc-vat-row"><th><label for="nimble-ltc-vat"><?php esc_html_e( 'Default VAT', 'nimble-lead-to-cash' ); ?></label></th><td><select id="nimble-ltc-vat" name="nimble_ltc_settings[default_vat_rate]">
					<?php
					foreach ( array( 0, 5, 10, 20, 21, 25 ) as $rate ) :
						?>
						<option value="<?php echo esc_attr( (string) $rate ); ?>" <?php selected( (int) $company['default_vat_rate'], $rate ); ?>><?php echo esc_html( (string) $rate ); ?>%</option><?php endforeach; ?></select><p class="description"><?php esc_html_e( 'Danish uses 25% as the default VAT rate. New documents use the selected default.', 'nimble-lead-to-cash' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Current economic profile', 'nimble-lead-to-cash' ); ?></th><td><code id="nimble-ltc-profile-currency"><?php echo esc_html( (string) $company['currency'] ); ?></code> · <span id="nimble-ltc-profile-vat"><?php echo esc_html( (string) (int) $company['default_vat_rate'] ); ?>%</span> · <?php echo esc_html( (string) $company['tax_id_label'] ); ?></td></tr>
					<tr><th><?php esc_html_e( 'Help', 'nimble-lead-to-cash' ); ?></th><td><label><input type="checkbox" name="nimble_ltc_settings[hide_faq]" value="1" <?php checked( (bool) get_option( 'nimble_ltc_hide_faq', false ) ); ?>> <?php esc_html_e( 'Hide the help button in the app.', 'nimble-lead-to-cash' ); ?></label><p class="description"><?php esc_html_e( 'The question-mark button in the corner of the app, and the help articles behind it. With this on, neither the button nor its code is loaded at all.', 'nimble-lead-to-cash' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Uninstall', 'nimble-lead-to-cash' ); ?></th><td><label><input type="checkbox" name="nimble_ltc_settings[delete_data_on_uninstall]" value="1" <?php checked( (bool) get_option( 'nimble_ltc_delete_data_on_uninstall', false ) ); ?>> <?php esc_html_e( 'Permanently delete all Lead to Cash data when the free plugin is uninstalled.', 'nimble-lead-to-cash' ); ?></label><p class="description"><?php esc_html_e( 'Leave this off to preserve customer records. This setting does not affect deactivation.', 'nimble-lead-to-cash' ); ?></p></td></tr>
				</table>
				<p class="submit"><button class="button button-primary" name="nimble_ltc_save_profile"><?php esc_html_e( 'Save settings', 'nimble-lead-to-cash' ); ?></button></p>
			</form>
			<h2><?php esc_html_e( 'Privacy and security', 'nimble-lead-to-cash' ); ?></h2>
			<p><?php echo $crypto->isReady() ? esc_html__( 'Local encryption is ready. WordPress privacy export and erasure tools are registered.', 'nimble-lead-to-cash' ) : esc_html__( 'The local encryption key is not ready.', 'nimble-lead-to-cash' ); ?></p>

			<?php if ( 'removed' === $key_notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The encryption key was removed from the database. It is now only defined in wp-config.php.', 'nimble-lead-to-cash' ); ?></p></div>
			<?php elseif ( 'refused' === $key_notice ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The key was not removed. wp-config.php must define exactly the same key first, otherwise the encrypted data could not be read again.', 'nimble-lead-to-cash' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'constant' === $key_source ) : ?>
				<p><strong><?php esc_html_e( 'Encryption key: defined in wp-config.php.', 'nimble-lead-to-cash' ); ?></strong> <?php esc_html_e( 'This is the recommended setup. The key is not stored in the database, so a database copy on its own cannot decrypt your customer data.', 'nimble-lead-to-cash' ); ?></p>
			<?php elseif ( 'option' === $key_source ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'The encryption key is stored in the database, next to the data it protects.', 'nimble-lead-to-cash' ); ?></strong></p>
					<p><?php esc_html_e( 'That works, but anyone who obtains a copy of the database alone — through a support ticket, a shared dump or a vulnerability in another plugin — obtains both the key and the encrypted customer data. Moving the key into wp-config.php keeps them apart.', 'nimble-lead-to-cash' ); ?></p>
					<p><?php esc_html_e( 'Add this line to wp-config.php, above the line that says "That\'s all, stop editing":', 'nimble-lead-to-cash' ); ?></p>
					<p><textarea class="large-text code" rows="2" readonly onclick="this.select()"><?php echo esc_textarea( "define( 'NIMBLE_LTC_ENCRYPTION_KEY_B64', '" . $crypto->exportableKey() . "' );" ); ?></textarea></p>
					<form method="post">
						<?php wp_nonce_field( 'nimble_ltc_forget_db_key', 'nimble_ltc_key_nonce' ); ?>
						<p>
							<button class="button" name="nimble_ltc_forget_db_key" value="1"><?php esc_html_e( 'I have added it — remove the key from the database', 'nimble-lead-to-cash' ); ?></button>
							<span class="description"><?php esc_html_e( 'This only succeeds once wp-config.php defines the identical key.', 'nimble-lead-to-cash' ); ?></span>
						</p>
					</form>
				</div>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Complete data export', 'nimble-lead-to-cash' ); ?></h2>
			<p><?php esc_html_e( 'Download every record this plugin holds as CSV and JSON, together with uploaded documents.', 'nimble-lead-to-cash' ); ?></p>
			<p><a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=nimble_ltc_complete_export' ), 'nimble_ltc_complete_export' ) ); ?>"><?php esc_html_e( 'Download complete export (ZIP)', 'nimble-lead-to-cash' ); ?></a></p>
		</div>
		<?php
	}
}
