<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Services\ContentCache;
use App\Services\Seo\SitemapService;
use Illuminate\Http\Response;

class FeedController
{
    public function __construct(private readonly ContentCache $cache) {}

    public function robots(): Response
    {
        $body = config('site.indexable')
            ? "User-agent: *\nDisallow: /admin\nDisallow: /login\nDisallow: /search\nDisallow: /preview/\nDisallow: /invitations/\nDisallow: /newsletter/\n\nSitemap: ".route('sitemap')."\nSitemap: ".route('sitemap.news')."\n"
            : "User-agent: *\nDisallow: /\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    public function sitemapIndex(SitemapService $sitemaps): Response
    {
        $shards = $this->cache->remember('sitemap-index', fn () => $sitemaps->index(), 300, 3600);

        return $this->xml('sitemaps.index', ['shards' => $shards]);
    }

    public function sitemap(SitemapService $sitemaps, string $name): Response
    {
        $entries = $this->cache->remember('sitemap:'.$name, function () use ($sitemaps, $name) {
            $shard = $sitemaps->shard($name);

            return $shard === null ? null : iterator_to_array((fn () => yield from $shard)(), false);
        }, 300, 3600);
        abort_if($entries === null, 404);

        return $this->xml('sitemaps.urlset', ['entries' => $entries]);
    }

    /** Google News sitemap: articles from the last 48 hours, at most 1,000. */
    public function newsSitemap(): Response
    {
        $articles = config('site.indexable')
            ? $this->cache->remember('news-sitemap', fn () => Article::query()->indexable()->with('tags')
                ->whereIn('kind', ['news', 'analysis', 'fact-check', 'live', 'explainer'])
                ->where('publish_at', '>=', now()->subDays(config('site.news_sitemap_days')))
                ->latest('publish_at')->limit(config('site.news_sitemap_limit'))->get(), 120, 600)
            : collect();

        return $this->xml('sitemaps.news', ['articles' => $articles]);
    }

    public function feed(): Response
    {
        $articles = config('site.indexable')
            ? $this->cache->remember('rss', fn () => Article::query()->indexable()->with(['category', 'author'])
                ->orderByDesc('publish_at')->limit(30)->get(), 120, 600)
            : collect();

        $response = $this->xml('feed', ['articles' => $articles], 'application/rss+xml; charset=UTF-8');
        // Conditional requests: feed readers that send If-Modified-Since get 304 when nothing changed.
        $lastModified = $articles->max(fn ($a) => $a->content_updated_at ?? $a->publish_at);
        if ($lastModified !== null) {
            $response->setLastModified($lastModified);
            $response->isNotModified(request());
        }

        return $response;
    }

    private function xml(string $view, array $data, string $type = 'application/xml; charset=UTF-8'): Response
    {
        return response()->view($view, $data, 200, ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=300']);
    }
}
