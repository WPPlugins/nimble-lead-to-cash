<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\ResponsibilityRepository;
use NimblePlugins\LeadToCash\Services\CompanySettings;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class OnboardingController {

	private const OPTION = 'nimble_ltc_onboarding_state';

	public function __construct(
		private readonly SessionService $sessions,
		private readonly CompanySettings $settings,
		private readonly ResponsibilityRepository $responsibilities
	) {
	}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/onboarding',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
	}

	public function show(): WP_REST_Response {
		return new WP_REST_Response( $this->payload() );
	}

	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user = $this->sessions->currentUser();
		if ( null === $user ) {
			return new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
		}

		$body   = (array) $request->get_json_params();
		$action = sanitize_key( (string) ( $body['action'] ?? 'progress' ) );
		$state  = $this->state();

		if ( 'start' === $action ) {
			$state = array(
				'status'     => 'pending',
				'step'       => 1,
				'version'    => NIMBLE_LTC_VERSION,
				'started_at' => current_time( 'mysql', true ),
				'started_by' => (int) $user->ID,
			);
			$this->saveState( $state );
			return new WP_REST_Response( $this->payload() );
		}

		if ( 'skip' === $action ) {
			$state['status']     = 'skipped';
			$state['step']       = max( 1, min( 4, (int) ( $body['step'] ?? $state['step'] ?? 1 ) ) );
			$state['version']    = NIMBLE_LTC_VERSION;
			$state['skipped_at'] = current_time( 'mysql', true );
			$state['skipped_by'] = (int) $user->ID;
			$this->saveState( $state );
			return new WP_REST_Response( $this->payload() );
		}

		if ( 'complete' === $action ) {
			$state['status']       = 'completed';
			$state['step']         = 4;
			$state['version']      = NIMBLE_LTC_VERSION;
			$state['completed_at'] = current_time( 'mysql', true );
			$state['completed_by'] = (int) $user->ID;
			$this->saveState( $state );
			return new WP_REST_Response( $this->payload() );
		}

		if ( isset( $body['settings'] ) && is_array( $body['settings'] ) ) {
			$incoming = (array) $body['settings'];
			$allowed  = array_intersect_key(
				$incoming,
				array_flip( array( 'locale', 'display_name', 'legal_name', 'email', 'phone', 'default_responsible_user_id' ) )
			);

			if ( array_key_exists( 'default_responsible_user_id', $allowed ) ) {
				try {
					$ids = $this->responsibilities->normalizeUserIds(
						array( (int) $allowed['default_responsible_user_id'] ),
						(int) $user->ID,
						true
					);
					$allowed['default_responsible_user_id'] = (int) $ids[0];
				} catch ( RuntimeException $exception ) {
					return new WP_Error( 'nimble_ltc_onboarding_responsible', $exception->getMessage(), array( 'status' => 422 ) );
				}
			}

			if ( isset( $allowed['email'] ) && '' !== (string) $allowed['email'] && ! is_email( (string) $allowed['email'] ) ) {
				return new WP_Error( 'nimble_ltc_onboarding_email', 'Enter a valid company email.', array( 'status' => 422 ) );
			}

			$this->settings->save( $allowed );
		}

		$state['status']     = 'pending';
		$state['step']       = max( 1, min( 4, (int) ( $body['step'] ?? $state['step'] ?? 1 ) ) );
		$state['version']    = NIMBLE_LTC_VERSION;
		$state['updated_at'] = current_time( 'mysql', true );
		$state['updated_by'] = (int) $user->ID;
		$this->saveState( $state );

		return new WP_REST_Response( $this->payload() );
	}

	public function canRead(): bool|WP_Error {
		/*
		 * A consultant is denied this endpoint outright rather than shown a
		 * narrowed version of it. Hiding the menu entry is not enforcement;
		 * the route itself has to refuse.
		 */
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();
		return $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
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
			return new WP_Error( 'nimble_ltc_onboarding_forbidden', 'You do not have permission to run Easy Setup.', array( 'status' => 403 ) );
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) )
			? true
			: new WP_Error( 'nimble_ltc_csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}

	/** @return array<string,mixed> */
	private function payload(): array {
		$user       = $this->sessions->currentUser();
		$state      = $this->state();
		$canManage  = $user && user_can( $user, 'nimble_ltc_manage' ) && user_can( $user, 'nimble_ltc_decrypt' );
		$settings   = $this->settings->get();
		$formUrl    = (string) apply_filters( 'nimble_ltc_onboarding_form_integrations_url', '' );
		/*
		 * Tomme som standard. Et tillæg, der ejer en afsendelseskonto eller en
		 * formularintegration, svarer på filteret med sin egen adresse; uden et
		 * tillæg står de tomme, og opsætningsskærmen viser dem ikke. Dette
		 * plugin kender ikke andres admin-adresser og gætter ikke på dem.
		 */
		$sendingUrl    = (string) apply_filters( 'nimble_ltc_onboarding_sending_url', '' );
		$accountingUrl = (string) apply_filters( 'nimble_ltc_onboarding_accounting_url', '' );
		$proActive  = (bool) apply_filters( 'nimble_ltc_pro_active', false );

		return array(
			'state'                  => $state,
			'can_manage'             => (bool) $canManage,
			'should_auto_open'       => (bool) $canManage && 'pending' === (string) ( $state['status'] ?? '' ),
			'current_user_id'        => $user ? (int) $user->ID : 0,
			'site_name'              => sanitize_text_field( (string) get_bloginfo( 'name' ) ),
			'pro_active'             => $proActive,
			'form_integrations_url'  => $formUrl,
			'sending_url'            => $sendingUrl,
			'accounting_url'         => $accountingUrl,
			'available_users'        => $this->responsibilities->availableUsers(),
			'settings'               => array(
				'locale'                      => (string) ( $settings['locale'] ?? 'en_US' ),
				'display_name'                => (string) ( $settings['display_name'] ?? '' ),
				'legal_name'                  => (string) ( $settings['legal_name'] ?? '' ),
				'email'                       => (string) ( $settings['email'] ?? '' ),
				'phone'                       => (string) ( $settings['phone'] ?? '' ),
				'default_responsible_user_id' => (int) ( $settings['default_responsible_user_id'] ?? 0 ),
			),
		);
	}

	/** @return array<string,mixed> */
	private function state(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || $stored === array() ) {
			return array(
				'status'  => 'not_started',
				'step'    => 1,
				'version' => NIMBLE_LTC_VERSION,
			);
		}
		$stored['status'] = in_array( (string) ( $stored['status'] ?? '' ), array( 'pending', 'completed', 'skipped', 'not_started' ), true )
			? (string) $stored['status']
			: 'not_started';
		$stored['step'] = max( 1, min( 4, (int) ( $stored['step'] ?? 1 ) ) );
		return $stored;
	}

	/** @param array<string,mixed> $state */
	private function saveState( array $state ): void {
		update_option( self::OPTION, $state, false );
	}
}
