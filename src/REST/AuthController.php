<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessRole;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Localization\Locale;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class AuthController {

	public function __construct( private readonly SessionService $sessions ) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'login' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/auth/me',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'me' ),
				'permission_callback' => array( $this, 'isAuthenticated' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'logout' ),
				'permission_callback' => array( $this, 'isAuthenticatedWithCsrf' ),
			)
		);

		register_rest_route(
			'nimble-ltc/v1',
			'/me/locale',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'saveLocale' ),
				'permission_callback' => array( $this, 'isAuthenticatedWithCsrf' ),
			)
		);
	}

	/**
	 * Persist the signed-in user's personal frontend interface language.
	 *
	 * Accepts 'auto' (inherit the backend language), 'en_US' or 'da_DK'. The
	 * choice is stored per user and is independent of the backend and of the
	 * company economic locale.
	 */
	public function saveLocale( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user = $this->sessions->currentUser();
		if ( null === $user ) {
			return new WP_Error( 'nimble_ltc_unauthorized', $this->tr( 'Sign-in required.', 'Log ind kræves.' ), array( 'status' => 401 ) );
		}

		$choice = Locale::sanitizeChoice( $request->get_param( 'locale' ) );
		update_user_meta( $user->ID, Locale::USER_META, $choice );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'choice'  => $choice,
				'uiLocale' => Locale::frontend( $user->ID ),
			)
		);
	}

	public function login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->sessions->login(
			(string) $request->get_param( 'username' ),
			(string) $request->get_param( 'password' ),
			(string) ( $request->get_param( 'otp' ) ?? '' ),
			(bool) $request->get_param( 'remember_device' )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'ok'   => true,
				'csrf' => $result['csrf'],
				'user' => array(
					'id'           => $result['user']->ID,
					'username'     => $result['user']->user_login,
					// The nickname (WordPress display_name) is what the app shows; the
					// login stays available for anything that needs the account itself.
					'name'         => (string) ( $result['user']->display_name ?: $result['user']->user_login ),
					'is_admin'     => user_can( $result['user'], 'manage_options' ),
					'is_ltc_admin' => AccessRole::isAdmin( $result['user'] ),
					'ltc_role'     => AccessRole::forUser( $result['user'] ),
					'can_view_log' => user_can( $result['user'], 'nimble_ltc_manage' ) && user_can( $result['user'], 'nimble_ltc_decrypt' ),
					'locale'       => Locale::frontend( $result['user']->ID ),
					'localeChoice' => Locale::sanitizeChoice( get_user_meta( $result['user']->ID, Locale::USER_META, true ) ),
				),
				'addon' => $this->addonState(),
			)
		);
	}

	public function me( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user = $this->sessions->currentUser();
		if ( $user === null ) {
			return new WP_Error( 'nimble_ltc_session_refresh_failed', $this->tr( 'The session could not be refreshed. Please sign in again.', 'Sessionen kunne ikke fornyes. Log ind igen.' ), array( 'status' => 401 ) );
		}

		$provided = (string) $request->get_header( 'X-Nimble-LTC-CSRF' );
		$csrf     = $provided !== '' && $this->sessions->requireCsrf( $provided )
			? $provided
			: $this->sessions->refreshCsrf();
		if ( $csrf === null ) {
			return new WP_Error( 'nimble_ltc_session_refresh_failed', $this->tr( 'The session could not be refreshed. Please sign in again.', 'Sessionen kunne ikke fornyes. Log ind igen.' ), array( 'status' => 401 ) );
		}

		return new WP_REST_Response(
			array(
				'ok'   => true,
				'csrf' => $csrf,
				'user' => array(
					'id'           => $user->ID,
					'username'     => $user->user_login,
					'name'         => (string) ( $user->display_name ?: $user->user_login ),
					'is_admin'     => user_can( $user, 'manage_options' ),
					'is_ltc_admin' => AccessRole::isAdmin( $user ),
					'ltc_role'     => AccessRole::forUser( $user ),
					'can_view_log' => user_can( $user, 'nimble_ltc_manage' ) && user_can( $user, 'nimble_ltc_decrypt' ),
					'locale'       => Locale::frontend( $user->ID ),
					'localeChoice' => Locale::sanitizeChoice( get_user_meta( $user->ID, Locale::USER_META, true ) ),
				),
				'addon' => $this->addonState(),
			)
		);
	}

	public function logout(): WP_REST_Response {
		$this->sessions->logout();
		return new WP_REST_Response( array( 'ok' => true ) );
	}

	private function tr( string $english, string $danish ): string {
		return 'da_DK' === Locale::frontend()
			? $danish
			: $english;
	}

	/**
	 * Om et tillæg er installeret.
	 *
	 * Ét felt, og det er en oplysning, ikke en tilstand der styrer noget. Her
	 * stod før også en read-only-tilstand, som et tillæg kunne slå til. Den
	 * hører hjemme i det tillæg, der ejer den - ikke i en pakke, hvor der ikke
	 * findes noget, den kan slå fra.
	 *
	 * @return array{proActive:bool}
	 */
	private function addonState(): array {
		return array(
			'proActive' => (bool) apply_filters( 'nimble_ltc_pro_active', false ),
		);
	}

	public function isAuthenticated(): bool|WP_Error {
		return $this->sessions->currentUser() !== null
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}

	public function isAuthenticatedWithCsrf( WP_REST_Request $request ): bool|WP_Error {
		$auth = $this->isAuthenticated();
		if ( is_wp_error( $auth ) ) {
			return $auth;
		}

		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
