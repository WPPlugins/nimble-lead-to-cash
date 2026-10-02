<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services\Backup;

use RuntimeException;

/** The small amount of HTTP plumbing the destinations share. */
final class Http {
	/**
	 * @param array<string,mixed> $args
	 * @return array{code:int,body:string,headers:array<string,string>}
	 */
	public static function request( string $method, string $url, array $args = array() ): array {
		$args['method']  = $method;
		$args['timeout'] = $args['timeout'] ?? 60;
		$response        = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( esc_html( $response->get_error_message() ) );
		}
		$headers = array();
		foreach ( (array) wp_remote_retrieve_headers( $response ) as $key => $value ) {
			$headers[ strtolower( (string) $key ) ] = is_array( $value ) ? (string) end( $value ) : (string) $value;
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'headers' => $headers,
		);
	}

	/** @param array{code:int,body:string} $response */
	public static function ok( array $response ): bool {
		return $response['code'] >= 200 && $response['code'] < 300;
	}

	/** @return array<string,mixed> */
	public static function json( string $body ): array {
		$decoded = json_decode( $body, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/** The service's own explanation, trimmed to something that fits a status line. */
	public static function reason( string $body ): string {
		$json = self::json( $body );
		$error = $json['error'] ?? null;
		if ( is_array( $error ) ) {
			$text = (string) ( $error['message'] ?? $error['code'] ?? '' );
		} else {
			$text = trim( (string) $error . ' ' . (string) ( $json['error_description'] ?? $json['error_summary'] ?? $json['message'] ?? '' ) );
		}
		if ( '' === trim( $text ) ) {
			$text = wp_strip_all_tags( $body );
		}
		return mb_substr( trim( $text ), 0, 240 );
	}

	public static function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	public static function readFile( string $path ): string {
		$bytes = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local backup file created by this plugin.
		if ( ! is_string( $bytes ) ) {
			throw new RuntimeException( 'The backup file could not be read.' );
		}
		return $bytes;
	}

	/** Joins folder and file into a forward-slash path without doubled or missing slashes. */
	public static function join( string $folder, string $name, bool $leadingSlash = true ): string {
		$folder = trim( str_replace( '\\', '/', $folder ), '/' );
		$path   = ( '' === $folder ? '' : $folder . '/' ) . ltrim( $name, '/' );
		return $leadingSlash ? '/' . $path : $path;
	}
}
