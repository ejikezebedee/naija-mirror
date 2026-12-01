<?php

namespace App\Services;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Setting;
use App\Support\Podcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the newspaper-style front page from what is actually published. Every block is optional:
 * a section with no stories is left out, and "Most read" only appears when real readership exists.
 * No article appears twice on the page.
 */
class HomePage
{
    /** Default order of section blocks; the newsroom can change it in Publisher settings. */
    public const DEFAULT_SECTIONS = ['politics', 'business', 'africa', 'world', 'technology', 'education', 'science', 'health', 'entertainment', 'sports', 'culture', 'opinion'];

    public const SECTION_SIZE = 4;

    public const TRENDING_DAYS = 7;

    public const PODCAST_STRIP_SIZE = 4;

    /** @var list<int> */
    private array $shown = [];

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->shown = [];

        $live = $this->take($this->articles()->where('kind', ArticleKind::Live->value)->whereNull('live_ended_at')->limit(3)->get());
        $lead = $this->articles()->where('featured', true)->whereNotIn('id', $this->shown)->first()
            ?? $this->articles()->whereNotIn('id', $this->shown)->first();
        if ($lead) {
            $this->shown[] = $lead->id;
        }
        $briefing = $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(5)->get());
        $featured = $this->take($this->articles()->where('featured', true)->whereNotIn('id', $this->shown)->limit(3)->get());
        $trending = $this->trending();

        $sections = [];
        foreach (self::configuredSections() as $slug) {
            $category = Category::query()->with('children')->where('slug', $slug)->whereNull('parent_id')->first();
            if (! $category) {
                continue;
            }
            $ids = $category->children->pluck('id')->push($category->id)->all();
            $query = $this->articles()->whereNotIn('id', $this->shown)
                ->where(fn (Builder $q) => $slug === 'opinion'
                    ? $q->whereIn('category_id', $ids)->orWhere('kind', ArticleKind::Opinion->value)
                    : $q->whereIn('category_id', $ids));
            $items = $this->take($query->limit(self::SECTION_SIZE)->get());
            if ($items->isNotEmpty()) {
                $sections[] = ['category' => $category, 'articles' => $items];
            }
        }

        $more = $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(6)->get());

        // Podcast episodes get their own strip instead of crowding the news blocks above.
        $podcasts = Podcast::episodes()->limit(self::PODCAST_STRIP_SIZE)->get();

        return compact('live', 'lead', 'briefing', 'featured', 'trending', 'sections', 'more', 'podcasts');
    }

    /** @return list<string> */
    public static function configuredSections(): array
    {
        $configured = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) Setting::get('home.sections', '')) ?: [])));

        return $configured !== [] ? $configured : self::DEFAULT_SECTIONS;
    }

    /**
     * Most read in the last week, from the aggregate counter (human views only: bot views are
     * subtracted). Shown only when at least three articles have real readers.
     *
     * @return Collection<int, Article>
     */
    private function trending(): Collection
    {
        $counts = DB::table('article_views')
            ->where('day', '>=', now()->subDays(self::TRENDING_DAYS)->toDateString())
            ->groupBy('article_id')
            ->selectRaw('article_id, SUM(views - bot_views) as readers')
            ->havingRaw('SUM(views - bot_views) > 0')
            ->orderByDesc('readers')
            ->limit(20)
            ->pluck('readers', 'article_id');
        if ($counts->count() < 3) {
            return collect();
        }

        $articles = Article::query()->visible()->whereKey($counts->keys())->with(['category.parent', 'author'])->get()->keyBy('id');

        return $counts->keys()->map(fn ($id) => $articles->get($id))->filter()->take(5)->values();
    }

    /**
     * @param  Collection<int, Article>  $items
     * @return Collection<int, Article>
     */
    private function take(Collection $items): Collection
    {
        array_push($this->shown, ...$items->pluck('id')->all());

        return $items;
    }

    /** @return Builder<Article> */
    private function articles(): Builder
    {
        return Article::query()->visible()->where('kind', '!=', ArticleKind::Podcast->value)
            ->with(['category.parent', 'author', 'leadMedia'])->orderByDesc('publish_at')->orderByDesc('id');
    }
}
