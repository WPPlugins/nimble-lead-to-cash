<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\LeadEconomyDiagnostics;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Hvorfor rapporten siger det den siger.
 *
 * Ruten laeser og regner, men skriver intet - hverken her, i regnskabet eller
 * hos udbyderen. Den findes, fordi "elleve henvendelser uden kendt vaerdi" er
 * et tal man ikke kan efterproeve: man kan ikke se hvilke elleve, hvad der blev
 * ledt efter, eller hvorfor der ikke blev fundet noget.
 *
 * Adgangen er den samme som til rapporten selv, af samme grund: tallene er de
 * samme tal. En konsulent med begraenset adgang afvises af ruten, ikke blot af
 * menuen - at skjule et menupunkt er ikke en adgangskontrol.
 *
 * Svaret indeholder ingen persondata. Henvendelser og kunder optraeder som
 * deres public id, aldrig som navn, e-mail, telefon eller adresse: nok til at
 * slaa op i appen, for lidt til at vaere en kundeliste paa afveje.
 */
final class DiagnosticsController {

	public function __construct(
		private readonly SessionService $sessions,
		private readonly LeadEconomyDiagnostics $diagnostics
	) {}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/diagnostics/lead-economy',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'leadEconomy' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
	}

	public function leadEconomy( WP_REST_Request $request ): WP_REST_Response {
		$from = $this->date( (string) $request->get_param( 'from' ), gmdate( 'Y-01-01' ) );
		$to   = $this->date( (string) $request->get_param( 'to' ), gmdate( 'Y-m-d' ) );

		return new WP_REST_Response( $this->diagnostics->get( $from, $to ) );
	}

	public function canRead(): bool|WP_Error {
		if ( AccessScope::isRestricted( $this->sessions->currentUser() ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}

		$user = $this->sessions->currentUser();

		return $user && user_can( $user, 'nimble_ltc_access' ) && user_can( $user, 'nimble_ltc_decrypt' )
			? true
			: new WP_Error( 'nimble_ltc_unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
	}

	/** En dato eller intet - et halvt parset datointerval er vaerre end standarden. */
	private function date( string $value, string $fallback ): string {
		$date = \DateTime::createFromFormat( 'Y-m-d', $value );

		return $date && $date->format( 'Y-m-d' ) === $value ? $value : $fallback;
	}
}
