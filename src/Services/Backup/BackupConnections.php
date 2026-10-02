<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

use NimblePlugins\LeadToCash\Services\Crypto;

/**
 * Credentials for the places a backup can be sent: Dropbox, Google Drive,
 * OneDrive / SharePoint, SFTP and a webhook.
 *
 * Every secret is encrypted with the installation key before it is stored and
 * none of them is ever returned to the browser - public() says only whether a
 * secret is set, with a length and four leading characters so a mistyped paste
 * can be seen rather than guessed at.
 *
 * The option key predates the backup destinations: it was the document archive's
 * settings, and an existing Dropbox connection is read from it unchanged. Lead
 * to Cash Pro keeps its own document-archive fields in the same option; this
 * class leaves keys it does not own alone.
 */
final class BackupConnections implements DropboxCredentials {
	public const OPTION = 'nimble_ltc_document_archive_settings';

	public const PROVIDERS = array( 'dropbox', 'google_drive', 'onedrive', 'sftp', 'webhook' );

	/** Secret input field => stored cipher key. */
	private const SECRETS = array(
		'dropbox_token'          => 'dropbox_token_cipher',
		'dropbox_app_secret'     => 'dropbox_app_secret_cipher',
		'dropbox_refresh_token'  => 'dropbox_refresh_token_cipher',
		'google_service_account' => 'google_service_account_cipher',
		'google_client_secret'   => 'google_client_secret_cipher',
		'google_refresh_token'   => 'google_refresh_token_cipher',
		'microsoft_client_secret' => 'microsoft_client_secret_cipher',
		'sftp_password'          => 'sftp_password_cipher',
		'sftp_private_key'       => 'sftp_private_key_cipher',
		'webhook_token'          => 'webhook_token_cipher',
	);

	/** Plain text fields this class owns. */
	private const TEXT = array(
		'dropbox_app_key', 'google_auth', 'google_client_id', 'google_folder_id',
		'microsoft_tenant_id', 'microsoft_client_id', 'microsoft_drive_id', 'microsoft_user',
		'sftp_host', 'sftp_username', 'sftp_host_key',
	);

	public function __construct( private readonly Crypto $crypto ) {}

	/** @return array<string,string> Decrypted, for server-side use only. */
	public function get(): array {
		$stored = $this->stored();
		$out    = array();
		foreach ( self::TEXT as $key ) {
			$out[ $key ] = sanitize_text_field( (string) ( $stored[ $key ] ?? '' ) );
		}
		foreach ( self::SECRETS as $field => $cipher ) {
			$out[ $field ] = $this->decrypt( (string) ( $stored[ $cipher ] ?? '' ) );
		}
		if ( ! in_array( $out['google_auth'], array( 'oauth', 'service_account' ), true ) ) {
			$out['google_auth'] = '' === $out['google_service_account'] && '' !== $out['google_refresh_token'] ? 'oauth' : 'service_account';
		}
		$out['sftp_port'] = (string) max( 1, min( 65535, (int) ( $stored['sftp_port'] ?? 22 ) ) );
		$out['webhook_url'] = esc_url_raw( (string) ( $stored['webhook_url'] ?? '' ) );
		foreach ( self::PROVIDERS as $provider ) {
			$out[ $provider . '_verified_at' ] = sanitize_text_field( (string) ( $stored[ $this->verifiedKey( $provider ) ] ?? '' ) );
		}
		return $out;
	}

	/** @return array<string,mixed> What the settings screen may see. */
	public function public(): array {
		$s   = $this->get();
		$out = array();
		foreach ( self::TEXT as $key ) {
			$out[ $key ] = $s[ $key ];
		}
		$out['sftp_port']   = $s['sftp_port'];
		$out['webhook_url'] = $s['webhook_url'];
		foreach ( array_keys( self::SECRETS ) as $field ) {
			$out[ $field . '_set' ]  = '' !== trim( $s[ $field ] );
			$out[ $field . '_hint' ] = $this->hint( $s[ $field ] );
		}
		foreach ( self::PROVIDERS as $provider ) {
			$out[ $provider . '_configured' ]  = $this->configured( $provider, $s );
			$out[ $provider . '_verified_at' ] = $s[ $provider . '_verified_at' ];
		}
		// Kept for screens written before the backup destinations existed.
		$out['dropbox_renews']    = $this->dropboxRenews( $s );
		$out['dropbox_connected'] = $out['dropbox_configured'];
		return $out;
	}

