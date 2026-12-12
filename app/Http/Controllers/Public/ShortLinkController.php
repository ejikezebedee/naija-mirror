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
 */
class ShortLinkController
{
    public function __invoke(string $code, ContentCache $cache): RedirectResponse
    {
        $id = ShortLink::id($code);
        $slug = $id === null ? null
            : $cache->remember('short-link:'.$id, fn () => ['slug' => Article::query()->visible()->whereKey($id)->value('slug')], 60, 300)['slug'];
        abort_if(! is_string($slug) || $slug === '', 404);

        return redirect()->to(route('article', $slug), 301)->withHeaders([
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
