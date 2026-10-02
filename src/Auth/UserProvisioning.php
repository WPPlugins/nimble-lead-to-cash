<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Auth;

use InvalidArgumentException;
use RuntimeException;
use WP_User;

/**
 * Creating a Lead to Cash user, in one place.
 *
 * Two screens hand out access - the WordPress users page and the access panel
 * inside the app - and they must hand out exactly the same thing. Every time a
 * fact about access has been stated in two places in this plugin, the two
 * copies have drifted, so the capabilities, the WordPress role and the
 * validation live here and nowhere else.
 */
final class UserProvisioning {

	public const CAPS = array( 'nimble_ltc_access', 'nimble_ltc_manage', 'nimble_ltc_decrypt' );

	/**
	 * Create a user from a full set of fields (the WordPress users screen).
	 *
	 * @throws InvalidArgumentException When a field is missing or already taken.
	 * @throws RuntimeException         When WordPress refuses to create the user.
	 */
	public static function create( string $username, string $email, string $displayName, string $password, bool $sendEmail, string $role ): WP_User {
		if ( '' === $username || ! validate_username( $username ) ) {
			throw new InvalidArgumentException( esc_html__( 'Enter a valid username.', 'nimble-lead-to-cash' ) );
		}
		if ( username_exists( $username ) ) {
			throw new InvalidArgumentException( esc_html__( 'That username already exists.', 'nimble-lead-to-cash' ) );
		}
		if ( '' !== $password && strlen( $password ) < 12 ) {
			throw new InvalidArgumentException( esc_html__( 'Use a password of at least 12 characters, or leave it blank to generate one.', 'nimble-lead-to-cash' ) );
		}

		return self::insert( $username, $email, $displayName, $password, $sendEmail, $role, true );
	}

	/**
	 * Invite somebody by email alone (the access panel inside the app).
	 *
	 * No password is ever chosen here: the invitation is the WordPress password
	 * notification, so the person sets their own and the administrator never
	 * handles it. The login name is derived from the address, because an
	 * administrator inviting a consultant has no reason to care what it is.
	 *
	 * @throws InvalidArgumentException When the address is invalid or already known.
	 * @throws RuntimeException         When WordPress refuses to create the user.
	 */
	public static function invite( string $email, string $displayName, string $role ): WP_User {
		// Before loginFor(), which would otherwise derive a login - and run
		// database lookups - from something that is not an address at all.
		self::assertEmailIsFree( $email, false );

		return self::insert( self::loginFor( $email ), $email, $displayName, '', true, $role, false );
	}

	/**
	 * Give an existing WordPress user access.
	 *
	 * @throws InvalidArgumentException When the user does not exist.
	 */
	public static function grantExisting( int $userId, string $role ): WP_User {
		$user = $userId > 0 ? get_user_by( 'id', $userId ) : false;
		if ( ! $user instanceof WP_User ) {
			throw new InvalidArgumentException( esc_html__( 'Select a valid WordPress user.', 'nimble-lead-to-cash' ) );
		}

		self::ensureAccess( $user, $role );

		return $user;
	}

	/**
	 * Move a user to another role, and clean up what the old role left behind.
	 *
	 * Grants only mean anything for a consultant. Leaving them behind when
	 * somebody is promoted would quietly re-narrow them if they were ever moved
	 * back, which is not what an administrator would expect from a role change.
	 *
	 * @throws InvalidArgumentException When this would leave no administrator.
	 */
	public static function setRole( WP_User $user, string $role ): void {
		$role = self::requestedRole( $role );

		if ( self::wouldOrphanAdmins( $user, $role ) ) {
			throw new InvalidArgumentException( esc_html__( 'The last Lead to Cash Admin cannot be given another role. Assign another Admin first.', 'nimble-lead-to-cash' ) );
		}

		AccessRole::set( $user, $role );

		if ( AccessRole::CONSULTANT !== $role ) {
			self::forgetGrants( $user );
			return;
		}

		AccessScope::forget( (int) $user->ID );
	}

	/**
	 * Would this role change leave the installation with no administrator?
	 *
	 * Any move away from Admin counts, not only the move to User: with a third
	 * role in existence, the last administrator could otherwise demote
	 * themselves to consultant and lock the installation out of its own
	 * settings.
	 */
	public static function wouldOrphanAdmins( WP_User $user, string $role ): bool {
		return AccessRole::ADMIN !== $role && AccessRole::isAdmin( $user ) && AccessRole::adminCount() <= 1;
	}

	/**
	 * @throws InvalidArgumentException When the role is invalid, or this would leave no administrator.
	 */
	public static function ensureAccess( WP_User $user, string $role ): void {
		/*
		 * The role first, the capabilities second, and through setRole() rather
		 * than AccessRole::set(): granting access to a user who already has it
		 * is a role change, and the "grant access to an existing user" form
		 * would otherwise be a way around both the last-administrator guard and
		 * the grant cleanup.
		 *
		 * The order matters as much as the call. AccessRole::forUser() still
		 * treats a WordPress administrator who has Lead to Cash access but no
		 * stored role as a Lead to Cash administrator, from before the roles
		 * were stored. Adding the capabilities first would make the guard read
		 * that fallback and refuse the very first grant on a fresh install -
		 * and refuse it after the capabilities were already added.
		 */
		self::setRole( $user, $role );

		if ( ! in_array( 'nimble_ltc_operator', $user->roles, true ) ) {
			$user->add_role( 'nimble_ltc_operator' );
		}
		foreach ( self::CAPS as $capability ) {
			$user->add_cap( $capability );
		}
	}

