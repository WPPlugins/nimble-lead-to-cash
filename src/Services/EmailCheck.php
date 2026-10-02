<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Catches an email address that cannot be right, before anything is sent to it.
 *
 * Two checks, both free and neither of them a guess about the mailbox itself:
 *
 * - A misspelt domain from the handful people actually use: "gmial.com",
 *   "hotmail.con", "gmail.dk". Typo domains are often registered by someone
 *   else and do accept mail, so this is checked whether or not the domain has
 *   a mail server.
 * - Whether the domain can receive mail at all (an MX record, or an address
 *   record, which is what mail falls back to). "firmaa.dk" does not exist, so
 *   nothing sent there arrives.
 *
 * Neither can tell that jens@ should have been jens1@ - only a bounce can. The
 * mail server is never asked whether the mailbox exists: many answer yes to
 * everything, and asking marks the sender as a spammer.
 */
final class EmailCheck {

	/** Domains people mistype, in no particular order. All real. */
	private const KNOWN = array(
		'gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.dk', 'hotmail.co.uk', 'outlook.com', 'outlook.dk',
		'live.dk', 'live.com', 'live.se', 'live.no', 'msn.com', 'yahoo.com', 'yahoo.dk', 'yahoo.co.uk', 'icloud.com',
		'me.com', 'mac.com', 'mail.dk', 'jubii.dk', 'youmail.dk', 'get2net.dk', 'email.dk', 'ofir.dk', 'stofanet.dk',
		'mail.tele.dk', 'webspeed.dk', 'privat.dk', 'post.tele.dk', 'protonmail.com', 'proton.me', 'gmx.com', 'gmx.de',
		'gmx.net', 'aol.com', 'mail.com', 'hotmail.se', 'hotmail.no', 'outlook.de',
	);

	/** Top-level domains that are almost always a slip of the finger. */
	private const TLD_TYPOS = array(
		'con' => 'com', 'cmo' => 'com', 'ocm' => 'com', 'vom' => 'com', 'xom' => 'com', 'comm' => 'com',
		'coom' => 'com', 'cpm' => 'com', 'dkk' => 'dk', 'ddk' => 'dk', 'kd' => 'dk',
	);

	/**
	 * The domains that exist in name only as a slip: Google has never given
	 * out gmail.dk addresses, and the rest do not take mail.
	 */
	private const WRONG_PROVIDER = array(
		'gmail.dk' => 'gmail.com', 'gmail.co' => 'gmail.com', 'gmail.se' => 'gmail.com', 'gmail.no' => 'gmail.com',
		'icloud.dk' => 'icloud.com', 'outlook.co' => 'outlook.com', 'hotmail.co' => 'hotmail.com',
	);

	/**
	 * @return array{email:string,status:string,issues:list<string>,domain:string,suggestion:string}
	 *   status: ok, warning (probably wrong - ask before sending), invalid
	 *   (cannot be an address), or unknown (the lookup did not answer).
	 *   issues: syntax, typo, no_domain, no_mail (and bounced, from Pro).
	 */
	public function check( string $email ): array {
		$result = $this->checkAddress( $email );
		/**
		 * Lets an add-on say more about the address - Pro adds "bounced" when
		 * mail to it has come back. Only a known shape is kept.
		 *
		 * @param array<string,mixed> $result
		 */
		$filtered = apply_filters( 'nimble_ltc_email_check_result', $result, trim( $email ) );
		if ( is_array( $filtered ) && isset( $filtered['status'], $filtered['issues'] ) && is_array( $filtered['issues'] ) ) {
			$result = $filtered;
		}
		return $result;
	}

	/** @return array{email:string,status:string,issues:list<string>,domain:string,suggestion:string} */
	private function checkAddress( string $email ): array {
		$email  = trim( $email );
		$result = array( 'email' => $email, 'status' => 'ok', 'issues' => array(), 'domain' => '', 'suggestion' => '' );
		if ( $email === '' ) {
			return $result;
		}

		$at = strrpos( $email, '@' );
		// "jens@gmail,com" and "jens@gmail.com." are common and fixable.
		$repaired = $at === false ? $email : substr( $email, 0, $at + 1 ) . rtrim( str_replace( array( ',', ' ' ), array( '.', '' ), substr( $email, $at + 1 ) ), '.' );
		if ( $at === false || ! is_email( $email ) ) {
			$result['status']   = 'invalid';
			$result['issues'][] = 'syntax';
			if ( $repaired !== $email && is_email( $repaired ) ) {
				$result['suggestion'] = $repaired;
			}
			return $result;
		}

		$local  = substr( $email, 0, $at );
		$domain = strtolower( substr( $email, $at + 1 ) );
		$result['domain'] = $domain;

		$mail      = $this->acceptsMail( $domain );
		$suggested = $this->suggestDomain( $domain );
		/*
		 * A short name one letter from a known one - "mall.dk", "mac.dk" - is
		 * as likely to be someone's own domain. It is only called a typo when
		 * it cannot take mail either.
		 */
		if ( $suggested === '' && $mail === false ) {
			$suggested = $this->suggestDomain( $domain, true );
		}
		if ( $suggested !== '' ) {
			$result['status']     = 'warning';
			$result['issues'][]   = 'typo';
			$result['suggestion'] = $local . '@' . $suggested;
		}

		if ( $mail === false ) {
			$result['status']   = 'warning';
			$result['issues'][] = $this->domainExists( $domain ) ? 'no_mail' : 'no_domain';
		} elseif ( $mail === null && $result['status'] === 'ok' ) {
			$result['status'] = 'unknown';
		}
		return $result;
	}

