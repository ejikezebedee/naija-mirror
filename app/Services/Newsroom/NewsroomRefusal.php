<?php

namespace App\Services\Newsroom;

/**
 * A request the automated-newsroom API refuses for a stated reason. The message is short and safe to return; the
 * reason is a stable code the PC can act on (for example "licence", "commons_unavailable", "duplicate").
 */
final class NewsroomRefusal extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'refused', public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
