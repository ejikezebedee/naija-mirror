<?php

namespace App\Support;

use App\Models\Media;
use App\Services\Newsroom\DrawnCovers;
use Illuminate\Support\HtmlString;

/**
 * What stands under a photo: its caption, the year it was taken unless the caption says it, and the credit, in which the
 * name of the licence leads to the licence and "Wikimedia Commons" to the page of the file. Everything is escaped, and only
 * addresses of these two websites ever become links, whatever stands in the database.
 */
final class PhotoCredit
{
    private const LICENCE = '~^https?://creativecommons\.org/(?:licenses|publicdomain)/[a-z0-9./-]{1,100}$~Di';

    private const PAGE = '~^https://commons\.(?:m\.)?wikimedia\.org/(wiki/File:[^\s"<>?#]+)$~Du';

    /** The address of a Creative Commons licence, always https; null for every other address. */
    public static function licenceUrl(?string $address): ?string
    {
        return preg_match(self::LICENCE, (string) $address) === 1 ? (string) preg_replace('~^http:~i', 'https:', (string) $address) : null;
    }

    /** @param  string|null  $caption  a story's own words for this photo, in place of the caption in the library */
    public static function caption(Media $photo, ?string $caption = null): string
    {
        $text = trim((string) (filled($caption) ? $caption : $photo->caption));
        $year = $photo->taken_year;

        return $year === null || preg_match('/(?<!\d)'.$year.'(?!\d)/', $text) === 1 ? $text : trim($text.' Photo taken in '.$year.'.');
    }

    public static function credit(Media $photo): HtmlString
    {
        $credit = trim((string) $photo->credit);
        // A graphic's licence says that it is ours; the credit names the licence of the photo in it.
        $licence = str_replace(DrawnCovers::GRAPHIC.', with a photo under ', '', (string) $photo->license);
        $page = preg_match(self::PAGE, (string) $photo->source_url, $m) === 1 ? 'https://commons.wikimedia.org/'.$m[1] : null;
        $links = [];
        foreach ([[$licence, self::licenceUrl($photo->licence_url), 'license noopener'], ['Wikimedia Commons', $page, 'noopener']] as [$words, $address, $rel]) {
            $at = $address === null || $words === '' ? false : strrpos($credit, $words);
            if ($at !== false) {
                $links[$at] = [$words, $address, $rel];
            }
        }
        ksort($links);
        $html = '';
        $done = 0;
        foreach ($links as $at => [$words, $address, $rel]) {
            if ($at >= $done) {
                $html .= e(substr($credit, $done, $at - $done)).'<a href="'.e($address).'" rel="'.$rel.'">'.e($words).'</a>';
                $done = $at + strlen($words);
            }
        }

        return new HtmlString($html.e(substr($credit, $done)));
    }
}
