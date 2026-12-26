<?php

namespace App\Services\Shop\Legal;

/** How to wash something, in words. The well-known washing symbols are a protected trademark, so the shop does not draw them. */
final class Care
{
    public const CHOICES = [
        'wash' => ['Washing', ['30' => 'Wash at 30 °C', '30-gentle' => 'Wash at 30 °C, gentle', '40' => 'Wash at 40 °C', '40-gentle' => 'Wash at 40 °C, gentle', '60' => 'Wash at 60 °C', 'hand' => 'Wash by hand', 'no' => 'Do not wash']],
        'bleach' => ['Bleach', ['yes' => 'Bleach is allowed', 'oxygen' => 'Only bleach without chlorine', 'no' => 'Do not bleach']],
        'dry' => ['Drying', ['low' => 'Tumble dry on low heat', 'normal' => 'Tumble dry on normal heat', 'no' => 'Do not tumble dry']],
        'iron' => ['Ironing', ['low' => 'Iron on low heat', 'medium' => 'Iron on medium heat', 'high' => 'Iron on high heat', 'inside' => 'Iron on low heat, inside out, not on the print', 'no' => 'Do not iron']],
        'clean' => ['Dry cleaning', ['yes' => 'Dry cleaning is allowed', 'no' => 'Do not dry clean']],
    ];

    /**
     * @param  array<string, string>  $care
     * @return list<string>
     */
    public static function words(array $care): array
    {
        return array_values(array_filter(array_map(fn (string $what) => self::CHOICES[$what][1][$care[$what] ?? ''] ?? null, array_keys(self::CHOICES))));
    }
}
