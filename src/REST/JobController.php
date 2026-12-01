<?php
declare(strict_types=1);
namespace NimblePlugins\LeadToCash\REST;

use NimblePlugins\LeadToCash\Auth\AccessPolicy;
use NimblePlugins\LeadToCash\Auth\SessionService;
use NimblePlugins\LeadToCash\Repositories\JobRepository;
use NimblePlugins\LeadToCash\Repositories\DuplicateJobException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
final class JobController {

	public function __construct( private readonly SessionService $sessions, private readonly JobRepository $jobs ) {}
	public function registerRoutes(): void {
		register_rest_route(
			'nimble-ltc/v1',
			'/jobs',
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
			'/jobs/users',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'users' ),
				'permission_callback' => array( $this, 'canRead' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/jobs/(?P<id>[a-f0-9-]{36})',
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
		register_rest_route(
			'nimble-ltc/v1',
			'/jobs/(?P<id>[a-f0-9-]{36})/notes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'note' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/jobs/(?P<id>[a-f0-9-]{36})/visits',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'visitCreate' ),
				'permission_callback' => array( $this, 'canWrite' ),
			)
		);
		register_rest_route(
			'nimble-ltc/v1',
			'/jobs/(?P<id>[a-f0-9-]{36})/visits/(?P<visit>[a-f0-9-]{36})',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'visitUpdate' ),
					'permission_callback' => array( $this, 'canWrite' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'visitDelete' ),
					'permission_callback' => array( $this, 'canDelete' ),
				),
			)
		);}
	public function index(): WP_REST_Response {
		return new WP_REST_Response( array( 'items' => $this->jobs->list() ) );
	}public function users(): WP_REST_Response {
		return new WP_REST_Response( $this->jobs->users() );
	}public function show( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->found( $this->jobs->get( (string) $r['id'] ) );
	}public function create( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->jobs->create( (array) $r->get_json_params(), (int) $this->sessions->currentUser()?->ID ), 201 );
	}public function update( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		return $this->run( fn()=>$this->jobs->update( (string) $r['id'], (array) $r->get_json_params(), (int) $this->sessions->currentUser()?->ID ) );
	}public function note( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$p = (array) $r->get_json_params();
		return $this->run( fn()=>$this->jobs->addNote( (string) $r['id'], (string) ( $p['note'] ?? '' ), (int) $this->sessions->currentUser()?->ID ) );}
	public function visitCreate( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$id = (string) $r['id'];
		return $this->run( fn()=>$this->afterVisit( $id, fn()=>$this->jobs->visits()->create( $id, (array) $r->get_json_params(), $this->actor() ) ), 201 );}
	public function visitUpdate( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$id = (string) $r['id'];
		return $this->run( fn()=>$this->afterVisit( $id, fn()=>$this->jobs->visits()->update( $id, (string) $r['visit'], (array) $r->get_json_params(), $this->actor() ) ) );}
	public function visitDelete( WP_REST_Request $r ): WP_REST_Response|WP_Error {
		$id = (string) $r['id'];
		return $this->run( fn()=>$this->afterVisit( $id, fn()=>$this->jobs->visits()->delete( $id, (string) $r['visit'], $this->actor() ) ) );}
	/**
	 * The whole job answers a visit change, so the app can redraw the panel and
	 * the logged time in one go. Removing the last visit leaves an empty list,
	 * which must not read as a missing job.
	 *
	 * @return array<string,mixed>
	 */
	private function afterVisit( string $jobPublicId, callable $mutation ): array {
		$mutation();
		return $this->jobs->get( $jobPublicId );}
	private function actor(): int {
		return (int) $this->sessions->currentUser()?->ID;}
	private function found( array $v ): WP_REST_Response|WP_Error {
		return $v === array() ? new WP_Error( 'not_found', 'The job was not found.', array( 'status' => 404 ) ) : new WP_REST_Response( $v );
	}private function run( callable $fn, int $status = 200 ): WP_REST_Response|WP_Error {
		try {
			return $this->foundStatus( $fn(), $status );
		} catch ( DuplicateJobException $e ) {
			/*
			 * Its own answer, with the existing jobs attached, so the app can
			 * show what is already there and ask. Retrying with
			 * confirm_duplicate set is what creates the job.
			 */
			return new WP_Error(
				'job_duplicate_unconfirmed',
				'The customer already has an open job.',
				array( 'status' => 409, 'open_jobs' => $e->openJobs )
			);
		} catch ( Throwable $e ) {
			$safe = array( 'The customer was not found.', 'The selected enquiry does not belong to this customer.', 'The selected quote does not belong to this customer.', 'The job could not be created.', 'The title is required.', 'The job status is invalid.', 'The date is invalid.', 'The note must not be empty.', 'The invoice could not be linked to the job.', 'The job has changed since it was opened. Reload it before saving.', 'At least one responsible user is required.', 'The responsible users could not be saved.', 'The source enquiry is required.', 'The customer is completed. Make the customer active again before adding a job.', 'Only a won enquiry can be converted to a job.', 'A job has already been created from this enquiry.', 'The visit needs a title.', 'The visit status is invalid.', 'The visit could not be saved.' );
			return new WP_Error( 'job_error', in_array( $e->getMessage(), $safe, true ) ? $e->getMessage() : 'The job action could not be completed.', array( 'status' => 409 ) );
		}}private function foundStatus( array $v, int $s ): WP_REST_Response|WP_Error {
		return $v === array() ? new WP_Error( 'not_found', 'The job was not found.', array( 'status' => 404 ) ) : new WP_REST_Response( $v, $s );}
		public function canRead(): bool|WP_Error {
			$u = $this->sessions->currentUser();
			return $u && user_can( $u, 'nimble_ltc_access' ) && user_can( $u, 'nimble_ltc_decrypt' ) ? true : new WP_Error( 'unauthorized', 'Sign-in required.', array( 'status' => 401 ) );
		}public function canWrite( WP_REST_Request $r ): bool|WP_Error {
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
	 * Spoerges foer haandteringen, og det er med vilje: JobVisitRepository::delete() slaar opgaven op paa dens offentlige id uden hensyn til tildeling, og en slettet tidsregistrering aendrer opgavens minutter og dermed dens vaerdi.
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
