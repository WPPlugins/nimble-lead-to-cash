<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Auth;

use WP_User;

/**
 * Lead to Cash authorization role, deliberately independent of WordPress roles.
 *
 * WordPress capabilities continue to decide whether a person may sign in to LTC.
 * This small role layer decides whether an LTC user is an LTC User or LTC Admin.
 */
final class AccessRole {

	public const META_KEY   = 'nimble_ltc_role';
	public const USER       = 'user';
	public const ADMIN      = 'admin';
	public const CONSULTANT = 'consultant';

	/** @return array<string,string> */
	public static function choices(): array {
		return array(
			self::USER       => __( 'User', 'nimble-lead-to-cash' ),
			self::CONSULTANT => __( 'Consultant', 'nimble-lead-to-cash' ),
			self::ADMIN      => __( 'Admin', 'nimble-lead-to-cash' ),
		);
	}

	public static function normalize( string $role ): string {
		$role = sanitize_key( $role );
		return in_array( $role, array( self::ADMIN, self::CONSULTANT ), true ) ? $role : self::USER;
	}

	public static function forUser( WP_User|int $user ): string {
		$user = $user instanceof WP_User ? $user : get_user_by( 'id', $user );
		if ( ! $user instanceof WP_User ) {
			return self::USER;
		}

		$stored = sanitize_key( (string) get_user_meta( $user->ID, self::META_KEY, true ) );
		if ( in_array( $stored, array( self::USER, self::CONSULTANT, self::ADMIN ), true ) ) {
			return $stored;
		}

		/*
		 * Compatibility before/while the one-time migration runs: the old product
		 * treated WordPress administrators as administrators inside LTC.
		 */
		if ( user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'manage_options' ) ) {
			return self::ADMIN;
		}

		return self::USER;
	}

	public static function isAdmin( WP_User|int $user ): bool {
		return self::ADMIN === self::forUser( $user );
	}

	/**
	 * A consultant sees only what has been assigned to them.
	 *
	 * Everything else in the product treats "not an admin" as "an ordinary
	 * colleague who can see the company's work". A consultant is neither: the
	 * default is nothing, and every read has to be narrowed to their grants.
	 * Code that asks isAdmin() to decide what to show must ask this as well.
	 */
	public static function isConsultant( WP_User|int $user ): bool {
		return self::CONSULTANT === self::forUser( $user );
	}

	public static function set( WP_User|int $user, string $role ): void {
		$user = $user instanceof WP_User ? $user : get_user_by( 'id', $user );
		if ( ! $user instanceof WP_User ) {
			return;
		}

		update_user_meta( $user->ID, self::META_KEY, self::normalize( $role ) );
	}

	public static function clear( WP_User|int $user ): void {
		$user = $user instanceof WP_User ? $user : get_user_by( 'id', $user );
		if ( $user instanceof WP_User ) {
			delete_user_meta( $user->ID, self::META_KEY );
		}
	}

	/** @return WP_User[] */
	public static function users(): array {
		$users = get_users( array( 'orderby' => 'ID', 'order' => 'ASC', 'number' => 5000 ) );
		return array_values(
			array_filter(
				$users,
				static fn ( WP_User $user ): bool => user_can( $user, 'nimble_ltc_access' )
			)
		);
	}

	public static function adminCount(): int {
		$count = 0;
		foreach ( self::users() as $user ) {
			if ( self::isAdmin( $user ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * One-time update bridge from the old "WordPress administrator = admin"
	 * behaviour to the explicit LTC role model.
	 */
	public static function migrateExistingUsers(): void {
		$users = self::users();
		if ( array() === $users ) {
			return;
		}

		foreach ( $users as $user ) {
			$stored = sanitize_key( (string) get_user_meta( $user->ID, self::META_KEY, true ) );
			if ( in_array( $stored, array( self::USER, self::CONSULTANT, self::ADMIN ), true ) ) {
				continue;
			}
			self::set( $user, user_can( $user, 'manage_options' ) ? self::ADMIN : self::USER );
		}

		// An LTC installation must never end up without an administrator.
		if ( 0 === self::adminCount() ) {
			self::set( $users[0], self::ADMIN );
		}
	}
}
