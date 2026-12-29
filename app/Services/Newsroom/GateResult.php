<?php

namespace App\Services\Newsroom;

/**
 * The outcome of one server gate: pass or fail, with short reasons that are safe to return and store. G1 also carries
 * its per-source grounding result (source id => found | excerpt_not_found | not_plain_on_page | title_not_found | outlet_not_found |
 * redirected_elsewhere | unreachable | deadline_exceeded | not_checked), recorded at submission and shown again at
 * publication. "found" means the excerpt, the title and the outlet were all found.
 */
final readonly class GateResult
{
    /**
     * @param  list<string>  $reasons
     * @param  array<string, string>|null  $grounding
     */
    public function __construct(public bool $pass, public array $reasons = [], public ?array $grounding = null) {}

    /**
     * @param  list<string>  $reasons
     * @param  array<string, string>|null  $grounding
     */
    public static function from(array $reasons, ?array $grounding = null): self
    {
        return new self($reasons === [], array_values(array_unique($reasons)), $grounding);
    }

    /** @return array{pass: bool, reasons: list<string>, grounding?: array<string, string>} */
    public function toArray(): array
    {
        $out = ['pass' => $this->pass, 'reasons' => $this->reasons];
        if ($this->grounding !== null) {
            $out['grounding'] = $this->grounding;
        }

        return $out;
    }
}
