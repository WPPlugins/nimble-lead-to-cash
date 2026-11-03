<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This persistence layer intentionally accesses plugin-owned custom tables; there is no WordPress core object API for these entities and current transactional data is required.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolated fragments are access-scope clauses built from integers: every value passes intval() and a >0 filter in AccessScope::sqlIn(), and every column and alias is a literal at the call site. Values from a request are always bound with placeholders.
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Same invariant: the interpolated fragments are integer-only access-scope clauses and table names from $wpdb->prefix, while every request value is bound.
use NimblePlugins\LeadToCash\Auth\AccessScope;
use NimblePlugins\LeadToCash\Services\Crypto;
use RuntimeException;

/**
 * Visits carried out under a single job: inspections, site meetings, callbacks.
 *
 * A job is the agreement with the customer; a visit is one occasion of work
 * under it. Before this existed, the only way to record "two inspections" was
 * to write it in the job title, which no count or sum could read.
 */
final class JobVisitRepository {

	private const STATUSES = array( 'planned', 'performed', 'cancelled' );

	public function __construct(
		private readonly Crypto $crypto,
		private readonly EventRepository $events
	) {}

	/** @return list<array<string,mixed>> */
	public function listForJob( int $jobId ): array {
		global $wpdb;

		if ( $jobId < 1 ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.*,COALESCE(NULLIF(u.display_name,''),u.user_login) AS performed_by_name
                 FROM {$wpdb->prefix}nimble_ltc_job_visits v
                 LEFT JOIN {$wpdb->users} u ON u.ID=v.performed_by
                 WHERE v.job_id=%d AND v.company_id=1
                 ORDER BY v.visit_number,v.id",
				$jobId
			),
			ARRAY_A
		);

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/** Minutes actually spent: only visits that were carried out count. */
	public function performedMinutes( int $jobId ): int {
		global $wpdb;

		if ( $jobId < 1 ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(duration_minutes),0) FROM {$wpdb->prefix}nimble_ltc_job_visits
                 WHERE job_id=%d AND company_id=1 AND status='performed'",
				$jobId
			)
		);
	}

	/** @param array<string,mixed> $input @return list<array<string,mixed>> */
	public function create( string $jobPublicId, array $input, int $userId ): array {
		global $wpdb;

		$jobId = $this->jobId( $jobPublicId );
		if ( $jobId < 1 ) {
			return array();
		}

		$data   = $this->sanitize( $input );
		$now    = current_time( 'mysql', true );
		$next   = 1 + (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(MAX(visit_number),0) FROM {$wpdb->prefix}nimble_ltc_job_visits WHERE job_id=%d AND company_id=1",
				$jobId
			)
		);
		$public = wp_generate_uuid4();
		$ok     = $wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_job_visits',
			array_merge(
				$data['columns'],
				array(
					'public_id'      => $public,
					'company_id'     => 1,
					'job_id'         => $jobId,
					'visit_number'   => $next,
					'details_cipher' => $this->crypto->encryptArray( $data['details'] ),
					'created_by'     => $userId,
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			)
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The visit could not be saved.' );
		}

		$this->syncJobMinutes( $jobId );
		$this->events->add(
			'job',
			$jobId,
			'job.visit_added',
			array(
				'visit'  => $next,
				'title'  => $data['details']['title'],
				'status' => $data['columns']['status'],
			),
			$userId
		);

		return $this->listForJob( $jobId );
	}

	/** @param array<string,mixed> $input @return list<array<string,mixed>> */
	public function update( string $jobPublicId, string $visitPublicId, array $input, int $userId ): array {
		global $wpdb;

		$jobId = $this->jobId( $jobPublicId );
		if ( $jobId < 1 ) {
			return array();
		}
		$existing = $this->raw( $jobId, $visitPublicId );
		if ( $existing === array() ) {
			return array();
		}

		$data = $this->sanitize( $input );
		$ok   = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_job_visits',
			array_merge(
				$data['columns'],
				array(
					'details_cipher' => $this->crypto->encryptArray( $data['details'] ),
					'updated_at'     => current_time( 'mysql', true ),
				)
			),
			array(
				'id'         => (int) $existing['id'],
				'company_id' => 1,
			),
			null,
			array( '%d', '%d' )
		);
		if ( $ok === false ) {
			throw new RuntimeException( 'The visit could not be saved.' );
		}

		$this->syncJobMinutes( $jobId );
		$this->events->add(
			'job',
			$jobId,
			'job.visit_updated',
			array(
				'visit'  => (int) $existing['visit_number'],
				'title'  => $data['details']['title'],
				'status' => $data['columns']['status'],
			),
			$userId
		);

		return $this->listForJob( $jobId );
	}

	/** @return list<array<string,mixed>> */
	public function delete( string $jobPublicId, string $visitPublicId, int $userId ): array {
		global $wpdb;

		$jobId = $this->jobId( $jobPublicId );
		if ( $jobId < 1 ) {
			return array();
		}
		$existing = $this->raw( $jobId, $visitPublicId );
		if ( $existing === array() ) {
			return array();
		}

		$wpdb->delete(
			$wpdb->prefix . 'nimble_ltc_job_visits',
			array(
				'id'         => (int) $existing['id'],
				'company_id' => 1,
			),
			array( '%d', '%d' )
		);

		$this->syncJobMinutes( $jobId );
		$this->events->add(
			'job',
			$jobId,
			'job.visit_deleted',
			array( 'visit' => (int) $existing['visit_number'] ),
			$userId
		);

		return $this->listForJob( $jobId );
	}

	/**
	 * The job's logged time is the sum of the visits carried out under it.
	 *
	 * A job with no visits keeps whatever was typed into the field by hand, so
	 * existing jobs are not reset to zero by the arrival of this feature.
	 */
	private function syncJobMinutes( int $jobId ): void {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}nimble_ltc_job_visits WHERE job_id=%d AND company_id=1",
				$jobId
			)
		);
		if ( $count === 0 ) {
			return;
		}
		$wpdb->update(
			$wpdb->prefix . 'nimble_ltc_jobs',
			array(
				'actual_minutes' => $this->performedMinutes( $jobId ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array(
				'id'         => $jobId,
				'company_id' => 1,
			),
			array( '%d', '%s' ),
			array( '%d', '%d' )
		);
	}

	/** The job, only if the signed-in user may see it. */
	private function jobId( string $jobPublicId ): int {
		global $wpdb;

		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $jobPublicId ) ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT j.id FROM {$wpdb->prefix}nimble_ltc_jobs j
                 WHERE j.public_id=%s AND j.company_id=1" . AccessScope::clauseFor( 'jobs', 'j' ),
				$jobPublicId
			)
		);
	}

	/** @return array<string,mixed> */
	private function raw( int $jobId, string $visitPublicId ): array {
		global $wpdb;

		if ( ! preg_match( '/^[a-f0-9-]{36}$/', $visitPublicId ) ) {
			return array();
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}nimble_ltc_job_visits WHERE public_id=%s AND job_id=%d AND company_id=1",
				$visitPublicId,
				$jobId
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : array();
	}

	/** @param array<string,mixed> $input @return array{columns:array<string,mixed>,details:array<string,mixed>} */
	private function sanitize( array $input ): array {
		$title = sanitize_text_field( (string) ( $input['title'] ?? '' ) );
		if ( $title === '' ) {
			throw new RuntimeException( 'The visit needs a title.' );
		}

		$status = sanitize_key( (string) ( $input['status'] ?? 'planned' ) );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new RuntimeException( 'The visit status is invalid.' );
		}

		$scheduled = $this->dateTime( (string) ( $input['scheduled_at'] ?? '' ) );
		$performed = $this->dateTime( (string) ( $input['performed_at'] ?? '' ) );

		/*
		 * Marking a visit as carried out without saying when is the common case
		 * in the field: the time is now unless it is given.
		 */
		if ( $status === 'performed' && $performed === '' ) {
			$performed = current_time( 'mysql', true );
		}

		return array(
			'columns' => array(
				'status'           => $status,
				'scheduled_at'     => $scheduled ?: null,
				'performed_at'     => $performed ?: null,
				'performed_by'     => (int) ( $input['performed_by'] ?? 0 ) ?: null,
				'duration_minutes' => max( 0, (int) ( $input['duration_minutes'] ?? 0 ) ),
			),
			'details' => array(
				'title'    => $title,
				'findings' => sanitize_textarea_field( (string) ( $input['findings'] ?? '' ) ),
			),
		);
	}

	/** @param array<string,mixed> $row @return array<string,mixed> */
	private function hydrate( array $row ): array {
		$details = $this->crypto->decryptArray( (string) $row['details_cipher'] );
		$name    = (string) ( $row['performed_by_name'] ?? '' );
		$number  = (int) ( $row['visit_number'] ?? 0 );
		$minutes = (int) ( $row['duration_minutes'] ?? 0 );
		$by      = (int) ( $row['performed_by'] ?? 0 );

		unset( $row['id'], $row['company_id'], $row['job_id'], $row['details_cipher'], $row['created_by'], $row['performed_by_name'] );

		return array_merge(
			$row,
			$details,
			array(
				'visit_number'      => $number,
				'duration_minutes'  => $minutes,
				'performed_by'      => $by ?: null,
				'performed_by_name' => $name,
			)
		);
	}

	private function dateTime( string $value ): string {
		if ( trim( $value ) === '' ) {
			return '';
		}
		return \NimblePlugins\LeadToCash\Services\DateTimeNormalizer::localInputToUtcSql( $value );
	}
}
