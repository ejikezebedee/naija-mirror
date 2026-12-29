<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Category;
use App\Support\IgboSection;
use App\Support\TransferMirror;
use App\Services\ContentCache;
use App\Services\Seo\SitemapService;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class FeedController
{
    public function __construct(private readonly ContentCache $cache) {}

    public function robots(): Response
    {
        $body = config('site.indexable')
            ? "User-agent: *\nDisallow: /admin\nDisallow: /login\nDisallow: /search\nDisallow: /cart\nDisallow: /shop/order/\nDisallow: /shop/pay/\nDisallow: /shop/paid/\nDisallow: /shop/download/\nDisallow: /shop/file/\nDisallow: /wholesale\nDisallow: /preview/\nDisallow: /invitations/\nDisallow: /newsletter/\nDisallow: /ad/\n\nSitemap: ".route('sitemap')."\nSitemap: ".route('sitemap.news')."\n"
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
        // Only the fixed shards and the article shards the index lists are built and kept: any other name is a 404 before
        // the cache is touched, so made-up names cannot add cache entries (the index itself is one key).
        $listed = array_column($this->cache->remember('sitemap-index', fn () => $sitemaps->index(), 300, 3600), 'name');
        if ($name !== 'pages' && $name !== 'politics' && ! in_array($name, $listed, true)) {
            abort(404);
        }
        $entries = $this->cache->remember('sitemap:'.$name, function () use ($sitemaps, $name) {
            $shard = $sitemaps->shard($name);

            return $shard === null ? null : iterator_to_array((fn () => yield from $shard)(), false);
        }, 300, 3600);
        abort_if($entries === null, 404);

        return $this->xml('sitemaps.urlset', ['entries' => $entries]);
    }

    /** ads.txt for advertising partners, entered in Publisher settings. 404 until there is one. */
    public function adsTxt(): Response
    {
        $text = (string) \App\Models\Setting::get('commercial.ads_txt', '');
        abort_if(trim($text) === '', 404);

        return response(str_replace("\r\n", "\n", trim($text))."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'public, max-age=3600']);
    }

    /**
     * Google News sitemap: articles from the last 48 hours, at most 1,000. A story is in the window only when both its
     * publication time and the date the entry shows (<news:publication_date>: first publication, else publish_at) are
     * recent, so a story first published long ago never re-enters it with its old date. Newest first by that date.
     */
    public function newsSitemap(): Response
    {
        $published = DB::raw('COALESCE(first_published_at, publish_at)');
        $articles = config('site.indexable')
            ? $this->cache->remember('news-sitemap:v3', fn () => Article::query()->indexable()->with('category')
                ->whereIn('kind', ['news', 'analysis', 'fact-check', 'live', 'explainer'])
                ->where('publish_at', '>=', $cutoff = now()->subDays((int) config('site.news_sitemap_days')))
                ->where($published, '>=', $cutoff)
                ->orderByDesc($published)->orderByDesc('id')->limit(min(1000, (int) config('site.news_sitemap_limit')))->get(), 120, 600)
            : collect();

        return $this->xml('sitemaps.news', ['articles' => $articles]);
    }

    /**
     * The reader feed (/feed.xml): the 30 newest public stories, for feed readers and other distribution. Search
     * visibility is a separate matter (owner, 2026-12-13): a story marked "don't show in Google" (indexable false) is
     * still an ordinary public story and stays in this feed. Only public stories are listed (Article::visible(): never
     * a draft, a story in review, a scheduled story before its time, an embargoed or an archived one). This feed is not
     * a sitemap: robots.txt lists only the sitemaps; a feed for search engines is feedForSearch().
     */
    public function feed(): Response
    {
        $articles = config('site.indexable')
            ? $this->cache->remember('rss:v3', fn () => TransferMirror::hideWhenOff(Article::query()->visible())->with(['category', 'author', 'leadMedia'])
                ->orderByDesc('publish_at')->orderByDesc('id')->limit(30)->get(), 120, 600)
            : collect();

        return $this->rss($articles, route('feed'));
    }

    /**
     * The feed for search engines (/feed-index.xml): the same as the reader feed but only stories that may be shown in
     * Google (Article::indexable()), so it can be submitted to Search Console as a sitemap without listing a story marked
     * "don't show in Google".
     */
    public function feedForSearch(): Response
    {
        $articles = config('site.indexable')
            ? $this->cache->remember('rss-index:v2', fn () => TransferMirror::hideWhenOff(Article::query()->indexable())->with(['category', 'author', 'leadMedia'])
                ->orderByDesc('publish_at')->orderByDesc('id')->limit(30)->get(), 120, 600)
            : collect();

        return $this->rss($articles, route('feed.search'));
    }

    /**
     * One section's reader feed (/sections/<slug>/feed.xml; SEO programme Phase 2: "RSS feeds, global and
     * category-specific"): the 30 newest public stories the section's page lists (its sub-sections too, and on Igbo
     * News the stories carrying its topics). Like /feed.xml it lists public stories (Article::visible()), including
     * stories marked "Don't show in Google": a feed is distribution, not a sitemap, and robots.txt does not list it.
     * Unknown sections are a 404 before the cache is touched; the Podcast section forwards to the podcast feed.
     */
    public function sectionFeed(string $slug): Response|\Illuminate\Http\RedirectResponse
    {
        $category = Category::query()->with('children')->where('slug', $slug)->firstOrFail();
        if ($category->slug === 'podcast' && $category->parent_id === null) {
            return redirect()->route('podcast.feed', status: 301);
        }
        abort_if(TransferMirror::covers($category) && ! TransferMirror::enabled(), 404);
        $ids = $category->children->pluck('id')->push($category->id)->all();
        $articles = config('site.indexable')
            ? $this->cache->remember('rss:section:v2:'.$category->id, fn () => IgboSection::scope(TransferMirror::hideWhenOff(Article::query()->visible()), $category, $ids)
                ->with(['category', 'author', 'leadMedia'])->orderByDesc('publish_at')->orderByDesc('id')->limit(30)->get(), 120, 600)
            : collect();

        return $this->rss($articles, route('section.feed', $category->slug), [
            'title' => $category->name.' | '.config('app.name'),
            'link' => $category->url(),
            'description' => $category->description ?: $category->name.' from '.config('app.name').'.',
        ]);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Article>  $articles
     * @param  array{title: string, link: string, description: string}|null  $channel  null: the whole site
     */
    private function rss(\Illuminate\Support\Collection $articles, string $self, ?array $channel = null): Response
    {
        $response = $this->xml('feed', ['articles' => $articles, 'self' => $self, 'channel' => $channel], 'application/rss+xml; charset=UTF-8');
        // Conditional requests: the ETag is a hash of the feed itself, so it changes whenever an item
        // is added, edited or REMOVED (a date-based Last-Modified would not notice removals).
        $response->setEtag(md5((string) $response->getContent()));
        $response->isNotModified(request());

        return $response;
    }

    private function xml(string $view, array $data, string $type = 'application/xml; charset=UTF-8'): Response
    {
        return response()->view($view, $data, 200, ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=300']);
    }
}
