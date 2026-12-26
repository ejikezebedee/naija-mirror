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

    /**
     * A price as people type it, made plain: "$39.99", "39,99" and "1,250.50" are read. Anything that could mean two prices
     * ("8.500", "39 99"), or has the sign of another currency, stays as it is, and the form then asks again.
     */
    public static function typed(mixed $price, string $currency): mixed
    {
        if (! is_string($price)) {
            return $price;
        }
        $sign = preg_quote(self::CURRENCIES[$currency] ?? '', '/');
        $plain = (string) preg_replace(['/[\x{00A0}\x{202F}]/u', '/^\s*(?:'.$sign.')?\s*|\s*(?:'.$sign.')?\s*$/u'], [' ', ''], $price);

        return match (1) {
            preg_match('/^\d+,\d{1,2}$/', $plain) => str_replace(',', '.', $plain),
            preg_match('/^[1-9]\d{0,2}(?:,\d{3})+(?:\.\d{1,2})?$/', $plain) => str_replace(',', '', $plain),
            preg_match('/^[1-9]\d{0,2}(?:\.\d{3})+,\d{1,2}$/', $plain) => str_replace(['.', ','], ['', '.'], $plain),
            preg_match('/^[1-9]\d{0,2}(?: \d{3})+(?:[.,]\d{1,2})?$/', $plain) => str_replace([' ', ','], ['', '.'], $plain),
            default => $plain,
        };
    }

    /**
     * Every price in a form's boxes, made plain before it is checked. Somewhere above each box is its currency code.
     *
     * @param  array<mixed>  $boxes
     * @return array<mixed>
     */
    public static function typedAll(array $boxes, string $currency = ''): array
    {
        $plain = [];
        foreach ($boxes as $key => $box) {
            $of = isset(self::CURRENCIES[$key]) ? (string) $key : $currency;
            $plain[$key] = is_array($box) ? self::typedAll($box, $of) : self::typed($box, $of);
        }

        return $plain;
    }

    /** The same in minor units, read digit by digit: "12.5" is 1250. For amounts that typed() made plain and the form has checked. */
    public static function whole(string $plain): int
    {
        [$units, $rest] = explode('.', $plain, 2) + [1 => ''];

        return (int) $units * 100 + (int) str_pad(substr($rest, 0, 2), 2, '0');
    }

    /** "$5" or "−$5". */
    public static function signed(int $minor, string $currency): string
    {
        return ($minor < 0 ? '−' : '').self::label(abs($minor), $currency);
    }

    public static function minor(string|float|int $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
