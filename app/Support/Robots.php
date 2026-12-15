<?php

namespace App\Support;

/**
 * The robots meta value of every public page, in one place (SEO programme, Phase 2 and Phase 6).
 *
 * An indexable page lets search engines show a large image preview (Google Discover and Top stories need
 * max-image-preview:large for large cards; https://developers.google.com/search/docs/appearance/google-discover) and a
 * snippet of any length. Every other page keeps its own "do not index" value (noindex,follow for thin listings,
 * noindex,nofollow for previews and stories marked "Don't show in Google"). While the site is not indexable (staging,
 * development) nothing is ever indexable, whatever the page says.
 */
final class Robots
{
    public const INDEX = 'index,follow,max-image-preview:large,max-snippet:-1';

    public const NOINDEX = 'noindex,follow';

    public static function for(bool $indexable, string $otherwise = self::NOINDEX): string
    {
        return config('site.indexable') && $indexable ? self::INDEX : $otherwise;
    }
}
