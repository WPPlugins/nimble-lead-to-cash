<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\NotificationRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
final class NotificationController {

	public function __construct( private readonly SessionService $sessions, private readonly NotificationRepository $notifications ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/notifications',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/notifications/read',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'read' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/notifications/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/notifications/dismiss-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismissAll' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/notifications/read-all',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'readAll' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
	}
	public function dismiss( WP_REST_Request $r ): WP_REST_Response {
		$p = (array) $r->get_json_params();
		$this->notifications->dismiss( (int) $this->sessions->currentUser()?->ID, (array) ( $p['keys'] ?? array() ) );
		return $this->index();}
	public function dismissAll(): WP_REST_Response {
		$this->notifications->dismissAll( (int) $this->sessions->currentUser()?->ID );
		return $this->index();}
	public function index(): WP_REST_Response {
		return new WP_REST_Response( $this->notifications->list( (int) $this->sessions->currentUser()?->ID ) );}
	public function read( WP_REST_Request $r ): WP_REST_Response {
		$p = (array) $r->get_json_params();
		$this->notifications->markRead( (int) $this->sessions->currentUser()?->ID, (array) ( $p['keys'] ?? array() ) );
		return $this->index();}
	public function readAll(): WP_REST_Response {
		$this->notifications->markAll( (int) $this->sessions->currentUser()?->ID );
		return $this->index();}
	public function canRead(): bool|WP_Error {
		$u = $this->sessions->currentUser();
		return $u && user_can( $u, 'nimble_ltc_access' ) ? true : new WP_Error( 'unauthorized', 'Sign-in required.', array( 'status' => 401 ) );}
	public function canWrite( WP_REST_Request $r ): bool|WP_Error {
		$u = $this->sessions->currentUser();
		if ( ! $u || ! user_can( $u, 'nimble_ltc_manage' ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}return $this->sessions->requireCsrf( (string) $r->get_header( 'X-Nimble-LTC-CSRF' ) ) ? true : new WP_Error( 'csrf', 'Invalid security token.', array( 'status' => 403 ) );}
}