	/**
	 * Drop everything a consultant was pointed at.
	 *
	 * Access that is taken away must not come back by itself. Re-granting the
	 * same WordPress user access later would otherwise silently restore the
	 * customers and jobs they were removed from.
	 */
	public static function forgetGrants( WP_User|int $user ): void {
		$userId = $user instanceof WP_User ? (int) $user->ID : (int) $user;
		if ( $userId <= 0 ) {
			return;
		}

		foreach ( AccessScope::grants( $userId ) as $existing ) {
			AccessScope::revoke( $userId, (string) $existing['entity_type'], (int) $existing['entity_id'] );
		}

		AccessScope::forget( $userId );
	}

	/**
	 * A role the caller asked for, or a refusal.
	 *
	 * AccessRole::normalize() falls back to the plain user role, which is right
	 * for reading a stored value and wrong for reading a request: a typo in a
	 * form field must not silently hand out a different role than the one the
	 * administrator picked.
	 *
	 * @throws InvalidArgumentException When the value is not one of the roles.
	 */
	public static function requestedRole( mixed $value ): string {
		$role = sanitize_key( (string) wp_unslash( $value ) );
		if ( ! in_array( $role, array( AccessRole::USER, AccessRole::CONSULTANT, AccessRole::ADMIN ), true ) ) {
			throw new InvalidArgumentException( esc_html__( 'Select a valid Lead to Cash role.', 'nimble-lead-to-cash' ) );
		}

		return $role;
	}

	/**
	 * @throws InvalidArgumentException When the address is invalid or already known.
	 * @throws RuntimeException         When WordPress refuses to create the user.
	 */
	private static function insert( string $username, string $email, string $displayName, string $password, bool $sendEmail, string $role, bool $canGrantExisting ): WP_User {
		// Everything that can be refused is refused before wp_insert_user(),
		// so a refusal never leaves a WordPress account behind with no access.
		$role = self::requestedRole( $role );
		self::assertEmailIsFree( $email, $canGrantExisting );

		$name = '' !== $displayName ? $displayName : $username;

		$userId = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_email'   => $email,
				// Both fields, so the nickname set here is the one the WordPress profile
				// shows as well - the rename form on the users page writes both too.
				'display_name' => wp_slash( $name ),
				'nickname'     => wp_slash( $name ),
				'user_pass'    => '' !== $password ? $password : wp_generate_password( 24, true, true ),
				'role'         => 'nimble_ltc_operator',
			)
		);

		if ( is_wp_error( $userId ) ) {
			throw new RuntimeException( esc_html( $userId->get_error_message() ) );
		}

		$user = get_user_by( 'id', (int) $userId );
		if ( ! $user instanceof WP_User ) {
			throw new RuntimeException( esc_html__( 'The user was created but could not be loaded.', 'nimble-lead-to-cash' ) );
		}

		self::ensureAccess( $user, $role );

		if ( $sendEmail ) {
			/*
			 * The account exists by now, so a mail transport that throws must
			 * not turn a completed creation into a reported failure - the
			 * second attempt would only be told the address is taken. The
			 * administrator can send a password reset from the users screen.
			 */
			try {
				wp_send_new_user_notifications( (int) $userId, 'user' );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
		}

		return $user;
	}

	/**
	 * @throws InvalidArgumentException When the address is invalid or already known.
	 */
	private static function assertEmailIsFree( string $email, bool $canGrantExisting ): void {
		if ( ! is_email( $email ) ) {
			throw new InvalidArgumentException( esc_html__( 'Enter a valid email address.', 'nimble-lead-to-cash' ) );
		}
		if ( ! email_exists( $email ) ) {
			return;
		}

		/*
		 * Only the WordPress users screen has a "grant access to an existing
		 * user" form, so only it may point at one. The access panel in the app
		 * would be sending an administrator after a control that is not there.
		 */
		throw new InvalidArgumentException(
			$canGrantExisting
				? esc_html__( 'That email address already belongs to a WordPress user. Use “Grant access to existing user” instead.', 'nimble-lead-to-cash' )
				: esc_html__( 'That email address already belongs to a WordPress user.', 'nimble-lead-to-cash' )
		);
	}

	/**
	 * A free login name derived from an email address.
	 *
	 * @throws InvalidArgumentException When no free, legal variant can be found.
	 */
	private static function loginFor( string $email ): string {
		$base = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base = substr( '' !== $base ? $base : 'ltc', 0, 50 );

		/*
		 * validate_username() as well as username_exists(): a site that bans
		 * reserved logins bans them here too, and wp_insert_user() would
		 * otherwise fail deep inside WordPress and be reported as a fault on
		 * our side rather than as "pick another address".
		 */
		for ( $suffix = 0; $suffix <= 99; $suffix++ ) {
			$candidate = 0 === $suffix ? $base : $base . ( $suffix + 1 );
			if ( validate_username( $candidate ) && ! username_exists( $candidate ) ) {
				return $candidate;
			}
		}

		throw new InvalidArgumentException( esc_html__( 'A login name could not be created for that address. Use another address.', 'nimble-lead-to-cash' ) );
	}
}
