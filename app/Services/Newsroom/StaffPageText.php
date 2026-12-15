<?php

namespace App\Services\Newsroom;

/**
 * MV-10 for the text staff type for public pages (Admin → Settings: About, Editorial policy, Privacy notice,
 * Corrections policy). That text belongs to no one story, so it is read against the site's list, as a staff profile link
 * is (ProfileLinks::site(): the known movement websites, every website marked as a movement's on any story, and every
 * page a story shows unlinked):
 * - a link to such an address, or one naming it anywhere (ProfileLinks::problem), becomes its plain words;
 * - a word in the text that names such an address becomes ReaderText::WITHHELD_ADDRESS (ReaderText::note), and a text
 *   that still names one after that is replaced by ReaderText::WITHHELD_NOTE;
 * - a text naming the page of a source shown unlinked is replaced by ReaderText::WITHHELD_NOTE.
 * Applied when the page is shown, so a website marked later is covered at once. Ordinary links are left as they are.
 */
final class StaffPageText
{
    /** The site's list for the current request (ProfileLinks::site), worked out once per request. @var array{0: object, 1: array{0: ReaderText, 1: array<string, string>}}|null */
    private static ?array $forRequest = null;

    /** @return array{0: ReaderText, 1: array<string, string>} */
    private static function site(): array
    {
        $request = app()->bound('request') ? app('request') : null;
        if ($request === null || self::$forRequest === null || self::$forRequest[0] !== $request) {
            $site = ProfileLinks::site();
            if ($request === null) {
                return $site;
            }
            self::$forRequest = [$request, $site];
        }

        return self::$forRequest[1];
    }

    /**
     * Whether an address staff typed for a public record (the political database: an official website, a source; the
     * accountability and data pages) may be shown to readers as a link. A movement's website, one marked as a
     * movement's on any story, one naming either anywhere, or the page of a source a story shows unlinked may not.
     */
    public static function mayLink(?string $url): bool
    {
        $url = trim((string) $url);

        return $url !== '' && ProfileLinks::problem($url, '', self::site()) === null;
    }

    /** Words staff typed (a source's name, an address shown as text), with any such address replaced (ReaderText::note). */
    public static function text(?string $text): string
    {
        [$reader, $pages] = self::site();
        $shown = $reader->note((string) $text);

        return $pages !== [] && ReaderText::pageIn($shown, $pages) !== null ? ReaderText::WITHHELD_NOTE : $shown;
    }

    /**
     * A staff-typed address as readers may see it: a link with $attributes (already safe HTML) around the escaped
     * $label when mayLink() allows it, otherwise the label alone as plain words. The label passes text() either way.
     */
    public static function link(?string $url, ?string $label, string $attributes = 'rel="noopener noreferrer external"'): \Illuminate\Support\HtmlString
    {
        $words = e(self::text($label));

        return new \Illuminate\Support\HtmlString(self::mayLink($url) ? '<a href="'.e((string) $url).'" '.$attributes.'>'.$words.'</a>' : $words);
    }

    /** The rendered HTML of a staff-typed page as readers may see it. */
    public static function forReaders(string $html): string
    {
        $site = self::site();
        [$reader, $pages] = $site;

        $html = (string) preg_replace_callback('#<a\s[^>]*?href="([^"]*)"[^>]*>(.*?)</a>#is', function (array $m) use ($site): string {
            $url = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return ProfileLinks::problem($url, '', $site) === null ? $m[0] : $m[2];
        }, $html);

        // Each run of text between tags, as readers read it.
        $html = (string) preg_replace_callback('#(?<=>|^)([^<]+)#', function (array $m) use ($reader, $pages): string {
            $text = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (trim($text) === '') {
                return $m[1];
            }
            $shown = $reader->note($text);
            if ($pages !== [] && ReaderText::pageIn($shown, $pages) !== null) {
                $shown = ReaderText::WITHHELD_NOTE;
            }

            return $shown === $text ? $m[1] : e($shown);
        }, $html);

        // An address written across tags ("ipob<em>.org</em>") is read as drawn: a block whose visible text still names
        // one is replaced by the withheld note, as a live update is (ReaderText::liveUpdateHtml).
        return (string) preg_replace_callback('#<(p|li|h[1-6]|blockquote|td|th|figcaption)\b([^>]*)>(.*?)</\1>#is', function (array $m) use ($reader, $pages): string {
            $visible = ReaderText::visibleText($m[3]);
            if ($reader->named($visible) === null && ($pages === [] || ReaderText::pageIn($visible, $pages) === null)) {
                return $m[0];
            }

            return '<'.$m[1].$m[2].'>'.e(ReaderText::WITHHELD_NOTE).'</'.$m[1].'>';
        }, $html);
    }
}
