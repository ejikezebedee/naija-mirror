<?php

namespace App\Http\Controllers\Public;

use App\Models\Category;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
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
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']])['page'] ?? 1;
        $episodes = Podcast::episodes()->paginate(config('site.per_page'), ['*'], 'page', $page)->withQueryString();
        abort_if($page > 1 && $page > $episodes->lastPage(), 404);

        return view('podcast', [
            'episodes' => $episodes,
            'category' => Category::query()->where('slug', 'podcast')->first(),
            'title' => Podcast::title(),
            'description' => Podcast::description(),
        ]);
    }

    /**
     * RSS 2.0 with the Apple Podcasts (itunes:) and Podcasting 2.0 (podcast:) elements. Like /feed.xml it lists
     * nothing while the site is not indexable (staging), and only visible, indexable episodes with audio.
     */
    public function feed(Request $request, ContentRenderer $renderer): Response
    {
        $episodes = config('site.indexable')
            ? $this->cache->remember('podcast-feed', fn () => Podcast::episodes()->where('indexable', true)->limit(300)->get(), 120, 600)
            : collect();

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
