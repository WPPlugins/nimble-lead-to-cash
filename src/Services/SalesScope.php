<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

/**
 * Which enquiries count as sales.
 *
 * Not everything that arrives is an opportunity. A customer ringing about an
 * invoice, a supplier, a message for a colleague - they all have to be received
 * and answered, so they belong on the list like everything else. They do not
 * belong in a conversion rate, and an add-on that receives them is the only
 * thing that knows which is which.
 *
 * So Lead to Cash learns one generic fact and nothing more: that some intake
 * media are not sales. It is handed values, never SQL, so an add-on cannot
 * write into the query; it never learns which add-on set them, or what the
 * words mean.
 *
 *     add_filter( 'nimble_ltc_non_sales_mediums', function ( array $m ): array {
 *         $m[] = 'AI-telefonsvarer · ikke-salg';
 *         return $m;
 *     } );
 *
 * The line this draws is deliberate. Sales figures leave these out. Anything
 * that counts work - open enquiries, overdue follow-ups, the counters above the
 * list - keeps them, because the work is real and hiding it would be a lie of a
 * more expensive kind.
 */
final class SalesScope {

	/**
	 * An AND fragment, or an empty string when nothing is excluded.
	 *
	 * Callers append it directly inside a WHERE. It carries no placeholders of
	 * its own, so it is safe in a statement that is prepared afterwards.
	 */
	public static function leadClause( string $alias = '' ): string {
		$values = self::mediums();
		if ( $values === array() ) {
			return '';
		}

		$prefix = '' === $alias ? '' : $alias . '.';
		$list   = implode(
			',',
			array_map( static fn ( string $value ): string => "'" . esc_sql( $value ) . "'", $values )
		);

		return " AND ( {$prefix}medium IS NULL OR {$prefix}medium NOT IN ( {$list} ) )";
	}

	/** @return list<string> */
	private static function mediums(): array {
		$raw = apply_filters( 'nimble_ltc_non_sales_mediums', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();
		foreach ( array_slice( $raw, 0, 20 ) as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			/*
			 * A per cent sign would be read as a placeholder by the prepare()
			 * that runs after this fragment is concatenated in, and the
			 * statement would come apart. No legitimate medium needs one.
			 */
			$value = str_replace( '%', '', sanitize_text_field( (string) $value ) );
			if ( '' !== $value ) {
				$clean[] = $value;
			}
		}

		return array_values( array_unique( $clean ) );
	}
}
