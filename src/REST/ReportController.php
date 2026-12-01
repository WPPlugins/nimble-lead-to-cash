<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessPolicy;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\ReportRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ReportController {

	public function __construct( private readonly SessionService $sessions, private readonly ReportRepository $reports ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/reports',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		); }
	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->reports->get( sanitize_text_field( (string) $request->get_param( 'from' ) ), sanitize_text_field( (string) $request->get_param( 'to' ) ) ) ); }
	public function canRead(): bool|WP_Error {
		$u = $this->sessions->currentUser();

		/*
		 * Her blev en konsulent tidligere afvist helt. Nu afgoer tilladelsen
		 * det, ikke rollenavnet: den, der ikke maa se tal, afvises stadig af
		 * ruten selv - at skjule menupunktet er ikke en afgraensning - mens
		 * den, der maa, faar sin egen rapport.
		 *
		 * Afgraensningen ligger ikke her. ReportRepository::get() sender en
		 * snaevret laeser videre til granted(), der bygger hvert tal fra hendes
		 * egne id'er. Ruten kender ikke forskellen, og det skal den ikke:
		 * ellers ville der vaere to steder, der skulle huske den samme regel.
		 */
		/*
		 * Indlogningen afgoeres foerst. AccessPolicy er lukket om en ukendt
		 * bruger og svarer derfor nej til null - saa ville den ikke-indloggede
		 * faa 403 "du maa ikke" i stedet for 401 "log ind", og skaermen ville
		 * vise en afvisning, hvor den skulle vise en loginformular.
		 */
		if ( ! $u || ! user_can( $u, 'nimble_ltc_access' ) || ! user_can( $u, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
		}

		if ( ! AccessPolicy::seesFigures( $u ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		return true; }
}
