<?php

namespace App\Services\Seo;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Tag;
use App\Models\Setting;
use App\Models\User;
use App\Services\Content\ContentRenderer;
use App\Support\Coverage;
use App\Support\EditorialSections;
use App\Support\Hubs;
use App\Support\IgboSection;
use App\Support\NigerianStates;
use App\Support\PoliticsSitemap;
use Illuminate\Support\Facades\DB;

/**
 * Sitemap index with fixed-size article shards keyed by id range, so a shard's
 * contents only change when articles inside its range change. Shards:
 *   pages            – home, sections, topics, authors, static pages
 *   politics         – political database pages (when the module is present and has at least one address)
 *   articles-{n}     – indexable articles with id in [n*size+1, (n+1)*size]
 * Nothing is listed while SITE_INDEXABLE is false.
 */
class SitemapService
{
    public function shardSize(): int
    {
        return min(50000, max(100, (int) config('site.sitemap_shard_size')));
    }

    /** @return list<array{name: string, lastmod: ?string}> */
    public function index(): array
    {
        if (! config('site.indexable')) {
            return [];
        }

        $shards = [['name' => 'pages', 'lastmod' => $this->latestModification(Article::query()->indexable())]];
        // An empty urlset is never advertised: the politics shard is listed only once it has an address.
        if (class_exists(PoliticsSitemap::class) && $this->politicsHasUrls()) {
            $shards[] = ['name' => 'politics', 'lastmod' => null];
        }

        $size = $this->shardSize();
        // Portable integer division (SQLite lacks FLOOR; MySQL '/' returns decimals): subtract the remainder first.
        $shardExpr = '((id - 1) - ((id - 1) % '.$size.')) / '.$size;
        $rows = Article::query()->indexable()
            ->selectRaw($shardExpr.' AS shard, MAX('.Article::MODIFIED_AT_SQL.') AS lastmod')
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
        $latest = Article::query()->visible()->max('publish_at');
        if ($latest) {
            yield ['loc' => route('latest'), 'lastmod' => date(DATE_ATOM, strtotime($latest.' UTC'))];
        }
        // The rooms beside the news (App\Support\Rooms): each is listed once it has something in it.
        $video = \App\Support\Rooms::videos()->where('indexable', true)->max('publish_at');
        if ($video) {
            yield ['loc' => route('videos'), 'lastmod' => date(DATE_ATOM, strtotime($video.' UTC'))];
        }
        if (\App\Support\Members::open()) {
            yield ['loc' => route('membership')];
            yield ['loc' => route('membership.gift')];
        }
        if (\App\Support\Rooms::shopOpen()) {
            yield ['loc' => route('shop')];
            foreach (\App\Support\Rooms::products() as $product) {
                yield ['loc' => $product->url(), 'lastmod' => $product->updated_at?->toAtomString(), 'images' => $product->gallery()->map(fn ($m) => ['loc' => (string) $m->url(1200)])->filter(fn (array $i) => $i['loc'] !== '')->values()->all()];
            }
            if (\App\Models\Product::hasCatalogue()) {
                foreach (\App\Models\ProductCollection::query()->whereHas('products', fn ($q) => $q->where('published', true))->get() as $collection) {
                    yield ['loc' => $collection->url()];
                }
            }
            foreach (app(\App\Services\Shop\Contents::class)->pages() as $page) {
                yield ['loc' => route('shop.page', $page['slug']), 'lastmod' => $page['at']];
            }
        }
        // Personal stories: here only, never in the news sitemap or the article lists.
        if (\App\Support\StoryRoom::open()) {
            yield ['loc' => route('storytellers')];
            foreach (\App\Models\Storyteller::visible()->lazyById(200) as $person) {
                yield ['loc' => $person->url()];
            }
            foreach (\App\Models\StorytellerStory::visible()->reorder()->lazyById(200) as $story) {
                yield ['loc' => $story->url(), 'lastmod' => $story->updated_at?->toAtomString()];
            }
        }
        foreach (Category::query()->with('parent')->orderBy('position')->get() as $category) {
            // A section's page lists its sub-sections' stories too (World: Asia, Americas), so they date its entry.
            $ids = $category->children()->pluck('id')->push($category->id)->all();
            // The Podcast hub lists every episode, whichever section it was filed under.
            $hub = $category->slug === 'podcast' && $category->parent_id === null;
            // Igbo News pages also list stories from other sections that carry their topic (IgboSection).
            $igboTopics = IgboSection::topicSlugsFor($category);
            $latest = Article::query()->indexable()
                ->where(fn ($q) => $q->whereIn('category_id', $ids)->when($hub, fn ($q) => $q->orWhere('kind', 'podcast'))
                    ->when($igboTopics !== [], fn ($q) => $q->orWhereHas('tags', fn ($t) => $t->whereIn('tags.slug', $igboTopics))))
                ->max('publish_at');
            // The Autonomist Movements hub is listed once, below. The Podcast hub is noindex until it has a public episode
            // (podcast.blade.php), so until then it stays out of the sitemap, as other empty pages do.
            if ($hub && ! \App\Support\Podcast::episodes()->exists()) {
                continue;
            }
            // Transfer Mirror: its front page as every section's, then a page for each format with a story to show.
            if (\App\Support\TransferMirror::covers($category)) {
                if (! \App\Support\TransferMirror::enabled()) {
                    continue;
                }
                $dates = Article::query()->indexable()->where('category_id', $category->id)->whereNotNull('football_format')
                    ->groupBy('football_format')->selectRaw('football_format, MAX(publish_at) as newest')->toBase()->pluck('newest', 'football_format');
                foreach (array_intersect(array_keys(\App\Support\TransferMirror::FORMATS), $dates->keys()->all()) as $format) {
                    yield ['loc' => route('football.format', $format), 'lastmod' => date(DATE_ATOM, strtotime($dates[$format].' UTC'))];
                }
            }
            if ($latest && $category->url() !== route('movements')) {
                yield ['loc' => $category->url(), 'lastmod' => date(DATE_ATOM, strtotime($latest.' UTC'))];
            }
        }
        // The Autonomist Movements hub shows only news (owner's decision of 2026-12-12, MV-9): it is listed once it has a
        // story, dated by its latest one; its per-country story lists follow the thin-page guard below (global coverage).
        $movements = Category::query()->where('slug', Coverage::MOVEMENTS_SECTION)->whereNull('parent_id')->first();
        if ($movements) {
            $sectionIds = $movements->children()->pluck('id')->push($movements->id)->all();
            $latest = Article::query()->indexable()->whereIn('category_id', $sectionIds)->max('publish_at');
            if ($latest) {
                yield ['loc' => route('movements'), 'lastmod' => date(DATE_ATOM, strtotime($latest.' UTC'))];
            }
            foreach (array_keys(Coverage::movementGroups()) as $country) {
                if (Coverage::hasMovementFilter($country) && $this->countryStories($country)->whereIn('category_id', $sectionIds)->count() >= 3) {
                    yield ['loc' => route('movements.country', $country)];
                }
            }
        }
        // Coverage hubs (config/hubs.php): listed exactly when their page is indexable (Hubs::indexable, the rule the
        // page's robots tag uses: three published stories or a verified record), dated by their latest indexable story.
        foreach (array_keys(Hubs::all()) as $slug) {
            if (Hubs::indexable((string) $slug)) {
                $latest = Hubs::stories((string) $slug)->where('indexable', true)->max('publish_at');
                yield array_filter(['loc' => Hubs::url((string) $slug), 'lastmod' => $latest ? date(DATE_ATOM, strtotime($latest.' UTC')) : null]);
            }
        }
        // Editorial sections (config/editorial_sections.php): listed exactly when they have opened (EditorialSections::isOpen,
        // the rule the page's robots tag uses), dated by their latest indexable story. A database section of the same slug
        // owns the address (SectionController::section) and is listed with the sections above.
        foreach (EditorialSections::open() as $slug) {
            if (! Category::query()->where('slug', $slug)->exists()) {
                $latest = EditorialSections::stories($slug)->where('indexable', true)->max('publish_at');
                yield array_filter(['loc' => EditorialSections::url($slug), 'lastmod' => $latest ? date(DATE_ATOM, strtotime($latest.' UTC')) : null]);
            }
        }
        // Topic pages are listed only when they have enough reporting to be useful (thin-page guard). Topics that
        // stand for a place the site follows are listed once, as its country page, counted across its topics. Topics
        // that cross-list on Igbo News are their section's page, which is listed with the sections above.
        $countries = [];
        foreach (Tag::query()->withCount(['articles' => fn ($q) => $q->indexable()])->get() as $tag) {
            $country = Coverage::countryOfTag($tag);
            $igbo = IgboSection::sectionOfTag($tag) !== null;
            // A topic that stands for a Nigerian state is listed only as its state page, below.
            $state = $country === null && ! $igbo ? NigerianStates::stateOfTag($tag) : null;
            if ($country !== null) {
                $countries[$country] = true;
            } elseif ($state === null && ! $igbo && $tag->articles_count >= 3) {
                yield ['loc' => $tag->url()];
            }
        }
        foreach (array_keys($countries) as $country) {
            if ($this->countryStories($country)->count() >= 3) {
                yield ['loc' => route('country', $country)];
            }
        }
        // Nigeria's states and the FCT (config/nigeria.php): a state page is listed once it has three indexable stories,
        // and the list of states once one state page is (the rule their robots tags use). One grouped count for all states.
        $listedStates = 0;
        foreach (NigerianStates::indexableCounts() as $state => $count) {
            if ($count >= NigerianStates::THIN_UNDER) {
                $listedStates++;
                yield ['loc' => route('nigeria.state', $state)];
            }
        }
        if ($listedStates > 0) {
            yield ['loc' => route('nigeria.states')];
        }
        // One entry per public profile: accounts merged into another profile (NewsroomByline) are listed as that profile.
        // Sponsored stories carry the sponsor, not a byline, so they never put an author page in the sitemap (it 404s).
        $profiles = User::query()->with('profileUser')->whereHas('articles', fn ($q) => $q->indexable()->bylined())->orderBy('id')->get()
            ->map(fn (User $author) => $author->publicUrl())->unique()->values();
        foreach ($profiles as $url) {
            yield ['loc' => $url];
        }
        // Match the static page robots policy: unpublished publisher text is noindex.
        foreach (['about' => 'page.about', 'policy' => 'page.editorial_policy'] as $page => $key) {
            if (Setting::get($key)) {
                yield ['loc' => route($page)];
            }
        }
        foreach (['corrections', 'contact'] as $page) {
            yield ['loc' => route($page)];
        }
    }

