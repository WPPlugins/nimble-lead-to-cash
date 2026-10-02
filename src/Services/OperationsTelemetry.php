<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * A small, capped, rolling log of outcome events (mail sent/failed, form
 * submission captured/duplicate/failed), kept only so the Operations
 * native health provider can answer "how many in the last 24 hours" and
 * "when was the last one" without reading customer data — only channel,
 * outcome and a timestamp are stored.
 */
final class OperationsTelemetry {
	private const OPTION           = 'nimble_ltc_operations_telemetry';
	private const MAX_ENTRIES      = 500;
	private const RETENTION_HOURS  = 48;

	public static function record( string $channel, string $outcome ): void {
		$entries   = self::all();
		$entries[] = array(
			'channel' => sanitize_key( $channel ),
			'outcome' => sanitize_key( $outcome ),
			'at'      => current_time( 'mysql', true ),
		);

		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_HOURS * HOUR_IN_SECONDS );
		$entries = array_values( array_filter( $entries, static fn( array $e ): bool => (string) ( $e['at'] ?? '' ) >= $cutoff ) );
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, -self::MAX_ENTRIES );
		}
		update_option( self::OPTION, $entries, false );
	}

	public static function countSince( string $channel, string $outcome, int $hours ): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $hours ) * HOUR_IN_SECONDS );
		$count  = 0;
		foreach ( self::all() as $entry ) {
			if ( (string) ( $entry['channel'] ?? '' ) === $channel
				&& (string) ( $entry['outcome'] ?? '' ) === $outcome
				&& (string) ( $entry['at'] ?? '' ) >= $cutoff
			) {
				++$count;
			}
		}
		return $count;
	}

	public static function lastAt( string $channel, ?string $outcome = null ): string {
		$latest = '';
		foreach ( self::all() as $entry ) {
			if ( (string) ( $entry['channel'] ?? '' ) !== $channel ) {
				continue;
			}
			if ( $outcome !== null && (string) ( $entry['outcome'] ?? '' ) !== $outcome ) {
				continue;
			}
			$at = (string) ( $entry['at'] ?? '' );
			if ( $at > $latest ) {
				$latest = $at;
			}
		}
		return $latest;
	}

	/** @return list<array{channel:string,outcome:string,at:string}> */
	private static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_array' ) ) : array();
	}
}
