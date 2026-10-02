<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessRole;
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Auth\UserProvisioning;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This layer reads and writes the plugin's own tables; there is no core object API for these entities.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn() and FiguresScope::clause(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders. See the invariant documented on those two methods.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound. The placeholder counts are miscounted because the WHERE clause is assembled before prepare() sees it; the placeholders and their arguments are built together in the same function.

/**
 * Who may see what: roles and the grants that narrow a consultant.
 *
 * Administrators only, on every route. The screen this serves is the one place
 * an administrator decides what an outside consultant can reach, so it is also
 * the one place where getting the permission check wrong would hand out the
 * ability to widen somebody's access.
 */
final class AccessController {

	public function __construct( private readonly SessionService $sessions ) {}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/access/users',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'invite' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/access/users/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'updateRole' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/access/grants',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'grant' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function index(): WP_REST_Response {
		$users = array();
		foreach ( AccessRole::users() as $user ) {
			$role    = AccessRole::forUser( $user );
			$entry   = array(
				'id'           => (int) $user->ID,
				'display_name' => (string) ( $user->display_name ?: $user->user_login ),
				'email'        => (string) $user->user_email,
				'role'         => $role,
				'grants'       => array(),
			);

			if ( AccessRole::CONSULTANT === $role ) {
				$entry['grants'] = $this->grantsFor( (int) $user->ID );
			}

			$users[] = $entry;
		}

		return new WP_REST_Response(
			array(
				'users' => $users,
				'roles' => AccessRole::choices(),
			)
		);
	}

