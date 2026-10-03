<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Auth;


// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Session reads and revocations must use authoritative fresh data; caching could delay security-sensitive revocation.
use WP_Error;
use WP_User;

final class SessionService {

	/**
	 * En udløbet session er ikke det samme som manglende adgang.
	 *
	 * Hver skrivevej spurgte om begge dele på én linje og svarede "du har ikke
	 * adgang til at ændre data". Den, der havde haft formularen åben i otte
	 * timer, fik altså at vide, at han manglede rettigheder, han hele tiden
	 * havde haft - og hverken hvorfor eller hvad han skulle gøre ved det.
	 *
	 * 401 frem for 403, fordi det er præcis forskellen: ingen ved hvem du er,
	 * ikke du må det ikke.
	 */
	public static function sessionExpired(): WP_Error {
		return new WP_Error(
			'nimble_ltc_unauthorized',
			'Your session has expired. Sign in again to save.',
			array( 'status' => 401 )
		);
	}

	private const COOKIE = 'nimble_ltc_session';

	/*
	 * The session slides. IDLE_TTL is how long it survives WITHOUT being used;
	 * every authenticated request pushes it forward again, throttled to the
	 * same five-minute interval as last_seen_at so an active hour costs one
	 * write, not a hundred.
	 *
	 * Before 03-10-2026 this was a flat eight hours from the moment of signing
	 * in, never extended - so a working day that started at eight ended with
	 * being thrown out at four, mid-task, with a two-factor code to find. The
	 * clock now runs from the last use, not from the sign-in.
	 *
	 * MAX_LIFETIME is the ceiling that sliding must not defeat: however much a
	 * session is used, it stops being valid 90 days after it was created, and
	 * the password and second factor are asked for again.
	 */
	private const IDLE_TTL            = 1209600; // 14 days without use.
	private const MAX_LIFETIME        = 7776000; // 90 days from sign-in, used or not.
	private const LAST_SEEN_INTERVAL  = 300;     // Avoid a write on every authenticated REST check.

	/** @var array<string,mixed>|null */
	private ?array $validatedSessionMemo = null;
	private bool $validatedSessionResolved = false;
	private ?WP_User $currentUserMemo = null;
	private bool $currentUserResolved = false;