	/** The domain the person probably meant, or '' when this one looks intended. */
	public function suggestDomain( string $domain, bool $loose = false ): string {
		if ( in_array( $domain, self::KNOWN, true ) ) {
			return '';
		}
		if ( isset( self::WRONG_PROVIDER[ $domain ] ) ) {
			return self::WRONG_PROVIDER[ $domain ];
		}
		$dot = strrpos( $domain, '.' );
		if ( $dot !== false ) {
			$tld = substr( $domain, $dot + 1 );
			if ( isset( self::TLD_TYPOS[ $tld ] ) ) {
				$fixed = substr( $domain, 0, $dot + 1 ) . self::TLD_TYPOS[ $tld ];
				$again = $this->suggestDomain( $fixed, $loose );
				return $again !== '' ? $again : $fixed;
			}
		}
		$best = '';
		$bestDistance = PHP_INT_MAX;
		foreach ( self::KNOWN as $known ) {
			$distance = self::distance( $domain, $known );
			if ( $distance < $bestDistance ) {
				$best         = $known;
				$bestDistance = $distance;
			}
		}
		// Two slips in a longer name. A short one only when asked to be loose
		// (the domain takes no mail), and then one slip. Further than that is
		// someone's own domain, and suggesting gmail.com for it would be noise.
		$allowed = strlen( $best ) >= 9 ? 2 : ( $loose ? 1 : 0 );
		return $bestDistance > 0 && $bestDistance <= $allowed ? $best : '';
	}

	/**
	 * true: the domain takes mail. false: it certainly does not. null: the
	 * lookup gave no answer, and nobody is warned on a guess.
	 */
	private function acceptsMail( string $domain ): ?bool {
		$key    = 'nimble_ltc_mx_' . md5( $domain );
		$cached = get_transient( $key );
		if ( $cached === 'yes' || $cached === 'no' ) {
			return $cached === 'yes';
		}
		$answer = $this->lookup( $domain );
		if ( $answer !== null ) {
			set_transient( $key, $answer ? 'yes' : 'no', $answer ? DAY_IN_SECONDS : 6 * HOUR_IN_SECONDS );
		}
		return $answer;
	}

	private function lookup( string $domain ): ?bool {
		/**
		 * Lets a test, or a site behind a resolver that cannot be reached,
		 * answer instead of DNS: return true, false or null.
		 */
		$filtered = apply_filters( 'nimble_ltc_email_domain_accepts_mail', 'ask', $domain );
		if ( $filtered !== 'ask' ) {
			return $filtered === null ? null : (bool) $filtered;
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		// dns_get_record returns [] for a domain that does not exist or has no
		// such record, and false when the lookup itself failed.
		$mx = @dns_get_record( $domain . '.', DNS_MX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $mx === false ) {
			return null;
		}
		if ( is_array( $mx ) && $mx !== array() ) {
			// A "null MX" (RFC 7505): the domain says outright it takes no mail.
			if ( count( $mx ) === 1 && trim( (string) ( $mx[0]['target'] ?? '' ), '.' ) === '' ) {
				return false;
			}
			return true;
		}
		$address = @dns_get_record( $domain . '.', DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $address === false ) {
			return null;
		}
		return is_array( $address ) && $address !== array();
	}

	private function domainExists( string $domain ): bool {
		if ( ! function_exists( 'dns_get_record' ) || has_filter( 'nimble_ltc_email_domain_accepts_mail' ) ) {
			return true;
		}
		$any = @dns_get_record( $domain . '.', DNS_NS | DNS_SOA | DNS_A ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $any === false || ( is_array( $any ) && $any !== array() );
	}

	/** Damerau-Levenshtein (optimal string alignment): a swapped pair costs one. */
	private static function distance( string $a, string $b ): int {
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( abs( $la - $lb ) > 2 ) {
			return 99;
		}
		$d = array();
		for ( $i = 0; $i <= $la; $i++ ) {
			$d[ $i ][0] = $i;
		}
		for ( $j = 0; $j <= $lb; $j++ ) {
			$d[0][ $j ] = $j;
		}
		for ( $i = 1; $i <= $la; $i++ ) {
			for ( $j = 1; $j <= $lb; $j++ ) {
				$cost        = $a[ $i - 1 ] === $b[ $j - 1 ] ? 0 : 1;
				$d[ $i ][ $j ] = min( $d[ $i - 1 ][ $j ] + 1, $d[ $i ][ $j - 1 ] + 1, $d[ $i - 1 ][ $j - 1 ] + $cost );
				if ( $i > 1 && $j > 1 && $a[ $i - 1 ] === $b[ $j - 2 ] && $a[ $i - 2 ] === $b[ $j - 1 ] ) {
					$d[ $i ][ $j ] = min( $d[ $i ][ $j ], $d[ $i - 2 ][ $j - 2 ] + 1 );
				}
			}
		}
		return $d[ $la ][ $lb ];
	}
}
