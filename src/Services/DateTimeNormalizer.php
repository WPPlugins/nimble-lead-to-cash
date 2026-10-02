<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class DateTimeNormalizer {

	private const UTC = 'UTC';

	public static function localInputToUtcSql( string $value, string $errorMessage = 'The date is invalid.' ): string {
		return self::localInputToUtc( $value, $errorMessage )->format( 'Y-m-d H:i:s' );
	}

	public static function localInputToUtc( string $value, string $errorMessage = 'The date is invalid.' ): DateTimeImmutable {
		$value = str_replace( 'T', ' ', trim( $value ) );
		if ( $value === '' ) {
			throw new RuntimeException( esc_html( $errorMessage ) );
		}

		$format = strlen( $value ) === 16 ? '!Y-m-d H:i' : '!Y-m-d H:i:s';
		$date   = DateTimeImmutable::createFromFormat( $format, $value, wp_timezone() );
		$errors = DateTimeImmutable::getLastErrors();
		$valid  = $date instanceof DateTimeImmutable
			&& ( $errors === false || ( (int) $errors['warning_count'] === 0 && (int) $errors['error_count'] === 0 ) )
			&& $date->format( strlen( $value ) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s' ) === $value;

		if ( ! $valid ) {
			throw new RuntimeException( esc_html( $errorMessage ) );
		}

		return $date->setTimezone( new DateTimeZone( self::UTC ) );
	}

	public static function utcSqlToLocal( string $value ): DateTimeImmutable {
		$value = str_replace( 'T', ' ', trim( $value ) );
		$date  = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( self::UTC ) );
		if ( ! $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			throw new RuntimeException( 'The stored date is invalid.' );
		}
		return $date->setTimezone( wp_timezone() );
	}

	public static function utcSql( DateTimeImmutable $date ): string {
		return $date->setTimezone( new DateTimeZone( self::UTC ) )->format( 'Y-m-d H:i:s' );
	}
}
