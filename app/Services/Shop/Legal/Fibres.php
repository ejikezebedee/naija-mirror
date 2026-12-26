<?php

namespace App\Services\Shop\Legal;

use Illuminate\Validation\ValidationException;

/**
 * What a textile is made of. Only the names of Annex I of Regulation (EU) No 1007/2011 may be used (docs/commerce/COMPLIANCE.md, C-05).
 * Number 48 of that list (names after the material, like "metal") and the two names added later are not offered.
 */
final class Fibres
{
    public const OTHER = 'Other fibres';

    /** Article 9: several fibres that are hard to name together, at most this much. */
    private const MOST_OTHER = 15;

    public const NAMES = ['Cotton', 'Polyester', 'Elastane', 'Viscose', 'Lyocell', 'Modal', 'Polyamide', 'Nylon', 'Acrylic', 'Wool', 'Silk', 'Linen', 'Flax', 'True hemp',
        'Acetate', 'Alfa', 'Abaca', 'Alginate', 'Alpaca', 'Angora', 'Aramid', 'Beaver', 'Broom', 'Camel', 'Cashgora', 'Cashmere', 'Chlorofibre', 'Coir', 'Cupro', 'Elastodiene', 'Elastolefin', 'Elastomultiester',
        'Fluorofibre', 'Glass fibre', 'Guanaco', 'Henequen', 'Jute', 'Kapok', 'Llama', 'Maguey', 'Melamine', 'Modacrylic', 'Mohair', 'Otter', 'Polycarbamide', 'Polyethylene', 'Polyimide', 'Polylactide',
        'Polypropylene', 'Polyurethane', 'Protein', 'Ramie', 'Sisal', 'Sunn', 'Triacetate', 'Trivinyl', 'Vicuna', 'Vinylal', 'Yak', self::OTHER];

    /**
     * @param  array<mixed>  $rows  part, name and percent, as in the form
     * @return list<array{part: string|null, fibres: list<array{name: string, percent: float|int}>}>|null null when nothing was filled in
     */
    public static function read(array $rows): ?array
    {
        $parts = [];
        foreach ($rows as $row) {
            [$part, $name, $typed] = array_map(fn (string $key) => is_array($row) && is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '', ['part', 'name', 'percent']);
            if ($name === '' && $typed === '') {
                continue;
            }
            $percent = str_replace(',', '.', rtrim($typed, ' %'));
            if (! in_array($name, self::NAMES, true) || preg_match('/^\d{1,3}(\.\d)?$/D', $percent) !== 1 || (float) $percent <= 0 || (float) $percent > 100) {
                self::wrong('Choose a fibre and write its part in percent, like 95, in every line you use.');
            }
            $parts[mb_substr($part, 0, 40)][$name] = ($parts[mb_substr($part, 0, 40)][$name] ?? 0) + (float) $percent;
        }
        $read = [];
        foreach ($parts as $part => $fibres) {
            if (abs(array_sum($fibres) - 100) > 0.05) {
                self::wrong('The fibres'.($part === '' ? '' : ' of “'.$part.'”').' add up to '.round(array_sum($fibres), 1).'%, not to 100%.');
            }
            if (($fibres[self::OTHER] ?? 0) > self::MOST_OTHER) {
                self::wrong('“Other fibres” can be '.self::MOST_OTHER.'% at most. Ask your supplier for their names.');
            }
            // The largest part first, as the rule asks.
            arsort($fibres);
            $read[] = ['part' => $part === '' ? null : (string) $part, 'fibres' => array_map(fn (string $name) => ['name' => $name, 'percent' => fmod($fibres[$name], 1.0) === 0.0 ? (int) $fibres[$name] : $fibres[$name]], array_keys($fibres))];
        }
        if (count($read) > 1 && in_array(null, array_column($read, 'part'), true)) {
            self::wrong('When a product has several parts, name each of them, like “Front” and “Sleeves”.');
        }

        return $read ?: null;
    }

    private static function wrong(string $say): never
    {
        throw ValidationException::withMessages(['fibres' => $say]);
    }
}
