<?php

namespace App\Support;

/**
 * Plain-text handling for reader comments. Comments never contain HTML: everything is escaped, and only
 * http(s) web addresses are turned into links (rel="nofollow ugc noopener noreferrer").
 */
final class CommentText
{
    private const URL = '~\bhttps?://[^\s<>"\']+~iu';

    /** Web addresses as readers write them: with a scheme, starting with www., or a bare domain with a common ending. */
    private const ANY_LINK = '~\bhttps?://[^\s<>"\']+|\bwww\.[^\s<>"\']+|\b[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:com|net|org|ng|io|co|info|biz|xyz|top|online|site|shop|link|club|app|me|tk|ru|cn)\b(?:/[^\s<>"\']*)?~iu';

    /**
     * Remove characters that can disguise text: every invisible format character (Unicode category Cf: direction
     * overrides, zero-width spaces, word joiner, soft hyphen ...) except the zero-width joiner and non-joiner that
     * emoji sequences and some scripts need; the combining grapheme joiner and Hangul fillers; control characters.
     * Blank lines are limited to one.
     */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/(?![\x{200C}\x{200D}])\p{Cf}|[\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}]/u', '', $text);
        $text = (string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
    }

    /**
     * The copy used for the word lists, link count and personal-data check (never shown): compatibility forms
     * folded by NFKC (full-width letters, ligatures ...), and the joiners and variation selectors kept by clean()
     * removed, so that "love<ZWNJ>spell" is checked as "lovespell".
     */
    public static function forChecks(string $text): string
    {
        $text = self::clean($text);
        if (class_exists(\Normalizer::class)) {
            $text = (string) (\Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text);
        }

        return (string) preg_replace('/[\x{200C}\x{200D}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u', '', $text);
    }

    /** Escaped HTML with http(s) addresses as links. Safe to print with {!! !!}. */
    public static function toHtml(string $text): string
    {
        preg_match_all(self::URL, $text, $matches, PREG_OFFSET_CAPTURE);

        $html = '';
        $cursor = 0;
        foreach ($matches[0] as [$url, $offset]) {
            $html .= e(substr($text, $cursor, $offset - $cursor));
            // Punctuation that ends a sentence is not part of the address.
            $trimmed = rtrim($url, '.,;:!?)]}\'"');
            $tail = substr($url, strlen($trimmed));
            $label = mb_strlen($trimmed) > 60 ? mb_substr($trimmed, 0, 57).'…' : $trimmed;
            $html .= '<a href="'.e($trimmed).'" rel="nofollow ugc noopener noreferrer">'.e($label).'</a>'.e($tail);
            $cursor = $offset + strlen($url);
        }

        return $html.e(substr($text, $cursor));
    }

    public static function linkCount(string $text): int
    {
        return (int) preg_match_all(self::ANY_LINK, $text);
    }

    /** An email address or a phone number (Nigerian mobile, or any number written with +country code). */
    public static function looksLikePersonalData(string $text): bool
    {
        return (bool) preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $text)
            || (bool) preg_match('/(?<![\d+])(?:\+?234[\s.-]?|0)[789][01]\d[\s.-]?\d{3}[\s.-]?\d{4}(?!\d)/', $text)
            || (bool) preg_match('/(?<!\w)\+\d{1,3}[\s.-]?\d[\d\s.-]{7,}\d/', $text);
    }

    /**
     * Fingerprint of the words only, so that changed spacing, case or punctuation is still a duplicate. Text with no
     * letters or digits at all (emoji or punctuation only) is fingerprinted as written, without spaces, so that
     * different reactions do not all look the same.
     */
    public static function fingerprint(string $text): string
    {
        $checked = mb_strtolower(self::forChecks($text));
        $words = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $checked);

        return $words !== '' ? hash('sha256', $words) : hash('sha256', 'symbols|'.preg_replace('/\s+/u', '', $checked));
    }
}