	/**
	 * @param array<string,mixed> $raw Only keys present are changed. An empty
	 *                                 secret keeps the stored one.
	 * @return array<string,mixed>
	 */
	public function save( array $raw ): array {
		$stored  = $this->stored();
		$changed = array();
		$hostChanged = array_key_exists( 'sftp_host', $raw ) && ( $stored['sftp_host'] ?? '' ) !== sanitize_text_field( (string) $raw['sftp_host'] );
		foreach ( self::TEXT as $key ) {
			if ( 'google_auth' !== $key && array_key_exists( $key, $raw ) ) {
				$value = 'sftp_host_key' === $key ? trim( sanitize_text_field( (string) $raw[ $key ] ) ) : sanitize_text_field( (string) $raw[ $key ] );
				if ( ( $stored[ $key ] ?? '' ) !== $value ) {
					$changed[] = $this->providerOf( $key );
				}
				$stored[ $key ] = $value;
			}
		}
		// A different server is a different host key; the pin belongs to the old one.
		if ( $hostChanged && ! array_key_exists( 'sftp_host_key', $raw ) ) {
			$stored['sftp_host_key'] = '';
		}
		if ( array_key_exists( 'google_auth', $raw ) ) {
			$auth = 'oauth' === $raw['google_auth'] ? 'oauth' : 'service_account';
			if ( ( $stored['google_auth'] ?? '' ) !== $auth ) {
				$changed[] = 'google_drive';
			}
			$stored['google_auth'] = $auth;
		}
		if ( array_key_exists( 'sftp_port', $raw ) ) {
			$port = max( 1, min( 65535, (int) $raw['sftp_port'] ) );
			if ( (int) ( $stored['sftp_port'] ?? 22 ) !== $port ) {
				$changed[] = 'sftp';
			}
			$stored['sftp_port'] = $port;
		}
		if ( array_key_exists( 'webhook_url', $raw ) ) {
			$url = esc_url_raw( (string) $raw['webhook_url'] );
			if ( ( $stored['webhook_url'] ?? '' ) !== $url ) {
				$changed[] = 'webhook';
			}
			$stored['webhook_url'] = $url;
		}
		foreach ( self::SECRETS as $field => $cipher ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				continue;
			}
			$value = 'sftp_private_key' === $field || 'google_service_account' === $field ? trim( (string) $raw[ $field ] ) : trim( sanitize_text_field( (string) $raw[ $field ] ) );
			if ( '' !== $value ) {
				$stored[ $cipher ] = $this->crypto->encrypt( $value );
				$changed[]         = $this->providerOf( $field );
			}
		}
		foreach ( array_keys( $raw ) as $key ) {
			if ( is_string( $key ) && str_starts_with( $key, 'clear_' ) && ! empty( $raw[ $key ] ) ) {
				$field = substr( $key, 6 );
				if ( isset( self::SECRETS[ $field ] ) ) {
					$stored[ self::SECRETS[ $field ] ] = '';
					$changed[]                         = $this->providerOf( $field );
				}
			}
		}
		// A changed credential is an untested one, and invalidates any cached access token.
		foreach ( array_unique( array_filter( $changed ) ) as $provider ) {
			unset( $stored[ $this->verifiedKey( $provider ) ] );
			$this->forgetAccessToken( $provider );
		}
		update_option( self::OPTION, $stored, false );
		return $this->public();
	}

	public function configured( string $provider, ?array $s = null ): bool {
		$s = $s ?? $this->get();
		return match ( $provider ) {
			'dropbox'      => $this->dropboxRenews( $s ) || '' !== trim( $s['dropbox_token'] ),
			'google_drive' => '' !== $s['google_folder_id'] && ( 'oauth' === $s['google_auth']
				? '' !== $s['google_client_id'] && '' !== $s['google_client_secret'] && '' !== $s['google_refresh_token']
				: '' !== $s['google_service_account'] ),
			'onedrive'     => '' !== $s['microsoft_tenant_id'] && '' !== $s['microsoft_client_id'] && '' !== $s['microsoft_client_secret'],
			'sftp'         => '' !== $s['sftp_host'] && '' !== $s['sftp_username'] && ( '' !== $s['sftp_password'] || '' !== $s['sftp_private_key'] ),
			'webhook'      => '' !== $s['webhook_url'],
			default        => false,
		};
	}

	public function markVerified( string $provider ): void {
		$stored                                  = $this->stored();
		$stored[ $this->verifiedKey( $provider ) ] = gmdate( 'c' );
		update_option( self::OPTION, $stored, false );
	}

	/** Pins the SFTP server's host key the first time a connection succeeds. */
	public function pinSftpHostKey( string $fingerprint ): void {
		$stored                  = $this->stored();
		$stored['sftp_host_key'] = $fingerprint;
		update_option( self::OPTION, $stored, false );
	}

	/*
	 * Short-lived access tokens are cached the way the credentials that mint
	 * them are kept: encrypted. A transient otherwise sits in the options table
	 * in plain text, and a token that opens the same folder is no exception
	 * because it expires within the hour.
	 */
	public function cachedAccessToken( string $provider = 'dropbox' ): string {
		$cipher = get_transient( $this->tokenCache( $provider ) );
		return is_string( $cipher ) ? $this->decrypt( $cipher ) : '';
	}

	public function cacheAccessToken( string $token, int $lifetime, string $provider = 'dropbox' ): void {
		if ( '' === trim( $token ) ) {
			return;
		}
		set_transient( $this->tokenCache( $provider ), $this->crypto->encrypt( $token ), max( 60, $lifetime ) );
	}

	public function forgetAccessToken( string $provider = 'dropbox' ): void {
		delete_transient( $this->tokenCache( $provider ) );
	}

	/** @param array<string,string> $s */
	private function dropboxRenews( array $s ): bool {
		return '' !== trim( $s['dropbox_app_key'] ) && '' !== trim( $s['dropbox_app_secret'] ) && '' !== trim( $s['dropbox_refresh_token'] );
	}

	private function tokenCache( string $provider ): string {
		// The Dropbox key is the one earlier versions wrote.
		return 'dropbox' === $provider ? 'nimble_ltc_dropbox_access_token' : 'nimble_ltc_' . sanitize_key( $provider ) . '_access_token';
	}

	private function verifiedKey( string $provider ): string {
		// Earlier versions used these two names.
		return match ( $provider ) {
			'google_drive' => 'google_verified_at',
			'onedrive'     => 'microsoft_verified_at',
			default        => $provider . '_verified_at',
		};
	}

	private function providerOf( string $field ): string {
		return match ( true ) {
			str_starts_with( $field, 'dropbox_' )   => 'dropbox',
			str_starts_with( $field, 'google_' )    => 'google_drive',
			str_starts_with( $field, 'microsoft_' ) => 'onedrive',
			str_starts_with( $field, 'sftp_' )      => 'sftp',
			str_starts_with( $field, 'webhook_' )   => 'webhook',
			default                                 => '',
		};
	}

	/** @return array<string,mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	private function hint( string $secret ): string {
		$secret = trim( $secret );
		if ( '' === $secret ) {
			return '';
		}
		return mb_substr( $secret, 0, 4 ) . '… (' . mb_strlen( $secret ) . ')';
	}

	private function decrypt( string $cipher ): string {
		if ( '' === trim( $cipher ) ) {
			return '';
		}
		try {
			return $this->crypto->decrypt( $cipher );
		} catch ( \Throwable ) {
			return '';
		}
	}
}
