<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Localization;

/**
 * Resolves the interface language, separate from the business/economic locale.
 *
 * Hierarchy:
 *   - Backend (admin) UI  = the LTC backend override, else the WordPress language.
 *   - Frontend (app) UI   = the per-user personal choice, else the backend language.
 *
 * "auto" means "inherit from the level above" (WordPress for the backend, the
 * backend language for the frontend). Only 'en_US' and 'da_DK' are supported;
 * anything else falls back to English.
 */
final class Locale {

	public const AUTO      = 'auto';
	public const OPTION    = 'nimble_ltc_company_settings';
	public const USER_META = 'nimble_ltc_frontend_locale';

	/** Map the active WordPress locale to a supported UI locale. */
	public static function fromWordPress(): string {
		$wp = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return str_starts_with( (string) $wp, 'da' ) ? EconomicProfile::DANISH : EconomicProfile::ENGLISH;
	}

	/** Backend/admin interface language: LTC override, else WordPress. */
	public static function backend(): string {
		$settings = get_option( self::OPTION, array() );
		$choice   = is_array( $settings ) ? (string) ( $settings['admin_locale'] ?? self::AUTO ) : self::AUTO;

		return self::isSupported( $choice ) ? $choice : self::fromWordPress();
	}

	/** Frontend/app interface language for a user: personal choice, else backend. */
	public static function frontend( int $userId = 0 ): string {
		$userId = $userId > 0 ? $userId : get_current_user_id();
		$choice = $userId > 0 ? (string) get_user_meta( $userId, self::USER_META, true ) : '';

		return self::isSupported( $choice ) ? $choice : self::backend();
	}

	/**
	 * Locale for the current request context: backend language in wp-admin,
	 * frontend (per-user) language everywhere else (app page + REST).
	 */
	public static function forContext(): string {
		return is_admin() ? self::backend() : self::frontend();
	}

	public static function isSupported( string $locale ): bool {
		return in_array( $locale, array( EconomicProfile::ENGLISH, EconomicProfile::DANISH ), true );
	}

	/** Sanitize a stored choice: 'auto' | 'en_US' | 'da_DK'. */
	public static function sanitizeChoice( mixed $value ): string {
		$value = (string) $value;
		return self::isSupported( $value ) || self::AUTO === $value ? $value : self::AUTO;
	}
}
