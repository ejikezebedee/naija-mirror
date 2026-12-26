<?php

namespace App\Support;

/**
 * Our own words for the fixed sentences of the shop, for what the site sends: resources/phrases for emails, and the list of the
 * pages. The same rule as in public/assets/language.js: "{1}" stands for any words, "{1#}" for a number.
 */
final class Phrases
{
    /** Languages in which every sentence of the shop's emails is written down. */
    public const MAIL = ['de'];

    private const GAPS = ['\{1\}' => '(.+?)', '\{2\}' => '(.+?)', '\{1\#\}' => '(\d+)', '\{2\#\}' => '(\d+)'];

    /** @var array<string, array{list: array<string, string>, gaps: list<string>}> */
    private static array $lists = [];

    /** Line by line. What has no translation, like a name, an address or the owner's own words, stays as it is. */
    public static function text(string $language, string $text): string
    {
        return implode("\n", array_map(fn (string $line) => self::line($language, trim($line)) ?? $line, explode("\n", $text)));
    }

    public static function line(string $language, string $line): ?string
    {
        if ($line === '' || ! in_array($language, self::MAIL, true)) {
            return null;
        }
        ['list' => $list, 'gaps' => $gaps] = self::$lists[$language] ??= self::read($language);
        if (isset($list[$line])) {
            return $list[$line];
        }
        foreach ($gaps as $key) {
            if (preg_match('/^'.strtr(preg_quote($key, '/'), self::GAPS).'$/u', $line, $said) === 1) {
                preg_match_all('/\{\d#?\}/', $key, $names);

                return strtr($list[$key], array_combine($names[0], array_map(fn (string $gap) => self::line($language, $gap) ?? $gap, array_slice($said, 1))));
            }
        }

        return null;
    }

    /** @return array{list: array<string, string>, gaps: list<string>} */
    private static function read(string $language): array
    {
        $file = fn (string $path): array => (array) json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $list = $file(resource_path("phrases/mail-$language.json")) + $file(public_path("assets/phrases/$language.json"));
        $gaps = array_values(array_filter(array_map(strval(...), array_keys($list)), fn (string $key) => str_contains($key, '{')));
        usort($gaps, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return ['list' => $list, 'gaps' => $gaps];
    }
}