    /** Indexable stories tagged with the topic(s) that stand for a place (Coverage::countryTagIds). */
    private function countryStories(string $country): \Illuminate\Database\Eloquent\Builder
    {
        $ids = Coverage::countryTagIds($country);

        return Article::query()->indexable()->whereHas('tags', fn ($q) => $q->whereIn('tags.id', $ids === [] ? [0] : $ids));
    }

    private function politicsHasUrls(): bool
    {
        foreach (PoliticsSitemap::urls() as $url) {
            return true;
        }

        return false;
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

        // Read 500 stories at a time, with one query for the approved photos their bodies show.
        foreach ($query->lazyById(500)->chunk(500) as $chunk) {
            $bodyMedia = $this->bodyMedia($chunk);
            foreach ($chunk as $article) {
                // lastmod: the last change, never before first publication (Article::modifiedAt).
                $entry = ['loc' => $article->url(), 'lastmod' => $article->modifiedAt()?->toAtomString()];
                $images = [];
                if ($article->leadMedia?->isPublic()) {
                    $images[] = (string) $article->leadMedia->url(1600);
                }
                // Photos placed in the story's text (markdown "![alt](media:ID)"), the ones the page shows: approved,
                // with files. Each address once; Google reads at most 1,000 images per page.
                foreach ($article->body_format === 'markdown' ? ContentRenderer::referencedMediaIds((string) $article->body) : [] as $id) {
                    if (isset($bodyMedia[$id]) && ($article->kind !== ArticleKind::Sponsored || Media::forSaleOnly($bodyMedia[$id]) !== null)) {
                        $images[] = (string) $bodyMedia[$id]->url(1600);
                    }
                }
                $images = array_slice(array_values(array_unique($images)), 0, 1000);
                if ($images !== []) {
                    $entry['images'] = array_map(fn (string $loc) => ['loc' => $loc], $images);
                }
                yield $entry;
            }
        }
    }

    /**
     * The public photos the given stories place in their text, by id: approved media with files (Media::isPublic), the
     * same ones ContentRenderer shows. Uploaded to this site's own storage, so an address is never an outside website.
     *
     * @param  iterable<Article>  $articles
     * @return array<int, Media>
     */
    private function bodyMedia(iterable $articles): array
    {
        $ids = [];
        foreach ($articles as $article) {
            if ($article->body_format === 'markdown') {
                array_push($ids, ...ContentRenderer::referencedMediaIds((string) $article->body));
            }
        }
        if ($ids === []) {
            return [];
        }

        return Media::query()->whereIn('id', array_values(array_unique($ids)))->where('status', Media::APPROVED)->get()
            ->filter(fn (Media $media) => $media->isPublic())->keyBy('id')->all();
    }

    private function latestModification($query): ?string
    {
        $value = $query->max(DB::raw(Article::MODIFIED_AT_SQL));

        return $value ? date(DATE_ATOM, strtotime($value.' UTC')) : null;
    }
}
