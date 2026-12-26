<?php

namespace App\Services\Shop\Rules;

/**
 * All a rule can do. Nothing here spends or returns money, orders from a supplier, changes a price or writes to a buyer, and
 * nothing like that may be added.
 */
enum RuleStep: string
{
    case Email = 'email';

    case Notice = 'notice';

    case Tag = 'tag';

    public function label(): string
    {
        return match ($this) {
            self::Email => 'Email the office',
            self::Notice => 'Show a notice to the staff who do this work',
            self::Tag => 'Add a tag to the buyer',
        };
    }
}
