<?php

namespace App\Support;

/** The numbers under the lines of a label (GTIN: 8, 12, 13 or 14). */
final class Barcode
{
    /** Without spaces and dashes; null when nothing was typed. */
    public static function typed(mixed $value): ?string
    {
        return is_string($value) ? (preg_replace('/[\s-]+/', '', $value) ?: null) : null;
    }

    /** The last number proves the others. */
    public static function isRight(string $code): bool
    {
        if (preg_match('/^(\d{8}|\d{12,14})$/D', $code) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (array_reverse(str_split($code)) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 1 ? 3 : 1);
        }

        return $sum % 10 === 0;
    }
}
