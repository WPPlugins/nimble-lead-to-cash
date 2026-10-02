<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

/** A place a finished backup file can be sent. */
interface Destination {
	/**
	 * Sends the file and returns where it ended up, in the destination's own terms.
	 *
	 * @throws \RuntimeException With a message fit to show the administrator.
	 */
	public function upload( string $localFile, string $name ): string;

	/**
	 * Proves the connection can write: signs in, writes a small file, removes it.
	 *
	 * @throws \RuntimeException
	 */
	public function test(): string;
}
