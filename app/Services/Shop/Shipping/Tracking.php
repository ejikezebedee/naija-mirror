<?php

namespace App\Services\Shop\Shipping;

/** Links to a carrier's own tracking page, built only from an https address the owner entered. */
final class Tracking
{
    private const NUMBER = '{number}';

    /** An https address with {number} once, after the site's name, and nothing that could send the buyer elsewhere. */
    public static function isPattern(string $pattern): bool
    {
        return substr_count($pattern, self::NUMBER) === 1
            && preg_match('~^https://(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}[/?#][^\s<>"\'\\\\]*$~iD', $pattern) === 1
            && strpos($pattern, self::NUMBER) > strcspn($pattern, '/?#', 8) + 8;
    }

    public static function link(?string $pattern, ?string $number): ?string
    {
        $number = trim((string) $number);
        if ($pattern === null || $number === '' || ! self::isPattern($pattern)) {
            return null;
        }
        $link = str_replace(self::NUMBER, rawurlencode($number), $pattern);

        return strlen($link) <= 500 ? $link : null;
    }

    /** What is shown as a link later must still be one. */
    public static function isLink(?string $link): bool
    {
        return $link !== null && preg_match('~^https://(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}[/?#][^\s<>"\'\\\\]*$~iD', $link) === 1;
    }
}
