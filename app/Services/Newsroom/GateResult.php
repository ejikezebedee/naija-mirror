<?php

namespace App\Services\Newsroom;

/** The outcome of one server gate: pass or fail, with short reasons that are safe to return and store. */
final readonly class GateResult
{
    /** @param list<string> $reasons */
    public function __construct(public bool $pass, public array $reasons = []) {}

    /** @param list<string> $reasons */
    public static function from(array $reasons): self
    {
        return new self($reasons === [], array_values(array_unique($reasons)));
    }

    /** @return array{pass: bool, reasons: list<string>} */
    public function toArray(): array
    {
        return ['pass' => $this->pass, 'reasons' => $this->reasons];
    }
}
