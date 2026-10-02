<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Services\Backup\BackupConnections;
use NimblePlugins\LeadToCash\Services\Backup\Destinations;
use NimblePlugins\LeadToCash\Services\BackupService;
use NimblePlugins\LeadToCash\Services\BackupSettings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class BackupController {
	public function __construct(
		private readonly SessionService $sessions,
		private readonly BackupSettings $settings,
		private readonly BackupService $service,
		private readonly BackupConnections $connections,
		private readonly Destinations $destinations
	) {}

	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/backup',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'show' ), 'permission_callback' => array( $this, 'canRead' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'save' ), 'permission_callback' => array( $this, 'canWrite' ) ),
			)
		);
		register_rest_route( 'nimble-ltc/v1', '/backup/run', array( 'methods' => 'POST', 'callback' => array( $this, 'run' ), 'permission_callback' => array( $this, 'canWrite' ) ) );
		register_rest_route( 'nimble-ltc/v1', '/backup/import', array( 'methods' => 'POST', 'callback' => array( $this, 'import' ), 'permission_callback' => array( $this, 'canWrite' ) ) );
		register_rest_route( 'nimble-ltc/v1', '/backup/restore', array( 'methods' => 'POST', 'callback' => array( $this, 'restore' ), 'permission_callback' => array( $this, 'canWrite' ) ) );
		register_rest_route(
			'nimble-ltc/v1',
			'/backup/connections',
			array(
				array( 'methods' => 'GET', 'callback' => array( $this, 'connections' ), 'permission_callback' => array( $this, 'canRead' ) ),
				array( 'methods' => 'PATCH', 'callback' => array( $this, 'saveConnections' ), 'permission_callback' => array( $this, 'canWrite' ) ),
			)
		);
		register_rest_route( 'nimble-ltc/v1', '/backup/test/(?P<provider>[a-z_]+)', array( 'methods' => 'POST', 'callback' => array( $this, 'test' ), 'permission_callback' => array( $this, 'canWrite' ) ) );
	}

	public function show(): WP_REST_Response {
		return new WP_REST_Response( $this->state() );
	}

	public function save( WP_REST_Request $request ): WP_REST_Response {
		$settings = $this->settings->save( (array) $request->get_json_params() );
		BackupScheduler::reschedule( $settings );
		return new WP_REST_Response( $this->state() );
	}

	public function run(): WP_REST_Response {
		try {
			$backup = $this->service->create( true );
			return new WP_REST_Response( array( 'backup' => $backup ) + $this->state() );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ) + $this->state(), 400 );
		}
	}

	public function import( WP_REST_Request $request ): WP_REST_Response {
		try {
			$file = $request->get_file_params()['backup_file'] ?? null;
			if ( ! is_array( $file ) ) {
				return new WP_REST_Response( array( 'message' => 'Choose a backup file first.' ), 400 );
			}
			return new WP_REST_Response( array( 'backup' => $this->service->importUploaded( $file ) ) + $this->state() );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	public function restore( WP_REST_Request $request ): WP_REST_Response {
		try {
			$this->service->restore( sanitize_file_name( (string) $request->get_param( 'filename' ) ) );
			return new WP_REST_Response( array( 'message' => 'The backup has been restored.' ) );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ), 400 );
		}
	}

	public function connections(): WP_REST_Response {
		return new WP_REST_Response( array( 'connections' => $this->connections->public() ) );
	}

	public function saveConnections( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'connections' => $this->connections->save( (array) $request->get_json_params() ) ) );
	}

	public function test( WP_REST_Request $request ): WP_REST_Response {
		$provider = sanitize_key( (string) $request['provider'] );
		if ( ! in_array( $provider, BackupConnections::PROVIDERS, true ) ) {
			return new WP_REST_Response( array( 'message' => 'Unknown backup destination.' ), 400 );
		}
		try {
			$message = $this->destinations->make( $provider, $this->settings->get() )->test();
			$this->connections->markVerified( $provider );
			return new WP_REST_Response( array( 'message' => $message, 'connections' => $this->connections->public() ) );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage(), 'connections' => $this->connections->public() ), 400 );
		}
	}

	/** @return array<string,mixed> */
	private function state(): array {
		/*
		 * The app builds the destination picker from this list rather than
		 * from one of its own. Sending backups off the server is Pro's, so
		 * without Pro the list is empty and the only place a backup goes is
		 * this server - which is what the screen should then say.
		 */
		return array(
			'settings'     => $this->settings->get(),
			'backups'      => $this->service->list(),
			'destinations' => Destinations::available(),
		);
	}

	public function canRead(): bool|WP_Error {
		// A consultant is refused outright; hiding the menu entry is not enforcement.
		$user = $this->sessions->currentUser();
		if ( AccessScope::isRestricted( $user ) ) {
			return new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
		}
		return $user && user_can( $user, 'nimble_ltc_manage' ) ? true : new WP_Error( 'forbidden', 'You do not have permission.', array( 'status' => 403 ) );
	}

	public function canWrite( WP_REST_Request $request ): bool|WP_Error {
		$ok = $this->canRead();
		if ( true !== $ok ) {
			return $ok;
		}
		return $this->sessions->requireCsrf( (string) $request->get_header( 'X-Nimble-LTC-CSRF' ) ) ? true : new WP_Error( 'csrf', 'Invalid security token.', array( 'status' => 403 ) );
	}
}
