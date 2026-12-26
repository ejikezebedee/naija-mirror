<?php

namespace App\Services\Shop\Rules;

/** One thing a rule waited for. No name, address or email of a buyer in the words. */
final readonly class Found
{
    public function __construct(public string $subject, public string $title, public string $url, public ?int $order = null, public ?string $body = null) {}
}
