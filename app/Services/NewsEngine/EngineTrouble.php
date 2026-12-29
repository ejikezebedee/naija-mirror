<?php

namespace App\Services\NewsEngine;

/**
 * The engine is away (status 0), does not know something (404) or refuses (422). The message is safe to show. `unsure`: an
 * order was sent and no usable answer came, so the engine may have carried it out all the same.
 */
final class EngineTrouble extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly bool $unsure = false)
    {
        parent::__construct($message);
    }
}
