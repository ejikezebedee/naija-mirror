<?php

namespace Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;

/** Reads the sentences of a page as public/assets/language.js does, and looks them up in our own list of a language. */
trait ReadsPhrases
{
    /** "{1}" stands for any words, "{1#}" for a number only: "1 of 2" is a count, "Voice of Nigeria" is a name. */
    private const GAPS = ['\{1\}' => '(.+?)', '\{2\}' => '(.+?)', '\{1\#\}' => '(\d+)', '\{2\#\}' => '(\d+)'];

    /** @return list<string> */
    private function sentences(string $html, string $inside = '//main'): array
    {
        $page = new DOMDocument;
        @$page->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $path = new DOMXPath($page);
        $found = [];
        foreach ($path->query($inside.'//text()') ?: [] as $text) {
            $found[] = [$text->nodeValue ?? '', $text->parentNode];
        }
        foreach (['placeholder', 'aria-label', 'alt', 'title'] as $name) {
            foreach ($path->query($inside.'//*[@'.$name.']') ?: [] as $element) {
                $found[] = $element instanceof DOMElement ? [$element->getAttribute($name), $element] : ['', null];
            }
        }
        $sentences = [];
        foreach ($found as [$text, $element]) {
            $text = self::tidy($text);
            if (preg_match('/[a-z]{2}/i', $text) !== 1 || preg_match('/^(https?:|www\.|[\w.+-]+@|The Naija Mirror$)/i', $text) === 1) {
                continue;
            }
            // The browser knows the names of countries in every language.
            if ($element instanceof DOMElement && $element->tagName === 'option' && $element->parentNode instanceof DOMElement && str_ends_with($element->parentNode->getAttribute('autocomplete'), 'country') && $element->getAttribute('value') !== '') {
                continue;
            }
            if ($element instanceof DOMElement && $element->hasAttribute('data-country')) {
                continue;
            }
            for ($at = $element; $at instanceof DOMElement; $at = $at->parentNode) {
                if (in_array($at->tagName, ['script', 'style', 'noscript', 'svg', 'code', 'pre', 'textarea'], true) || $at->getAttribute('translate') === 'no') {
                    continue 2;
                }
            }
            $sentences[$text] = true;
        }

        return array_map(strval(...), array_keys($sentences));
    }

    private static function tidy(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** The same rule as in language.js: word for word first, then the ones with gaps, the longest first. */
    private function phrase(string $language, string $text): ?string
    {
        static $lists = [];
        $list = $lists[$language] ??= json_decode((string) file_get_contents(public_path("assets/phrases/$language.json")), true, 8, JSON_THROW_ON_ERROR);
        if (isset($list[$text])) {
            return $list[$text];
        }
        $gaps = array_filter(array_keys($list), fn (string $key) => str_contains($key, '{'));
        usort($gaps, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($gaps as $key) {
            if (preg_match('/^'.strtr(preg_quote($key, '/'), self::GAPS).'$/u', $text, $said) === 1) {
                preg_match_all('/\{\d#?\}/', $key, $names);

                return strtr($list[$key], array_combine($names[0], array_map(fn (string $gap) => $this->phrase($language, $gap) ?? $gap, array_slice($said, 1))));
            }
        }

        return null;
    }
}
