<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use RuntimeException;
use SodiumException;

final class Crypto {

	private const PREFIX      = 'v1:';
	private const KEY_OPTION  = 'nimble_ltc_encryption_key';
	private const KEY_CONSTANT = 'NIMBLE_LTC_ENCRYPTION_KEY_B64';

	private static ?string $resolvedKey = null;
	private static bool $keyResolved = false;

	/**
	 * Make sure an encryption key exists.
	 *
	 * Resolution order is wp-config.php constant, then database option.
	 */
	public function ensureKey(): void {
		if ( $this->configuredKey() !== null ) {
			return;
		}

		if (
			! defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' )
			|| ! function_exists( 'sodium_crypto_secretbox' )
			|| ! function_exists( 'sodium_crypto_secretbox_open' )
		) {
			throw new RuntimeException( 'The PHP Sodium extension is not available on the server.' );
		}

		$encoded = base64_encode( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
		if ( ! update_option( self::KEY_OPTION, $encoded, false ) && get_option( self::KEY_OPTION ) !== $encoded ) {
			throw new RuntimeException( 'The encryption key could not be stored.' );
		}

		self::$resolvedKey  = null;
		self::$keyResolved  = false;
		if ( $this->configuredKey() === null ) {
			throw new RuntimeException( 'The created encryption key could not be validated.' );
		}
	}

	/**
	 * Where the key currently lives: "constant", "option" or "" when there is none.
	 *
	 * Used by the admin notice that offers to move the key into wp-config.php.
	 */
	public function keySource(): string {
		if ( defined( self::KEY_CONSTANT ) && $this->decodeKey( (string) constant( self::KEY_CONSTANT ) ) !== null ) {
			return 'constant';
		}
		$stored = get_option( self::KEY_OPTION, '' );
		return is_string( $stored ) && $this->decodeKey( $stored ) !== null ? 'option' : '';
	}

	/**
	 * The key in the form it should be pasted into wp-config.php.
	 *
	 * Only ever returned to an administrator who is already allowed to read it.
	 */
	public function exportableKey(): string {
		$stored = get_option( self::KEY_OPTION, '' );
		return is_string( $stored ) && $this->decodeKey( $stored ) !== null ? $stored : '';
	}

	/**
	 * Drop the database copy once the same key is defined in wp-config.php.
	 *
	 * Refuses unless the constant is present AND byte-identical, so the key can
	 * never be deleted while it is the only copy.
	 */
	public function forgetDatabaseKey(): bool {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return false;
		}
		$constant = $this->decodeKey( (string) constant( self::KEY_CONSTANT ) );
		$stored   = get_option( self::KEY_OPTION, '' );
		$option   = is_string( $stored ) ? $this->decodeKey( $stored ) : null;
		if ( $constant === null || $option === null || ! hash_equals( $option, $constant ) ) {
			return false;
		}
		delete_option( self::KEY_OPTION );
		self::$resolvedKey = null;
		self::$keyResolved = false;
		return $this->configuredKey() !== null;
	}

	public function isReady(): bool {
		try {
			$this->key();
			return function_exists( 'sodium_crypto_secretbox' );
		} catch ( RuntimeException ) {
			return false;
		}
	}

	/** @param array<string,mixed> $payload */
	public function encryptArray( array $payload ): string {
		return $this->encrypt( (string) wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/** @return array<string,mixed> */
	public function decryptArray( ?string $ciphertext ): array {
		if ( $ciphertext === null || $ciphertext === '' ) {
			return array();
		}

		$decoded = json_decode( $this->decrypt( $ciphertext ), true );
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'The decrypted payload is not valid JSON.' );
		}

		return $decoded;
	}

	public function encrypt( string $plaintext ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $this->key() );
		} catch ( SodiumException $exception ) {
			throw new RuntimeException( 'Encryption failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous Throwable is not rendered.
		}

		return self::PREFIX . base64_encode( $nonce . $cipher );
	}

	public function decrypt( string $encoded ): string {
		if ( ! str_starts_with( $encoded, self::PREFIX ) ) {
			throw new RuntimeException( 'Unknown encryption format.' );
		}

		$binary = base64_decode( substr( $encoded, strlen( self::PREFIX ) ), true );
		if ( $binary === false || strlen( $binary ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			throw new RuntimeException( 'The encrypted payload is invalid.' );
		}

		$nonce  = substr( $binary, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $binary, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		try {
			$plaintext = sodium_crypto_secretbox_open( $cipher, $nonce, $this->key() );
		} catch ( SodiumException $exception ) {
			throw new RuntimeException( 'Decryption failed.', 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous Throwable is not rendered.
		}

		if ( $plaintext === false ) {
			throw new RuntimeException( 'The encrypted payload could not be verified.' );
		}

		return $plaintext;
	}

	public function blindIndex( string $value, string $context ): ?string {
		$normalized = $this->normalize( $value, $context );
		if ( $normalized === '' ) {
			return null;
		}

		$indexKey = hash_hkdf( 'sha256', $this->key(), 32, 'nimble-ltc-blind-index-v1:' . $context );
		return hash_hmac( 'sha256', $normalized, $indexKey );
	}

	private function normalize( string $value, string $context ): string {
		$value = trim( strtolower( $value ) );
		if ( $context === 'phone' ) {
			return preg_replace( '/[^0-9+]/', '', $value ) ?? '';
		}
		return $value;
	}

	private function key(): string {
		$key = $this->configuredKey();
		if ( $key === null ) {
			throw new RuntimeException( 'The local encryption key is missing or invalid. Reactivate the plugin to prepare it.' );
		}
		return $key;
	}

	private function configuredKey(): ?string {
		if ( self::$keyResolved ) {
			return self::$resolvedKey;
		}
		self::$keyResolved = true;

		$encoded = null;
		if ( defined( self::KEY_CONSTANT ) ) {
			$encoded = (string) constant( self::KEY_CONSTANT );
		} else {
			$stored = get_option( self::KEY_OPTION, '' );
			$encoded = is_string( $stored ) && $stored !== '' ? $stored : null;
		}

		self::$resolvedKey = $encoded === null ? null : $this->decodeKey( $encoded );
		return self::$resolvedKey;
	}

	/** Decode a base64 key and confirm it is the right length, or null. */
	private function decodeKey( string $encoded ): ?string {
		if ( '' === $encoded || ! defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' ) ) {
			return null;
		}
		$key = base64_decode( $encoded, true );
		return $key !== false && strlen( $key ) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $key : null;
	}
}
