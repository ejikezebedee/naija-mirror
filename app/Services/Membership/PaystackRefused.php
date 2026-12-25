<?php

namespace App\Services\Membership;

use RuntimeException;

/** Paystack answered, and said no. Without this exception no answer came, and what happened there is not known. */
final class PaystackRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $http)
    {
        parent::__construct($message);
    }

    /** Whether nothing was done there: a clear no to the request, not a fault of theirs. */
    public function isClear(): bool
    {
        return $this->http >= 400 && $this->http < 500 && $this->http !== 408;
    }
}
