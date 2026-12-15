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
    /** The rendered HTML of a staff-typed page as readers may see it. */
    public static function forReaders(string $html): string
    {
        $site = ProfileLinks::site();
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
