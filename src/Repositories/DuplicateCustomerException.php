<?php

declare(strict_types=1);

namespace NimblePlugins\LeadToCash\Repositories;

use RuntimeException;

/**
 * Thrown when a manually created enquiry's contact details (email or phone)
 * match a contact that is already an established customer. The REST layer
 * catches this to offer the operator an explicit "create anyway" override
 * instead of silently creating a second, disconnected record for the same
 * customer.
 */
final class DuplicateCustomerException extends RuntimeException {

	/**
	 * Bygget her frem for med new.
	 *
	 * De fire værdier er data, ikke en besked - beskeden er den faste sætning
	 * nedenfor. WordPress' kodetjek antager, at det første argument til en
	 * undtagelse er teksten, der vises, og beder om at få den escapet; gjorde
	 * man det, ville kunde-id'et komme escapet ud gennem API'et. En navngiven
	 * konstruktor siger det, som det er, og efterlader ikke en advarsel, nogen
	 * skal tage stilling til hver gang.
	 */
	public static function forContact( string $publicId, string $name, string $matchedField = '', string $matchedValue = '' ): self {
		return new self( $publicId, $name, $matchedField, $matchedValue );
	}

	public function __construct(
		public readonly string $customerPublicId,
		public readonly string $customerName,
		/** 'email' or 'phone' - which detail matched, so the operator can see why. */
		public readonly string $matchedField = '',
		/** The value that matched, echoed back so a false positive is obvious. */
		public readonly string $matchedValue = ''
	) {
		parent::__construct( 'A customer with this contact information already exists.' );
	}
}
