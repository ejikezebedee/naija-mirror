<?php

namespace App\Services\NewsEngine;

/** The engine is away (status 0), does not know something (404) or refuses (422). The message is safe to show. */
final class EngineTrouble extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
