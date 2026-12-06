<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessPolicy;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\QuoteDocumentRepository;
use NimblePlugins\LeadToCash\Repositories\QuoteRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class QuoteController {

	public function __construct( private readonly SessionService $sessions, private readonly QuoteRepository $quotes, private readonly QuoteDocumentRepository $documents ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/(?P<id>[a-f0-9-]{36})',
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
		foreach ( array( 'transition', 'duplicate', 'revision' ) as $action ) {
			register_rest_route(
				'nimble-ltc/v1',
				'/quotes/(?P<id>[a-f0-9-]{36})/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $action ),
					'permission_callback' => array( $this, 'canWrite' ),
				)
			);
		}
		/*
		 * Afgoerelsesdatoen rettes for sig.
		 *
		 * Den hoerer ikke under PATCH, for den vej er lukket for alt andet end
		 * kladder, og et afgjort tilbud er netop ikke en kladde. Og den hoerer
		 * ikke under transition, for status skifter ikke: det er den samme
		 * afgoerelse, der faar sin rigtige dato.
		 */
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/(?P<id>[a-f0-9-]{36})/decided-at',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'decidedAt' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/documents/temporary',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'temporaryUpload' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/documents/temporary/(?P<token>[a-f0-9-]{36})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'temporaryDelete' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/(?P<id>[a-f0-9-]{36})/documents',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'documents' ),
					'permission_callback' => array( $this, 'canRead' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'upload' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/(?P<id>[a-f0-9-]{36})/documents/claim',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'temporaryClaim' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/quotes/(?P<id>[a-f0-9-]{36})/documents/(?P<document>[a-f0-9-]{36})',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'documentUpdate' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'documentDelete' ),
					'permission_callback' => array( $this, 'canDelete' ),
				),
			)
		);
	}
	public function index(): WP_REST_Response {
		return new WP_REST_Response( $this->quotes->list() );}
	public function show( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$q = $this->quotes->getByPublicId( (string) $r['id'] );
		return $q === array() ? new WP_Error( 'not_found', 'The quote was not found.', array( 'status' => 404 ) ) : new WP_REST_Response( array_merge( $q, array( 'documents' => $this->documents->list( (string) $r['id'] ) ) ) );}
	public function create( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->quotes->create( (array) $r->get_json_params(), (int) $this->sessions->currentUser()?->ID ), 201 );}
	public function update( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->quotes->update( (string) $r['id'], (array) $r->get_json_params(), (int) $this->sessions->currentUser()?->ID ) );}
	public function transition( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$p = (array) $r->get_json_params();
		return $this->run( fn()=>$this->quotes->transition( (string) $r['id'], sanitize_key( (string) ( $p['status'] ?? '' ) ), (int) $this->sessions->currentUser()?->ID ) );}
	public function decidedAt( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$p = (array) $r->get_json_params();
		return $this->run( fn()=>$this->quotes->setDecidedAt( (string) $r['id'], (string) ( $p['decided_at'] ?? '' ), (int) $this->sessions->currentUser()?->ID ) );}
	public function duplicate( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->quotes->duplicate( (string) $r['id'], (int) $this->sessions->currentUser()?->ID, false ), 201 );}
	public function revision( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->quotes->duplicate( (string) $r['id'], (int) $this->sessions->currentUser()?->ID, true ), 201 );}
	public function documents( WP_REST_Request $r ): WP_REST_Response {
		return new WP_REST_Response( $this->documents->list( (string) $r['id'] ) );}
	public function upload( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$files = $r->get_file_params();
		return $this->run( fn()=>$this->documents->upload( (string) $r['id'], (array) ( $files['file'] ?? array() ), (int) $this->sessions->currentUser()?->ID ), 201 );}
	public function temporaryUpload( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$files = $r->get_file_params();
		return $this->run( fn()=>$this->documents->uploadTemporary( (array) ( $files['file'] ?? array() ), (int) $this->sessions->currentUser()?->ID ), 201 );}
	public function temporaryDelete( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>array( 'deleted' => $this->documents->removeTemporary( (string) $r['token'], (int) $this->sessions->currentUser()?->ID ) ) );}
	public function temporaryClaim( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$params = (array) $r->get_json_params();
		$tokens = array_values( array_filter( array_map( 'strval', (array) ( $params['tokens'] ?? array() ) ) ) );
		return $this->run( fn()=>$this->documents->claimTemporary( (string) $r['id'], $tokens, (int) $this->sessions->currentUser()?->ID ) );}
	public function documentUpdate( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$p = (array) $r->get_json_params();
		return $this->run( fn()=>array( 'updated' => $this->documents->setIncluded( (string) $r['id'], (string) $r['document'], (bool) ( $p['include_on_send'] ?? false ) ) ) );}
	public function documentDelete( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>array( 'deleted' => $this->documents->remove( (string) $r['id'], (string) $r['document'] ) ) );}
	private function run( callable $fn, int $status = 200 ): WP_REST_Response|WP_Error {
		try {
			$v = $fn();
			return $v === array() ? new WP_Error( 'not_found', 'The quote was not found.', array( 'status' => 404 ) ) : new WP_REST_Response( $v, $status );
		} catch ( Throwable $e ) {
			$safe = array( 'The customer was not found.', 'The selected enquiry does not belong to this customer.', 'The quote draft could not be updated.', 'Only quote drafts can be edited.', 'Documents can only be changed on a draft.', 'The quote status cannot be changed that way.', 'The quote status could not be updated.', 'The quote cannot be sent in this status.', 'The quote number may not exceed 60 characters.', 'That quote number is already used by another quote.', 'The quote must have at least one line and a positive total.', 'The customer name is required.', 'Company settings are not ready for delivery.', 'The recipient email address is invalid.', 'The email subject and message are required.', 'The email could not be handed to the WordPress mail system.', 'The document may not exceed 10 MB.', 'The file type is not allowed.', 'The file type and extension do not match.', 'The upload was not received correctly.', 'The temporary upload could not be found.', 'The temporary upload could not be attached.', 'The temporary upload could not be registered.', 'A quote line is invalid.', 'The date is invalid.' );
			return new WP_Error( 'nimble_ltc_quote_error', in_array( $e->getMessage(), $safe, true ) ? $e->getMessage() : 'The action could not be completed.', array( 'status' => 409 ) );}}
	public function canRead(): bool|WP_Error {
		$u = $this->sessions->currentUser();
		return $u && user_can( $u, 'nimble_ltc_access' ) && user_can( $u, 'nimble_ltc_decrypt' ) ? true : new WP_Error( 'unauthorized', 'Sign-in required.', array( 'status' => 401 ) );}
	public function canWrite( WP_REST_Request $r ): bool|WP_Error {
		$u = $this->sessions->currentUser();
		if ( ! $u || ! user_can( $u, 'nimble_ltc_manage' ) || ! user_can( $u, 'nimble_ltc_decrypt' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}return $this->sessions->requireCsrf( (string) $r->get_header( 'X-Nimble-LTC-CSRF' ) ) ? true : new WP_Error( 'csrf', 'Invalid security token.', array( 'status' => 403 ) );}

	/**
	 * Sletning er sit eget spoergsmaal.
	 *
	 * At maatte rette en post er ikke det samme som at maatte fjerne den. Tims
	 * regel 27-11-2026: administratorens overblik er altid sandheden, saa en
	 * tildelt bruger kan arbejde paa sine sager uden at kunne fjerne det, som
	 * overblikket er regnet paa.
	 *
	 * Spoerges foer haandteringen, og det er med vilje: et tilbudsdokument er bilaget til en aftale, og den slettede udgave findes ikke andre steder.
	 */
	public function canDelete( WP_REST_Request $request ): bool|WP_Error {
		$allowed = $this->canWrite( $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		return AccessPolicy::deletesRecords( $this->sessions->currentUser() )
			? true
			: new WP_Error( 'nimble_ltc_forbidden', 'You do not have permission to delete data.', array( 'status' => 403 ) );
	}

}
