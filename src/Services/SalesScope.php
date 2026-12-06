<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Services;

use NimblePlugins\LeadToCash\Repositories\LeadRepository;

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
 *
 * Four things decide it, and they do not say the same thing:
 *
 * 1. nimble_ltc_non_sales_mediums - not a sale, unless a person decided it.
 *    The add-on that took the enquiry knows it was not one: an invoice
 *    question, a supplier, a message the answering machine itself filed as
 *    "ikke-salg". But a lost case is a lost case. Somebody looked at it and
 *    said we did not get this work, and that outweighs a machine's guess
 *    about the medium. So 'won' and 'lost' count; everything in between is
 *    still only the guess. "This was never a customer" has its own status,
 *    'not_relevant', and that one is out for good - see 3.
 * 2. nimble_ltc_unqualified_mediums - not a sale *yet*. A machine took it and
 *    guessed at what it was about, and a guess is not good enough for a
 *    conversion rate. It stays out while the enquiry is untouched - status
 *    'new' - and counts from the moment somebody gives it a working status,
 *    in the week it arrived, because that is when the telephone rang.
 * 3. 'not_relevant' is out for good, whatever the medium. Somebody looked and
 *    said this was never a customer - the man who thought we were the council,
 *    the enquiry from the other end of the country. Filing that as "lost" says
 *    we bid for the work and failed, and drags the win rate down for work
 *    nobody ever had.
 * 4. An archived enquiry is out. Archiving is not a status, it is the shelf:
 *    somebody has said this is off my desk. The rest of the app already obeys
 *    that - the list, its counters and the open-enquiries figure on the front
 *    page all leave archived enquiries out - and the report was the one place
 *    that still counted them. So an archived enquiry nobody had decided stood
 *    as open in the report's bars while being absent from the list entirely,
 *    and the two numbers could not be compared without knowing the difference.
 *
 *    This has a price, and it is deliberate: archive a *won* enquiry and that
 *    month's won figure falls. The figure follows the shelf, not the history.
 *    Take it back out of the archive and the figure returns - exactly how the
 *    list has always behaved.
 *
 * Keeping 1 and 2 apart matters. Folded together, an answering-machine message
 * the AI had already filed as "ikke-salg" would start counting again the moment
 * anyone set a status on it - which is precisely backwards.
 *
 * The media are matched after normalisation, not as they are written. They are
 * stored through sanitize_key(), so 'AI-telefonsvarer · ikke-salg' is kept as
 * ai-telefonsvarerikke-salg - the separator gone, the words fused. Comparing
 * the raw label against that matched nothing at all, and everything the filter
 * was meant to exclude was counted.
 */
final class SalesScope {

	/**
	 * An AND fragment, or an empty string when nothing is excluded.
	 *
	 * Callers append it directly inside a WHERE. It carries no placeholders of
	 * its own, so it is safe in a statement that is prepared afterwards.
	 */
	public static function leadClause( string $alias = '' ): string {
		$prefix = '' === $alias ? '' : $alias . '.';
		/*
		 * The first two hold on every installation. The medium rules below are
		 * only added when an add-on has named something, so they must stay
		 * conditional - these two must not.
		 */
		$parts  = array(
			" AND {$prefix}status <> '" . esc_sql( LeadRepository::STATUS_NOT_RELEVANT ) . "'",
			" AND {$prefix}archived_at IS NULL",
		);

		$never = self::mediums( 'nimble_ltc_non_sales_mediums' );
		if ( $never !== array() ) {
			/*
			 * Out - unless a person has decided it. A lost case is a lost
			 * case: somebody looked at the enquiry and said we did not get
			 * this work, and no guess an answering machine made about the
			 * medium outweighs that. 'not_relevant' is the status for "this
			 * was never a customer", and it is already excluded above.
			 *
			 * Only 'won' and 'lost' count as decided. Everything in between
			 * is still the machine's guess about what the call was about.
			 */
			$parts[] = " AND ( {$prefix}medium IS NULL"
				. " OR {$prefix}medium NOT IN ( " . self::sqlList( $never ) . ' )'
				. " OR {$prefix}status IN ( 'won', 'lost' ) )";
		}

		$unqualified = self::mediums( 'nimble_ltc_unqualified_mediums' );
		if ( $unqualified !== array() ) {
			/*
			 * Out while nobody has touched it; in the moment somebody gives it
			 * a working status. 'new' is the only state that means untouched.
			 */
			$parts[] = " AND ( {$prefix}medium IS NULL"
				. ' OR ' . "{$prefix}medium NOT IN ( " . self::sqlList( $unqualified ) . ' )'
				. " OR {$prefix}status <> 'new' )";
		}

		return implode( '', $parts );
	}

	/** @param list<string> $values */
	private static function sqlList( array $values ): string {
		return implode(
			',',
			array_map( static fn ( string $value ): string => "'" . esc_sql( $value ) . "'", $values )
		);
	}

	/** @return list<string> */
	private static function mediums( string $filter ): array {
		$raw = apply_filters( $filter, array() );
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
			/*
			 * Compare what is stored, not what was written. The column holds the
			 * value after normalizeMedium(), and an add-on hands over the label
			 * a human would recognise.
			 */
			$value = LeadRepository::normalizeMedium( $value );
			if ( '' !== $value ) {
				$clean[] = $value;
			}
		}

		return array_values( array_unique( $clean ) );
	}
}
