<?php

namespace App\Http\Controllers\Public;

use App\Models\Category;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
use App\Support\ListingPaginator;
use App\Support\Podcast;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** The podcast hub (/podcast) and the podcast RSS feed for Apple Podcasts, Spotify and other apps. */
class PodcastController
{
    public function __construct(private readonly ContentCache $cache) {}

    public function index(Request $request): View
    {
        $episodes = ListingPaginator::for($request, Podcast::episodes(), (int) config('site.per_page'));

        return view('podcast', [
            'episodes' => $episodes,
            'category' => Category::query()->where('slug', 'podcast')->first(),
            'title' => Podcast::title(),
            'description' => Podcast::description(),
        ]);
    }

    /**
     * RSS 2.0 with the Apple Podcasts (itunes:) and Podcasting 2.0 (podcast:) elements, the reader feed podcast apps
     * subscribe to. Like /feed.xml it lists nothing while the site is not indexable (staging), and every public episode
     * with audio (Podcast::episodes(): Article::visible()). An episode marked "don't show in Google" stays in it: search
     * visibility is not distribution (owner, 2026-12-13). It is not a sitemap and robots.txt does not list it.
     */
    public function feed(Request $request, ContentRenderer $renderer): Response
    {
        $episodes = config('site.indexable')
            ? $this->cache->remember('podcast-feed:v2', fn () => Podcast::episodes()->limit(300)->get(), 120, 600)
            : collect();
        // A podcast app cannot sign in: an episode kept for members is listed when it opens for everyone.
        $episodes = $episodes->reject(fn (\App\Models\Article $episode) => \App\Support\Members::locks($episode));

        $response = response()->view('podcast-feed', [
            'episodes' => $episodes,
            'renderer' => $renderer,
        ], 200, ['Content-Type' => 'application/rss+xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=300']);
        // Same rule as the site feed: the ETag is a hash of the feed itself, so it changes on every edit or removal.
        $response->setEtag(md5((string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
