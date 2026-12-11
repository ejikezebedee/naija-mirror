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
     * Remove characters that can disguise text (direction overrides, zero-width marks, control characters)
     * and limit blank lines. Emoji joiners are kept.
     */
    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}\x{200E}\x{200F}\x{FEFF}]/u', '', $text);
        $text = (string) preg_replace('/[^\P{Cc}\n\t]/u', '', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);

        return trim($text);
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

    /** Fingerprint of the words only, so that changed spacing, case or punctuation is still a duplicate. */
    public static function fingerprint(string $text): string
    {
        return hash('sha256', (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)));
    }
}
