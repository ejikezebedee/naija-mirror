<?php

namespace App\Services\Seo;

use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Support\Coverage;
use App\Support\PoliticsSitemap;
use Illuminate\Support\Facades\DB;

/**
 * Sitemap index with fixed-size article shards keyed by id range, so a shard's
 * contents only change when articles inside its range change. Shards:
 *   pages            – home, sections, topics, authors, static pages
 *   politics         – political database pages (when the module is present)
 *   articles-{n}     – indexable articles with id in [n*size+1, (n+1)*size]
 * Nothing is listed while SITE_INDEXABLE is false.
 */
class SitemapService
{
    public function shardSize(): int
    {
        return max(100, (int) config('site.sitemap_shard_size'));
    }

    /** @return list<array{name: string, lastmod: ?string}> */
    public function index(): array
    {
        if (! config('site.indexable')) {
            return [];
        }

        $shards = [['name' => 'pages', 'lastmod' => $this->latestModification(Article::query()->indexable())]];
        if (class_exists(PoliticsSitemap::class)) {
            $shards[] = ['name' => 'politics', 'lastmod' => null];
        }

        $size = $this->shardSize();
        // Portable integer division (SQLite lacks FLOOR; MySQL '/' returns decimals): subtract the remainder first.
        $shardExpr = '((id - 1) - ((id - 1) % '.$size.')) / '.$size;
        $rows = Article::query()->indexable()
            ->selectRaw($shardExpr.' AS shard, MAX(COALESCE(content_updated_at, publish_at)) AS lastmod')
            ->groupBy(DB::raw($shardExpr))
            ->orderBy('shard')
            ->get();
        foreach ($rows as $row) {
            $shards[] = ['name' => 'articles-'.(int) $row->shard, 'lastmod' => $row->lastmod ? date(DATE_ATOM, strtotime($row->lastmod.' UTC')) : null];
        }

        return $shards;
    }

    /** @return iterable<array{loc: string, lastmod?: ?string, images?: list<array{loc: string, title?: string}>}>|null null when the shard does not exist */
    public function shard(string $name): ?iterable
    {
        if (! config('site.indexable')) {
            return [];
        }
        if ($name === 'pages') {
            return $this->pages();
        }
        if ($name === 'politics') {
            return class_exists(PoliticsSitemap::class) ? $this->politics() : null;
        }
        if (preg_match('/^articles-(\d+)$/', $name, $m)) {
            return $this->articles((int) $m[1]);
        }

        return null;
    }

    private function pages(): iterable
    {
        yield ['loc' => route('home')];
        foreach (Category::query()->with('parent')->orderBy('position')->get() as $category) {
            $ids = $category->isPolitics() ? $category->children()->pluck('id')->push($category->id)->all() : [$category->id];
            // The Podcast hub lists every episode, whichever section it was filed under.
            $hub = $category->slug === 'podcast' && $category->parent_id === null;
            $latest = Article::query()->indexable()
                ->where(fn ($q) => $q->whereIn('category_id', $ids)->when($hub, fn ($q) => $q->orWhere('kind', 'podcast')))
                ->max('publish_at');
            // The Autonomist Movements hub is listed once, below.
            if ($latest && $category->url() !== route('movements')) {
                yield ['loc' => $category->url(), 'lastmod' => date(DATE_ATOM, strtotime($latest.' UTC'))];
            }
        }
        // The Autonomist Movements hub carries its reference list even before it has stories; its per-country story
        // lists follow the thin-page guard below (global coverage).
        yield ['loc' => route('movements')];
        $movements = Category::query()->where('slug', Coverage::MOVEMENTS_SECTION)->whereNull('parent_id')->value('id');
        if ($movements) {
            foreach (array_keys(Coverage::movementGroups()) as $country) {
                if (Coverage::hasMovementFilter($country) && Article::query()->indexable()->where('category_id', $movements)
                    ->whereHas('tags', fn ($q) => $q->where('slug', $country))->count() >= 3) {
                    yield ['loc' => route('movements.country', $country)];
                }
            }
        }
        // Topic pages are listed only when they have enough reporting to be useful (thin-page guard). A topic named
        // after a place the site follows is listed as its country page (Tag::url()).
        foreach (Tag::query()->withCount(['articles' => fn ($q) => $q->indexable()])->get() as $tag) {
            if ($tag->articles_count >= 3) {
                yield ['loc' => $tag->url()];
            }
        }
        foreach (User::query()->whereHas('articles', fn ($q) => $q->indexable())->get() as $author) {
            yield ['loc' => $author->publicUrl()];
        }
        foreach (['about', 'policy', 'corrections', 'contact'] as $page) {
            yield ['loc' => route($page)];
        }
    }

    private function politics(): iterable
    {
        foreach (PoliticsSitemap::urls() as $url) {
            yield ['loc' => $url['loc'], 'lastmod' => isset($url['lastmod']) ? $url['lastmod']?->format(DATE_ATOM) : null];
        }
    }

    private function articles(int $shard): iterable
    {
        $size = $this->shardSize();
        $query = Article::query()->indexable()->with('leadMedia')
            ->whereBetween('id', [$shard * $size + 1, ($shard + 1) * $size])
            ->orderBy('id');

        foreach ($query->lazyById(500) as $article) {
            $entry = ['loc' => $article->url(), 'lastmod' => ($article->content_updated_at ?? $article->publish_at)?->toAtomString()];
            if ($article->leadMedia?->isPublic()) {
                $entry['images'] = [['loc' => (string) $article->leadMedia->url(1600)]];
            }
            yield $entry;
        }
    }

    private function latestModification($query): ?string
    {
        $value = $query->max(DB::raw('COALESCE(content_updated_at, publish_at)'));

        return $value ? date(DATE_ATOM, strtotime($value.' UTC')) : null;
    }
}
