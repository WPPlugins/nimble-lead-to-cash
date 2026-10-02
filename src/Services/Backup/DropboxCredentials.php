<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

/**
 * Where a Dropbox connection gets its credentials.
 *
 * Backup has one: the app that writes the archive, and which - deliberately -
 * can see nothing else in the Dropbox. Reading the rest of the company's files
 * is a different job for a different app, with different rights, and it has no
 * business being stored among the backup settings.
 *
 * So DropboxClient asks this interface rather than the backup settings
 * directly. BackupConnections is the implementation backup uses; anything else
 * that needs to talk to Dropbox brings its own.
 */
interface DropboxCredentials {

	/**
	 * The connection, decrypted, for server-side use only.
	 *
	 * Expected keys: dropbox_app_key, dropbox_app_secret, dropbox_refresh_token
	 * and dropbox_token. A missing one is an empty string, never absent.
	 *
	 * @return array<string,string>
	 */
	public function get(): array;

	/** The cached access token, or an empty string when there is none. */
	public function cachedAccessToken( string $provider = 'dropbox' ): string;

	/** Keep an access token for as long as Dropbox says it is good for. */
	public function cacheAccessToken( string $token, int $lifetime, string $provider = 'dropbox' ): void;

	/** Throw the cached access token away; the next call mints a new one. */
	public function forgetAccessToken( string $provider = 'dropbox' ): void;
}
