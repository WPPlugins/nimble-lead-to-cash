<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/** When backups run, where they go and how many are kept on the server. */
final class BackupSettings {
	private const OPTION = 'nimble_ltc_backup_settings';

	public const PROVIDERS = array( 'local', 'dropbox', 'google_drive', 'onedrive', 'sftp', 'webhook' );
	private const INTERVALS = array( 'manual', 'daily', 'weekly', 'monthly' );

	/** @return array<string,mixed> */
	public function get(): array {
		$s = get_option( self::OPTION, array() );
		$s        = is_array( $s ) ? $s : array();
		$provider = (string) ( $s['provider'] ?? 'local' );
		$interval = (string) ( $s['interval'] ?? 'daily' );
		$time     = (string) ( $s['time'] ?? '03:00' );
		return array(
			'enabled'       => ! empty( $s['enabled'] ),
			'provider'      => in_array( $provider, self::PROVIDERS, true ) ? $provider : 'local',
			'interval'      => in_array( $interval, self::INTERVALS, true ) ? $interval : 'daily',
			'time'          => preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time ) ? $time : '03:00',
			'retention'     => max( 1, min( 100, (int) ( $s['retention'] ?? 30 ) ) ),
			'dropbox_path'  => $this->folder( (string) ( $s['dropbox_path'] ?? '/Backup' ), '/Backup' ),
			'onedrive_path' => trim( $this->folder( (string) ( $s['onedrive_path'] ?? 'Backup' ), '/Backup' ), '/' ),
			'sftp_path'     => $this->folder( (string) ( $s['sftp_path'] ?? '/backup' ), '/backup' ),
			'last_backup'   => sanitize_text_field( (string) ( $s['last_backup'] ?? '' ) ),
			'last_status'   => sanitize_text_field( (string) ( $s['last_status'] ?? '' ) ),
		);
	}

	/**
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public function save( array $raw ): array {
		$s = $this->get();
		foreach ( array( 'enabled', 'provider', 'interval', 'time', 'retention', 'dropbox_path', 'onedrive_path', 'sftp_path' ) as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$s[ $key ] = $raw[ $key ];
			}
		}
		$s['enabled']       = ! empty( $s['enabled'] );
		$s['provider']      = in_array( $s['provider'], self::PROVIDERS, true ) ? $s['provider'] : 'local';
		$s['interval']      = in_array( $s['interval'], self::INTERVALS, true ) ? $s['interval'] : 'daily';
		$s['time']          = preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) $s['time'] ) ? $s['time'] : '03:00';
		$s['retention']     = max( 1, min( 100, (int) $s['retention'] ) );
		$s['dropbox_path']  = $this->folder( (string) $s['dropbox_path'], '/Backup' );
		$s['onedrive_path'] = trim( $this->folder( (string) $s['onedrive_path'], '/Backup' ), '/' );
		$s['sftp_path']     = $this->folder( (string) $s['sftp_path'], '/backup' );
		update_option( self::OPTION, $s, false );
		return $this->get();
	}

	public function mark( string $status ): void {
		$s                = get_option( self::OPTION, array() );
		$s                = is_array( $s ) ? $s : array();
		$s['last_backup'] = current_time( 'mysql' );
		$s['last_status'] = mb_substr( $status, 0, 300 );
		update_option( self::OPTION, $s, false );
	}

	private function folder( string $path, string $fallback ): string {
		$path = '/' . trim( str_replace( '\\', '/', sanitize_text_field( $path ) ), '/' );
		return '/' === $path ? $fallback : $path;
	}
}