	public function updateRole( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$userId = (int) $request['id'];
		$user   = $userId > 0 ? get_user_by( 'id', $userId ) : false;
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) ) {
			return new WP_Error( 'nimble_ltc_unknown_user', 'No such Lead to Cash user.', array( 'status' => 404 ) );
		}

		$body = (array) $request->get_json_params();

		/*
		 * Read the request strictly. AccessRole::normalize() is for reading a
		 * stored value and falls back to the plain user role, which here would
		 * turn a typo into a silent demotion - and setRole() drops every grant
		 * on the way out of the consultant role, so the mistake would be
		 * unrecoverable.
		 */
		try {
			$role = UserProvisioning::requestedRole( is_string( $body['role'] ?? null ) ? $body['role'] : '' );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'nimble_ltc_invalid_role', $e->getMessage(), array( 'status' => 400 ) );
		}

		/*
		 * An installation must keep at least one administrator, and the person
		 * making the change is the likeliest one to lock themselves out of the
		 * screen they are standing on.
		 */
		if ( UserProvisioning::wouldOrphanAdmins( $user, $role ) ) {
			return new WP_Error( 'nimble_ltc_last_admin', 'This is the last administrator.', array( 'status' => 409 ) );
		}

		/*
		 * The guard above is re-read inside setRole(), and two administrators
		 * demoting each other at the same moment can pass this one and fail
		 * that one. An uncaught exception in a REST callback is a fatal, so it
		 * is caught here and answered.
		 */
		try {
			UserProvisioning::setRole( $user, $role );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'nimble_ltc_last_admin', $e->getMessage(), array( 'status' => 409 ) );
		}

		return new WP_REST_Response( array( 'id' => $userId, 'role' => $role, 'grants' => $this->grantsFor( $userId ) ) );
	}

	/**
	 * Invite somebody into Lead to Cash from the access panel.
	 *
	 * The invitation is the WordPress password notification, so no password is
	 * chosen here and the administrator never handles one. The role has to be
	 * stated - there is no default, because a default here would be a guess at
	 * how much somebody should see. A new consultant starts with no grants at
	 * all and sees nothing until an administrator points them at something.
	 */
	public function invite( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body        = (array) $request->get_json_params();
		// is_string on every field: a JSON body can hold an array, and casting
		// one to string is a PHP warning before it is a validation error.
		$email       = sanitize_email( is_string( $body['email'] ?? null ) ? $body['email'] : '' );
		$displayName = sanitize_text_field( is_string( $body['display_name'] ?? null ) ? $body['display_name'] : '' );

		try {
			$role = UserProvisioning::requestedRole( is_string( $body['role'] ?? null ) ? $body['role'] : '' );
			$user = UserProvisioning::invite( $email, $displayName, $role );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'nimble_ltc_invalid_invite', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'nimble_ltc_invite_failed', $e->getMessage(), array( 'status' => 500 ) );
		}

		return new WP_REST_Response(
			array(
				'user' => array(
					'id'           => (int) $user->ID,
					'display_name' => (string) ( $user->display_name ?: $user->user_login ),
					'email'        => (string) $user->user_email,
					'role'         => AccessRole::forUser( $user ),
					'grants'       => array(),
				),
			),
			201
		);
	}

	public function grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[$userId, $type, $publicId] = $this->readGrantRequest( $request );
		if ( $userId <= 0 || '' === $type || '' === $publicId ) {
			return new WP_Error( 'nimble_ltc_invalid_grant', 'A user, a type and an item are required.', array( 'status' => 400 ) );
		}

		$entityId = $this->internalId( $type, $publicId );
		if ( $entityId <= 0 ) {
			return new WP_Error( 'nimble_ltc_unknown_item', 'No such item.', array( 'status' => 404 ) );
		}

		AccessScope::grant( $userId, $type, $entityId );

		return new WP_REST_Response( array( 'id' => $userId, 'grants' => $this->grantsFor( $userId ) ) );
	}

	public function revoke( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		[$userId, $type, $publicId] = $this->readGrantRequest( $request );
		if ( $userId <= 0 || '' === $type || '' === $publicId ) {
			return new WP_Error( 'nimble_ltc_invalid_grant', 'A user, a type and an item are required.', array( 'status' => 400 ) );
		}

		$entityId = $this->internalId( $type, $publicId );
		if ( $entityId <= 0 ) {
			return new WP_Error( 'nimble_ltc_unknown_item', 'No such item.', array( 'status' => 404 ) );
		}

		AccessScope::revoke( $userId, $type, $entityId );

		return new WP_REST_Response( array( 'id' => $userId, 'grants' => $this->grantsFor( $userId ) ) );
	}

	/** @return array{0:int,1:string,2:string} */
	private function readGrantRequest( WP_REST_Request $request ): array {
		$body = (array) $request->get_json_params();
		$type = sanitize_key( (string) ( $body['type'] ?? '' ) );

		return array(
			(int) ( $body['user_id'] ?? 0 ),
			in_array( $type, AccessScope::GRANT_TYPES, true ) ? $type : '',
			(string) ( $body['public_id'] ?? '' ),
		);
	}

	/**
	 * Grants as the screen needs them: the public identifier, never the row id.
	 *
	 * Completed work is flagged so an administrator can see at a glance which
	 * grants have outlived their purpose. Nothing is removed automatically -
	 * finishing a job is not the same as ending the arrangement, and deciding
	 * that belongs to a person.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function grantsFor( int $userId ): array {
		global $wpdb;
		$out = array();

		foreach ( AccessScope::grants( $userId ) as $row ) {
			$type = (string) $row['entity_type'];
			$id   = (int) $row['entity_id'];
			$out[] = array(
				'type'      => $type,
				'public_id' => $this->publicId( $type, $id ),
				'completed' => 'job' === $type
					&& 'completed' === (string) $wpdb->get_var(
						$wpdb->prepare(
							// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
							"SELECT status FROM {$wpdb->prefix}nimble_ltc_jobs WHERE id = %d AND company_id = 1",
							$id
						)
					),
			);
		}

		return array_values( array_filter( $out, static fn ( array $g ): bool => '' !== $g['public_id'] ) );
	}

	private function table( string $type ): string {
		global $wpdb;

		return $wpdb->prefix . 'nimble_ltc_' . ( 'contact' === $type ? 'contacts' : $type . 's' );
	}

	private function internalId( string $type, string $publicId ): int {
		if ( ! in_array( $type, AccessScope::GRANT_TYPES, true ) || 1 !== preg_match( '/^[a-f0-9-]{36}$/', $publicId ) ) {
			return 0;
		}

		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE public_id = %s AND company_id = 1 LIMIT 1',
				$this->table( $type ),
				$publicId
			)
		);
	}

	private function publicId( string $type, int $id ): string {
		if ( ! in_array( $type, AccessScope::GRANT_TYPES, true ) || $id <= 0 ) {
			return '';
		}

		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT public_id FROM %i WHERE id = %d AND company_id = 1 LIMIT 1',
				$this->table( $type ),
				$id
			)
		);
	}

	public function canRead(): bool|WP_Error {
		$user = $this->sessions->currentUser();
		if ( ! $user || ! user_can( $user, 'nimble_ltc_access' ) || ! AccessRole::isAdmin( $user ) ) {
			return new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		return true;
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->canRead();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
