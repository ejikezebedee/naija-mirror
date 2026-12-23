<?php

namespace App\Support;

/** Prices shown to readers, from whole minor units (kobo, cents). */
final class Money
{
    /** Currencies the forms offer. All have two decimal places. */
    public const CURRENCIES = ['NGN' => '₦', 'USD' => '$', 'GBP' => '£', 'EUR' => '€'];

    /** What readers around the world are shown, in this order: dollars first, euros, then naira. */
    public const WORLD = ['USD' => 'US dollars', 'EUR' => 'Euros', 'NGN' => 'Naira'];

    /** "₦5,000" or "$12.50". */
    public static function label(int $minor, string $currency): string
    {
        return (self::CURRENCIES[$currency] ?? $currency.' ').number_format($minor / 100, $minor % 100 === 0 ? 0 : 2);
    }

    public static function minor(string|float|int $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
