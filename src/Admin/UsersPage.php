<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Admin;

use NimblePlugins\LeadToCash\Auth\AccessRole;
use NimblePlugins\LeadToCash\Auth\UserProvisioning;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lead to Cash access management queries plugin-owned access data directly and requires current state.
use WP_User;

final class UsersPage {

	private const CAPS = UserProvisioning::CAPS;

	public function register(): void {
		add_submenu_page(
			'nimbleplugins-lead-to-cash',
			__( 'Users', 'nimble-lead-to-cash' ),
			__( 'Users', 'nimble-lead-to-cash' ),
			'manage_options',
			'nimble-ltc-users',
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'nimble-lead-to-cash' ) );
		}

		$notice = '';
		$error  = '';

		$request_method = isset( $_SERVER['REQUEST_METHOD'] )
			? sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) )
			: '';

		if ( 'post' === $request_method ) {
			check_admin_referer( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' );

			try {
				if ( isset( $_POST['nimble_ltc_create_user'] ) ) {
					$username     = sanitize_user( (string) wp_unslash( $_POST['nimble_ltc_username'] ?? '' ), true );
					$email        = sanitize_email( (string) wp_unslash( $_POST['nimble_ltc_email'] ?? '' ) );
					$display_name = sanitize_text_field( (string) wp_unslash( $_POST['nimble_ltc_display_name'] ?? '' ) );
					$ltc_role     = $this->requestedRole( sanitize_key( wp_unslash( (string) ( $_POST['nimble_ltc_role'] ?? AccessRole::USER ) ) ) );
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passwords must not be transformed; capability and nonce checks run above.
					$password   = (string) wp_unslash( $_POST['nimble_ltc_password'] ?? '' );
					$send_email = isset( $_POST['nimble_ltc_send_email'] ) && '1' === sanitize_key( wp_unslash( (string) $_POST['nimble_ltc_send_email'] ) );
					$notice     = $this->createUser( $username, $email, $display_name, $password, $send_email, $ltc_role );
				} elseif ( isset( $_POST['nimble_ltc_grant_user'] ) ) {
					$user_id  = absint( wp_unslash( (string) ( $_POST['nimble_ltc_existing_user_id'] ?? '0' ) ) );
					$ltc_role = $this->requestedRole( sanitize_key( wp_unslash( (string) ( $_POST['nimble_ltc_role'] ?? AccessRole::USER ) ) ) );
					$notice   = $this->grantExistingUser( $user_id, $ltc_role );
				} elseif ( isset( $_POST['nimble_ltc_change_role'] ) ) {
					$user_id  = absint( wp_unslash( (string) ( $_POST['nimble_ltc_user_id'] ?? '0' ) ) );
					$ltc_role = $this->requestedRole( sanitize_key( wp_unslash( (string) ( $_POST['nimble_ltc_role'] ?? AccessRole::USER ) ) ) );
					$notice   = $this->changeRole( $user_id, $ltc_role );
				} elseif ( isset( $_POST['nimble_ltc_revoke_user'] ) ) {
					$user_id = absint( wp_unslash( (string) ( $_POST['nimble_ltc_user_id'] ?? '0' ) ) );
					$notice  = $this->revokeUser( $user_id );
				} elseif ( isset( $_POST['nimble_ltc_rename_user'] ) ) {
					$user_id  = absint( wp_unslash( (string) ( $_POST['nimble_ltc_user_id'] ?? '0' ) ) );
					$nickname = sanitize_text_field( (string) wp_unslash( $_POST['nimble_ltc_nickname'] ?? '' ) );
					$notice   = $this->renameUser( $user_id, $nickname );
				} elseif ( isset( $_POST['nimble_ltc_reset_user'] ) ) {
					$user_id = absint( wp_unslash( (string) ( $_POST['nimble_ltc_user_id'] ?? '0' ) ) );
					$notice  = $this->sendPasswordReset( $user_id );
				}
			} catch ( \Throwable $exception ) {
				$error = trim( $exception->getMessage() );
				if ( '' === $error ) {
					$error = __( 'The action could not be completed.', 'nimble-lead-to-cash' );
				}
			}
		}

		$ltcUsers = $this->leadToCashUsers();
		$availableUsers = array_values(
			array_filter(
				get_users( array( 'orderby' => 'display_name', 'order' => 'ASC', 'number' => 300 ) ),
				static fn ( WP_User $user ): bool => ! user_can( $user, 'nimble_ltc_access' )
			)
		);
		?>
		<div class="wrap nimble-ltc-admin-page">
			<h1><?php esc_html_e( 'Users', 'nimble-lead-to-cash' ); ?></h1>
			<p><?php esc_html_e( 'Create WordPress users for Lead to Cash, grant access to existing users, or remove Lead to Cash access without deleting the WordPress account.', 'nimble-lead-to-cash' ); ?></p>

			<?php if ( '' !== $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>
			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<div class="nimble-ltc-card">
				<h2 style="margin-top:0"><?php esc_html_e( 'Lead to Cash users', 'nimble-lead-to-cash' ); ?></h2>
				<p class="description" style="margin-top:0"><?php esc_html_e( 'The nickname is the name Lead to Cash shows for this person - on enquiries, jobs, notes, history and the responsible list. Documents that have already been sent keep the name they were written with.', 'nimble-lead-to-cash' ); ?></p>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Username', 'nimble-lead-to-cash' ); ?></th>
							<th style="width:250px"><?php esc_html_e( 'Nickname', 'nimble-lead-to-cash' ); ?></th>
							<th><?php esc_html_e( 'Email', 'nimble-lead-to-cash' ); ?></th>
							<th><?php esc_html_e( 'WordPress role', 'nimble-lead-to-cash' ); ?></th>
							<th style="width:190px"><?php esc_html_e( 'Lead to Cash role', 'nimble-lead-to-cash' ); ?></th>
							<th><?php esc_html_e( 'Lead to Cash access', 'nimble-lead-to-cash' ); ?></th>
							<th style="width:260px"><?php esc_html_e( 'Actions', 'nimble-lead-to-cash' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php if ( empty( $ltcUsers ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'No Lead to Cash users yet.', 'nimble-lead-to-cash' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $ltcUsers as $user ) : ?>
							<tr>
								<td><code><?php echo esc_html( $user->user_login ); ?></code></td>
								<td>
									<form method="post" style="display:flex;gap:6px;padding:0;margin:0;border:0;box-shadow:none">
										<?php wp_nonce_field( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' ); ?>
										<input type="hidden" name="nimble_ltc_user_id" value="<?php echo esc_attr( (string) $user->ID ); ?>">
										<input type="text" name="nimble_ltc_nickname" style="width:160px" value="<?php echo esc_attr( $user->display_name ); ?>" aria-label="<?php esc_attr_e( 'Nickname', 'nimble-lead-to-cash' ); ?>" autocomplete="off">
										<button class="button" type="submit" name="nimble_ltc_rename_user"><?php esc_html_e( 'Save', 'nimble-lead-to-cash' ); ?></button>
									</form>
								</td>
								<td><?php echo esc_html( $user->user_email ); ?></td>
								<td><?php echo esc_html( implode( ', ', $user->roles ) ); ?></td>
								<td>
									<form method="post" style="display:flex;gap:6px;align-items:center;padding:0;margin:0;border:0;box-shadow:none">
										<?php wp_nonce_field( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' ); ?>
										<input type="hidden" name="nimble_ltc_user_id" value="<?php echo esc_attr( (string) $user->ID ); ?>">
										<select name="nimble_ltc_role" aria-label="<?php esc_attr_e( 'Lead to Cash role', 'nimble-lead-to-cash' ); ?>">
											<?php foreach ( AccessRole::choices() as $role_value => $role_label ) : ?>
												<option value="<?php echo esc_attr( $role_value ); ?>" <?php selected( AccessRole::forUser( $user ), $role_value ); ?>><?php echo esc_html( $role_label ); ?></option>
											<?php endforeach; ?>
										</select>
										<button class="button" type="submit" name="nimble_ltc_change_role"><?php esc_html_e( 'Save', 'nimble-lead-to-cash' ); ?></button>
									</form>
								</td>
								<td><span class="nimble-ltc-status"><?php esc_html_e( 'Active', 'nimble-lead-to-cash' ); ?></span></td>
								<td>
									<form method="post" style="display:inline;padding:0;margin:0;border:0;box-shadow:none">
										<?php wp_nonce_field( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' ); ?>
										<input type="hidden" name="nimble_ltc_user_id" value="<?php echo esc_attr( (string) $user->ID ); ?>">
										<button class="button" type="submit" name="nimble_ltc_reset_user"><?php esc_html_e( 'Send password reset', 'nimble-lead-to-cash' ); ?></button>
										<?php if ( get_current_user_id() !== $user->ID ) : ?>
											<button class="button" type="submit" name="nimble_ltc_revoke_user" onclick="return confirm('<?php echo esc_js( __( 'Remove Lead to Cash access for this user?', 'nimble-lead-to-cash' ) ); ?>')"><?php esc_html_e( 'Remove access', 'nimble-lead-to-cash' ); ?></button>
										<?php endif; ?>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
					</tbody>
				</table>
			</div>

			<div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:22px;max-width:1080px">
				<form method="post" class="nimble-ltc-card">
					<?php wp_nonce_field( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' ); ?>
					<h2 style="margin-top:0"><?php esc_html_e( 'Create new user', 'nimble-lead-to-cash' ); ?></h2>
					<p>
						<label for="nimble-ltc-new-username"><strong><?php esc_html_e( 'Username', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<input class="regular-text" id="nimble-ltc-new-username" type="text" name="nimble_ltc_username" required autocomplete="off">
					</p>
					<p>
						<label for="nimble-ltc-new-email"><strong><?php esc_html_e( 'Email', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<input class="regular-text" id="nimble-ltc-new-email" type="email" name="nimble_ltc_email" required autocomplete="off">
					</p>
					<p>
						<label for="nimble-ltc-new-name"><strong><?php esc_html_e( 'Nickname', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<input class="regular-text" id="nimble-ltc-new-name" type="text" name="nimble_ltc_display_name" autocomplete="off">
					</p>
					<p>
						<label for="nimble-ltc-new-role"><strong><?php esc_html_e( 'Lead to Cash role', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<select id="nimble-ltc-new-role" name="nimble_ltc_role">
							<?php foreach ( AccessRole::choices() as $role_value => $role_label ) : ?>
								<option value="<?php echo esc_attr( $role_value ); ?>"><?php echo esc_html( $role_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<br><span class="description"><?php esc_html_e( 'Admin is an internal Lead to Cash role and does not change the WordPress role.', 'nimble-lead-to-cash' ); ?></span>
					</p>
					<p>
						<label for="nimble-ltc-new-password"><strong><?php esc_html_e( 'Password', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<input class="regular-text" id="nimble-ltc-new-password" type="password" name="nimble_ltc_password" autocomplete="new-password">
						<br><span class="description"><?php esc_html_e( 'Leave blank to generate a strong password automatically.', 'nimble-lead-to-cash' ); ?></span>
					</p>
					<p><label><input type="checkbox" name="nimble_ltc_send_email" value="1" checked> <?php esc_html_e( 'Email the user a WordPress password-set/reset link.', 'nimble-lead-to-cash' ); ?></label></p>
					<p class="submit"><button class="button button-primary" type="submit" name="nimble_ltc_create_user"><?php esc_html_e( 'Create Lead to Cash user', 'nimble-lead-to-cash' ); ?></button></p>
				</form>

				<form method="post" class="nimble-ltc-card">
					<?php wp_nonce_field( 'nimble_ltc_users_action', 'nimble_ltc_users_nonce' ); ?>
					<h2 style="margin-top:0"><?php esc_html_e( 'Grant access to existing user', 'nimble-lead-to-cash' ); ?></h2>
					<p><?php esc_html_e( 'Use this when the person already has a WordPress account on this site.', 'nimble-lead-to-cash' ); ?></p>
					<p>
						<select name="nimble_ltc_existing_user_id" style="width:100%;max-width:480px">
							<option value=""><?php esc_html_e( 'Select a WordPress user…', 'nimble-lead-to-cash' ); ?></option>
							<?php foreach ( $availableUsers as $user ) : ?>
								<option value="<?php echo esc_attr( (string) $user->ID ); ?>"><?php echo esc_html( $user->display_name . ' — ' . $user->user_email ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p>
						<label for="nimble-ltc-existing-role"><strong><?php esc_html_e( 'Lead to Cash role', 'nimble-lead-to-cash' ); ?></strong></label><br>
						<select id="nimble-ltc-existing-role" name="nimble_ltc_role">
							<?php foreach ( AccessRole::choices() as $role_value => $role_label ) : ?>
								<option value="<?php echo esc_attr( $role_value ); ?>"><?php echo esc_html( $role_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p class="submit"><button class="button button-primary" type="submit" name="nimble_ltc_grant_user"><?php esc_html_e( 'Grant Lead to Cash access', 'nimble-lead-to-cash' ); ?></button></p>
				</form>
			</div>
		</div>
		<?php
	}

	private function createUser( string $username, string $email, string $display_name, string $password, bool $send_email, string $ltc_role ): string {
		UserProvisioning::create( $username, $email, $display_name, $password, $send_email, $ltc_role );

		return __( 'The Lead to Cash user has been created.', 'nimble-lead-to-cash' );
	}

	private function grantExistingUser( int $user_id, string $ltc_role ): string {
		UserProvisioning::grantExisting( $user_id, $ltc_role );

		return __( 'Lead to Cash access has been granted.', 'nimble-lead-to-cash' );
	}

	private function revokeUser( int $user_id ): string {
		if ( $user_id === get_current_user_id() ) {
			throw new \InvalidArgumentException( esc_html__( 'You cannot remove your own Lead to Cash access from this screen.', 'nimble-lead-to-cash' ) );
		}

		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User ) {
			throw new \InvalidArgumentException( esc_html__( 'The selected user does not exist.', 'nimble-lead-to-cash' ) );
		}
		if ( UserProvisioning::wouldOrphanAdmins( $user, AccessRole::USER ) ) {
			throw new \InvalidArgumentException( esc_html__( 'The last Lead to Cash Admin cannot be removed. Assign another Admin first.', 'nimble-lead-to-cash' ) );
		}

		$user->remove_role( 'nimble_ltc_operator' );
		foreach ( self::CAPS as $capability ) {
			$user->remove_cap( $capability );
		}
		AccessRole::clear( $user );
		// Access that is taken away must not come back by itself if this
		// WordPress account is ever given access again.
		UserProvisioning::forgetGrants( $user );

		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND revoked_at IS NULL',
				$wpdb->prefix . 'nimble_ltc_sessions',
				current_time( 'mysql', true ),
				$user_id
			)
		);

		return __( 'Lead to Cash access has been removed. The WordPress account was not deleted.', 'nimble-lead-to-cash' );
	}

	/**
	 * The nickname is WordPress' display_name, which is what every repository in
	 * the plugin already selects, so changing it here changes the name shown
	 * throughout the app - no plugin-owned copy to keep in sync.
	 */
	private function renameUser( int $user_id, string $nickname ): string {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User ) {
			throw new \InvalidArgumentException( esc_html__( 'The selected user does not exist.', 'nimble-lead-to-cash' ) );
		}

		// This screen only manages Lead to Cash users. The row list already limits
		// the choice, but the id arrives in the request, so it is checked here too -
		// display_name is site-wide, and on multisite get_user_by() reaches accounts
		// that are not members of this site at all.
		if ( ! user_can( $user, 'nimble_ltc_access' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'That user does not have Lead to Cash access.', 'nimble-lead-to-cash' ) );
		}
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			throw new \InvalidArgumentException( esc_html__( 'You are not allowed to edit that user.', 'nimble-lead-to-cash' ) );
		}

		$nickname = trim( $nickname );
		if ( '' === $nickname ) {
			// An empty display name would leave the person nameless in every list.
			$nickname = (string) $user->user_login;
		}

		// wp_update_user() unslashes what it is given, so the value has to go back in
		// slashed or a backslash in the name is eaten.
		$result = wp_update_user(
			array(
				'ID'           => $user->ID,
				'display_name' => wp_slash( $nickname ),
				'nickname'     => wp_slash( $nickname ),
			)
		);
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}

		return __( 'The nickname was updated.', 'nimble-lead-to-cash' );
	}

	private function sendPasswordReset( int $user_id ): string {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User ) {
			throw new \InvalidArgumentException( esc_html__( 'The selected user does not exist.', 'nimble-lead-to-cash' ) );
		}

		$result = retrieve_password( $user->user_login );
		if ( is_wp_error( $result ) ) {
			throw new \RuntimeException( esc_html( $result->get_error_message() ) );
		}

		return __( 'A password reset email has been sent.', 'nimble-lead-to-cash' );
	}

	private function changeRole( int $user_id, string $ltc_role ): string {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof WP_User || ! user_can( $user, 'nimble_ltc_access' ) ) {
			throw new \InvalidArgumentException( esc_html__( 'That user does not have Lead to Cash access.', 'nimble-lead-to-cash' ) );
		}

		UserProvisioning::setRole( $user, $ltc_role );

		return __( 'The Lead to Cash role was updated.', 'nimble-lead-to-cash' );
	}

	private function requestedRole( mixed $value ): string {
		return UserProvisioning::requestedRole( $value );
	}

	/** @return WP_User[] */
	private function leadToCashUsers(): array {
		$users = get_users( array( 'orderby' => 'display_name', 'order' => 'ASC', 'number' => 500 ) );
		return array_values(
			array_filter(
				$users,
				static fn ( WP_User $user ): bool => user_can( $user, 'nimble_ltc_access' )
			)
		);
	}
}