	/** @return array{user:WP_User,csrf:string}|WP_Error */
	/**
	 * @param string $otp Optional one-time code. Handed to Nimble Security's
	 *                    `nimble_security_two_factor_code` filter so accounts
	 *                    with two-factor authentication can sign in here too.
	 */
	public function login( string $username, string $password, string $otp = '', bool $rememberDevice = false ): array|WP_Error {
		$rateKey  = 'nimble_ltc_login_' . hash( 'sha256', strtolower( trim( $username ) ) . '|' . $this->remoteAddressToken() );
		$attempts = (int) get_transient( $rateKey );
		if ( $attempts >= 8 ) {
			return new WP_Error( 'nimble_ltc_rate_limited', 'Too many sign-in attempts. Please try again later.', array( 'status' => 429 ) );
		}

		$otp        = preg_replace( '/\s+/', '', $otp ) ?? '';
		$otpFilter  = static fn ( mixed $code ): string => $otp !== '' ? $otp : (string) $code;
		/*
		 * The second factor is posted by this form, not by wp-login, so the
		 * choice to remember the device has to travel the same way the code
		 * does. Nimble Security decides whether it honours it.
		 */
		$rememberFilter = static fn ( mixed $requested ): bool => $rememberDevice ? true : (bool) $requested;
		add_filter( 'nimble_security_two_factor_code', $otpFilter, 10, 1 );
		add_filter( 'nimble_security_two_factor_remember_device', $rememberFilter, 10, 1 );
		try {
			$user = wp_authenticate( $username, $password );
		} finally {
			remove_filter( 'nimble_security_two_factor_code', $otpFilter, 10 );
			remove_filter( 'nimble_security_two_factor_remember_device', $rememberFilter, 10 );
		}

		if ( is_wp_error( $user ) ) {
			$codes = $user->get_error_codes();
			if ( in_array( 'nimble_security_2fa_required', $codes, true ) ) {
				// Password accepted; the account needs its second factor. Not a failed attempt.
				return new WP_Error(
					'nimble_ltc_2fa_required',
					'Enter the code from your authenticator app or a recovery code.',
					array( 'status' => 401, 'requires_otp' => true )
				);
			}
			if ( in_array( 'nimble_security_2fa_invalid', $codes, true ) ) {
				set_transient( $rateKey, $attempts + 1, 15 * MINUTE_IN_SECONDS );
				return new WP_Error( 'nimble_ltc_2fa_invalid', 'The two-factor code is invalid or expired.', array( 'status' => 401, 'requires_otp' => true ) );
			}
			if ( in_array( 'nimble_security_2fa_locked', $codes, true ) ) {
				return new WP_Error( 'nimble_ltc_2fa_locked', 'Too many invalid two-factor codes. Try again in about 10 minutes.', array( 'status' => 429, 'requires_otp' => true ) );
			}
		}
		if ( is_wp_error( $user ) || ! $user instanceof WP_User || ! user_can( $user, 'nimble_ltc_access' ) ) {
			set_transient( $rateKey, $attempts + 1, 15 * MINUTE_IN_SECONDS );
			return new WP_Error( 'nimble_ltc_login_failed', 'The sign-in could not be authenticated.', array( 'status' => 401 ) );
		}

		delete_transient( $rateKey );

		$selector = bin2hex( random_bytes( 16 ) );
		$verifier = bin2hex( random_bytes( 32 ) );
		$csrf     = bin2hex( random_bytes( 32 ) );
		$now      = current_time( 'mysql', true );
		$expires  = gmdate( 'Y-m-d H:i:s', time() + self::IDLE_TTL );

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'nimble_ltc_sessions',
			array(
				'selector_hash' => hash( 'sha256', $selector ),
				'verifier_hash' => password_hash( $verifier, PASSWORD_DEFAULT ),
				'csrf_hash'     => hash( 'sha256', $csrf ),
				'user_id'       => $user->ID,
				'expires_at'    => $expires,
				'last_seen_at'  => $now,
				'created_at'    => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		$this->setCookie( $selector . '.' . $verifier, time() + self::IDLE_TTL );
		return array(
			'user' => $user,
			'csrf' => $csrf,
		);
	}

	public function logout(): void {
		$this->resetRequestMemo();
		$token = $this->cookieToken();
		if ( $token !== null ) {
			[$selector] = explode( '.', $token, 2 );
			global $wpdb;
			$wpdb->update(
				$wpdb->prefix . 'nimble_ltc_sessions',
				array( 'revoked_at' => current_time( 'mysql', true ) ),
				array( 'selector_hash' => hash( 'sha256', $selector ) ),
				array( '%s' ),
				array( '%s' )
			);
		}

		$this->setCookie( '', time() - HOUR_IN_SECONDS );
	}

	public function currentUser(): ?WP_User {
		if ( $this->currentUserResolved ) {
			return $this->currentUserMemo;
		}

		$this->currentUserResolved = true;
		$session = $this->validatedSession();
		if ( $session === null ) {
			return null;
		}

		$user = get_user_by( 'id', (int) $session['user_id'] );
		if ( ! $user instanceof WP_User || ! user_can( $user, 'nimble_ltc_access' ) ) {
			return null;
		}

		wp_set_current_user( $user->ID );
		$this->currentUserMemo = $user;
		return $user;
	}

	public function requireCsrf( string $token ): bool {
		$session = $this->validatedSession();
		return $session !== null && hash_equals( (string) $session['csrf_hash'], hash( 'sha256', $token ) );
	}

	public function refreshCsrf(): ?string {
		$session = $this->validatedSession();
		if ( $session === null ) {
			return null;
		}

		$csrf = bin2hex( random_bytes( 32 ) );

		global $wpdb;
		$csrfHash = hash( 'sha256', $csrf );
		$updated  = $wpdb->update(
			$wpdb->prefix . 'nimble_ltc_sessions',
			array( 'csrf_hash' => $csrfHash ),
			array( 'id' => (int) $session['id'] ),
			array( '%s' ),
			array( '%d' )
		);

		if ( $updated === false ) {
			return null;
		}

		if ( is_array( $this->validatedSessionMemo ) ) {
			$this->validatedSessionMemo['csrf_hash'] = $csrfHash;
		}
		return $csrf;
	}

	/** @return array<string,mixed>|null */
	private function validatedSession(): ?array {
		if ( $this->validatedSessionResolved ) {
			return $this->validatedSessionMemo;
		}
		$this->validatedSessionResolved = true;

		$token = $this->cookieToken();
		if ( $token === null || preg_match( '/^[a-f0-9]{32}\.[a-f0-9]{64}$/', $token ) !== 1 ) {
			return null;
		}

		[$selector, $verifier] = explode( '.', $token, 2 );

		global $wpdb;
		$table = $wpdb->prefix . 'nimble_ltc_sessions';
		$now   = current_time( 'mysql', true );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE selector_hash = %s AND revoked_at IS NULL AND expires_at > %s LIMIT 1',
				$table,
				hash( 'sha256', $selector ),
				$now
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || ! password_verify( $verifier, (string) $row['verifier_hash'] ) ) {
			return null;
		}

		/*
		 * last_seen_at is activity telemetry, not an authorization boundary.
		 * Throttle it to once every five minutes per session instead of writing
		 * on every permission_callback/currentUser()/CSRF lookup.
		 */
		$lastSeen = strtotime( (string) ( $row['last_seen_at'] ?? '' ) );
		if ( $lastSeen === false || $lastSeen <= time() - self::LAST_SEEN_INTERVAL ) {
			$fields = array( 'last_seen_at' => $now );
			$format = array( '%s' );

			/*
			 * The same write renews the session. The new expiry is the idle
			 * window from now, capped at MAX_LIFETIME from created_at, and it
			 * is only written when it actually moves the deadline forward -
			 * a session in its last days stops sliding rather than creeping
			 * past the ceiling.
			 */
			$created = strtotime( (string) ( $row['created_at'] ?? '' ) );
			$ceiling = $created === false ? null : $created + self::MAX_LIFETIME;
			$renewed = time() + self::IDLE_TTL;
			if ( $ceiling !== null && $renewed > $ceiling ) {
				$renewed = $ceiling;
			}
			$current = strtotime( (string) ( $row['expires_at'] ?? '' ) );
			if ( $current === false || $renewed > $current ) {
				$fields['expires_at'] = gmdate( 'Y-m-d H:i:s', $renewed );
				$format[]             = '%s';
				$row['expires_at']    = $fields['expires_at'];

				/*
				 * The cookie has to follow, or the browser would drop it while
				 * the row was still valid. Guarded, because a session can also
				 * be validated from a context that has already sent output.
				 */
				if ( ! headers_sent() ) {
					$this->setCookie( $token, $renewed );
				}
			}

			$wpdb->update(
				$table,
				$fields,
				array( 'id' => (int) $row['id'] ),
				$format,
				array( '%d' )
			);
			$row['last_seen_at'] = $now;
		}

		$this->validatedSessionMemo = $row;
		return $row;
	}

	private function resetRequestMemo(): void {
		$this->validatedSessionMemo     = null;
		$this->validatedSessionResolved = false;
		$this->currentUserMemo          = null;
		$this->currentUserResolved      = false;
	}

	private function cookieToken(): ?string {
		$value = isset( $_COOKIE[ self::COOKIE ] )
			? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) )
			: null;
		return is_string( $value ) && $value !== '' ? $value : null;
	}

	private function setCookie( string $value, int $expires ): void {
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'secure'   => true,
				'httponly' => true,
				'samesite' => 'Strict',
			)
		);
	}


	private function remoteAddressToken(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) )
			: 'unknown';
		return hash_hmac( 'sha256', $address, wp_salt( 'auth' ) );
	}
}
