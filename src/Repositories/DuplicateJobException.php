<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

use RuntimeException;

/**
 * The customer already has an open job, and nobody has said that a second one
 * is intended.
 *
 * It is a question, not a refusal. Two open jobs on the same customer are
 * legitimate - a site inspection running alongside a drawing job - so this
 * cannot be a hard block. What it prevents is the silent twin: a second job
 * created for work that is already on the books, which then sits planned
 * forever while its double is completed and invoiced, and gets counted a second
 * time in the job figures.
 *
 * The open jobs travel with the exception so the caller can show the user what
 * already exists instead of asking them to go and look.
 */
final class DuplicateJobException extends RuntimeException {

	/** @param list<array{job_number:string,title:string,status:string}> $openJobs */
	public function __construct( public readonly array $openJobs ) {
		parent::__construct( 'The customer already has an open job.' );
	}
}
