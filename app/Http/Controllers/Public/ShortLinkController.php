<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Services\ContentCache;
use App\Support\ShortLink;
use Illuminate\Http\RedirectResponse;

/**
 * /s/<code>: forwards a short share link to the story's own /news/ address. Only published, visible stories
 * forward; a draft, a scheduled or embargoed story and an unknown code all get the same 404, so the link never
 * reveals that an unpublished story exists. The destination is always this site's own story route (no open
 * redirect), and the link itself is never indexed.
 *
 * Cache: a code above the highest visible story number is answered 404 without writing anything to the cache, so
 * the visitor-chosen codes can only ever create one cache entry per real story number (plus the one for the
 * highest number). The route is also rate limited ('short-links' in AppServiceProvider).
 */
class ShortLinkController
{
    public function __invoke(string $code, ContentCache $cache): RedirectResponse
    {
        $id = ShortLink::id($code);
        abort_if($id === null || $id > $cache->remember('short-link:max-id', fn () => (int) Article::query()->visible()->max('id'), 60, 300), 404);

        $slug = $cache->remember('short-link:'.$id, fn () => ['slug' => Article::query()->visible()->whereKey($id)->value('slug')], 60, 300)['slug'];
        abort_if(! is_string($slug) || $slug === '', 404);

        return redirect()->to(route('article', $slug), 301)->withHeaders([
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
