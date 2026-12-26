<?php

namespace App\Support;

use Closure;

/**
 * How addresses are written, only for countries whose rule is sure. Everywhere else an address is taken as it is typed.
 * Nothing here says where the shop delivers.
 */
final class AddressFormat
{
    /** Where the postcode stands: before the town, behind it, on its own line, or behind town and state. */
    private const FIRST = 'first';

    private const BEHIND = 'behind';

    private const OWN = 'own';

    private const STATE = 'state';

    /** @var array<string, array{0: string, 1: string, 2: bool, 3: string, 4?: bool}> postcode rule, example, needed, place; whether the state is needed too */
    private const RULES = [
        'AT' => ['\d{4}', '1010', true, self::FIRST], 'BE' => ['\d{4}', '1000', true, self::FIRST], 'CH' => ['\d{4}', '3000', true, self::FIRST], 'DK' => ['\d{4}', '1050', true, self::FIRST],
        'LU' => ['\d{4}', '1009', true, self::FIRST], 'NO' => ['\d{4}', '0150', true, self::FIRST], 'DE' => ['\d{5}', '10115', true, self::FIRST], 'ES' => ['\d{5}', '28001', true, self::FIRST],
        'FI' => ['\d{5}', '00100', true, self::FIRST], 'FR' => ['\d{5}', '75001', true, self::FIRST], 'IT' => ['\d{5}', '00184', true, self::FIRST], 'NL' => ['\d{4} ?[A-Z]{2}', '1012 AB', true, self::FIRST],
        'PL' => ['\d{2}-?\d{3}', '00-001', true, self::FIRST], 'PT' => ['\d{4}-?\d{3}', '1000-001', true, self::FIRST], 'SE' => ['\d{3} ?\d{2}', '111 20', true, self::FIRST],
        'GB' => ['[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}', 'SW1A 1AA', true, self::OWN], 'IE' => ['[A-Z]\d[\dW] ?[A-Z\d]{4}', 'D02 AF30', false, self::OWN],
        'US' => ['\d{5}(-\d{4})?', '10001', true, self::STATE, true], 'CA' => ['[A-Z]\d[A-Z] ?\d[A-Z]\d', 'K1A 0B1', true, self::STATE, true], 'AU' => ['\d{4}', '2000', true, self::STATE, true],
        'IN' => ['\d{3} ?\d{3}', '110001', true, self::BEHIND], 'ZA' => ['\d{4}', '0001', true, self::OWN],
        // Many people in Nigeria do not know theirs, so whatever is typed is taken.
        'NG' => ['.+', '900001', false, self::BEHIND],
    ];

    /** A phone number as people write it: 4 to 15 digits, with spaces, dashes, dots, slashes, brackets and one plus in front. */
    public static function phone(): Closure
    {
        return function (string $at, mixed $value, Closure $fail): void {
            $digits = is_string($value) ? strlen((string) preg_replace('/\D/', '', $value)) : 0;
            if (! is_string($value) || preg_match('/^\s*\+?[\d\s().\/-]+$/D', $value) !== 1 || $digits < 4 || $digits > 15) {
                $fail('Write a phone number with its country code, like +234 000 0000000.');
            }
        };
    }

    /** @return list<mixed> rules on top of the usual ones */
    public static function postcode(string $country): array
    {
        $rule = self::RULES[$country] ?? null;

        return $rule === null ? ['nullable'] : [$rule[2] ? 'required' : 'nullable', function (string $at, mixed $value, Closure $fail) use ($rule): void {
            if (is_string($value) && preg_match('/^'.$rule[0].'$/D', mb_strtoupper(trim($value))) !== 1) {
                $fail('This postcode does not fit the country you chose. There it looks like '.$rule[1].'.');
            }
        }];
    }

    public static function needsState(string $country): bool
    {
        return self::RULES[$country][4] ?? false;
    }

    /** @return array{postcode: list<string>, region: list<string>, examples: array<string, string>} for the form */
    public static function form(): array
    {
        return ['postcode' => array_keys(array_filter(self::RULES, fn (array $r) => $r[2])), 'region' => array_keys(array_filter(self::RULES, fn (array $r) => $r[4] ?? false)), 'examples' => array_map(fn (array $r) => $r[1], self::RULES)];
    }

    /**
     * The street, the town, and the country's English name when it is asked for: the lines of a label, without empty ones.
     *
     * @param  array<string, string|null>  $a  street, city, region, postcode, country
     * @return list<string>
     */
    public static function lines(array $a, bool $country = true): array
    {
        [$city, $region, $postcode, $code] = array_map(fn (string $key) => trim((string) ($a[$key] ?? '')), ['city', 'region', 'postcode', 'country']);
        $town = match (self::RULES[$code][3] ?? self::FIRST) {
            self::OWN => [$city, $region, $postcode],
            self::BEHIND => [trim($city.' '.$postcode), $region],
            self::STATE => [implode(', ', array_filter([$city, trim($region.' '.$postcode)], fn (string $one) => $one !== ''))],
            default => [trim($postcode.' '.$city), $region],
        };

        return array_values(array_filter([trim((string) ($a['street'] ?? '')), ...$town, $country && $code !== '' ? (string) \Locale::getDisplayRegion('-'.$code, 'en') : ''], fn (string $line) => $line !== ''));
    }
}
