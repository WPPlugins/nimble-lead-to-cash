<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

use RuntimeException;

/**
 * Where a backup can be sent, beyond this server.
 *
 * Lead to Cash takes the backup and keeps it locally on its own. Sending it
 * somewhere else - Dropbox, Google Drive, OneDrive, an SFTP server, a webhook
 * - is what Pro adds: Pro registers the destinations, and without Pro there
 * are none, so a backup stays where it was made.
 *
 * The Dropbox client class ships in this plugin rather than in Pro, because
 * Pro builds on it instead of carrying its own copy. It is never reached
 * without Pro: every path to it runs through a Destination, and none exists
 * until Pro registers one.
 *
 * What is left here is the seam: an add-on says which destinations it offers
 * and builds the one that was asked for. Nothing answers by default, and then
 * a backup simply stays on the server, which is where it started.
 */
final class Destinations {
	/**
	 * Destinations on offer, as provider key => label.
	 *
	 * @return array<string,string>
	 */
	public static function available(): array {
		$offered = apply_filters( 'nimble_ltc_backup_destinations', array() );
		if ( ! is_array( $offered ) ) {
			return array();
		}
		$clean = array();
		foreach ( $offered as $provider => $label ) {
			$provider = sanitize_key( (string) $provider );
			if ( $provider !== '' && is_string( $label ) && $label !== '' ) {
				$clean[ $provider ] = $label;
			}
		}
		return $clean;
	}

	public static function offers( string $provider ): bool {
		return isset( self::available()[ $provider ] );
	}

	public function __construct( private readonly BackupConnections $connections ) {}

	/** @param array<string,mixed> $backupSettings */
	public function make( string $provider, array $backupSettings ): Destination {
		/**
		 * Builds the destination a provider name stands for.
		 *
		 * @param Destination|null      $destination  Null until an add-on builds one.
		 * @param string                $provider     The key from the settings.
		 * @param array<string,mixed>   $backupSettings
		 * @param BackupConnections     $connections  Where the credentials are kept.
		 */
		$destination = apply_filters( 'nimble_ltc_backup_destination', null, $provider, $backupSettings, $this->connections );
		if ( $destination instanceof Destination ) {
			return $destination;
		}
		throw new RuntimeException( 'Sending backups off this server requires Lead to Cash Pro.' );
	}
}
