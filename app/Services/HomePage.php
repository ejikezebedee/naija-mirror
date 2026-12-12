<?php

namespace App\Services;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Setting;
use App\Support\IgboSection;
use App\Support\Podcast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the front page as blocks (owner's request of 2026-12-12, "follow the method" of big news sites): the lead
 * story with its top stories beside it, a row of four cards, a row of five headlines, then one block per section
 * (lead, side list, cards). Every block is optional: a section with no stories is left out. No article appears twice
 * in these blocks. The numbered list is "Most read" only when real human readership exists (article_views, bot
 * views subtracted); being a readership ranking, it may repeat a story shown above. Otherwise it is "Latest": the
 * newest stories not shown anywhere else on the page, so it never repeats one.
 */
class HomePage
{
    /** Default order of section blocks; the newsroom can change it in Publisher settings. */
    public const DEFAULT_SECTIONS = ['igbo', 'politics', 'africa', 'world', 'business', 'sports', 'technology', 'education', 'science', 'health', 'entertainment', 'culture', 'opinion'];

    /** A section block: its lead story, up to three beside it and a row of four cards. */
    public const SECTION_SIZE = 8;

    /** The top block after the lead: three beside it, a row of four cards and a row of five headlines. */
    public const TOP_SIDE = 3;

    public const TOP_CARDS = 4;

    public const TOP_HEADLINES = 5;

    /** The numbered list (Most read, or Latest when there is no real readership). */
    public const RANKED_SIZE = 10;

    public const TRENDING_DAYS = 7;

    public const PODCAST_STRIP_SIZE = 4;

    /** Top stories an editor may pin in "Latest news" (the rest fills with the newest stories). */
    public const TOP_MAX = 5;

    /** @var list<int> */
    private array $shown = [];

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->shown = [];

        $live = $this->take($this->articles()->where('kind', ArticleKind::Live->value)->whereNull('live_ended_at')->limit(3)->get());
        // Editors' choices (Homepage builder) come first; a choice that is no longer public is skipped.
        $curation = self::curation();
        $lead = ($curation['lead_id'] ? $this->articles()->whereKey($curation['lead_id'])->whereNotIn('id', $this->shown)->first() : null)
            ?? $this->articles()->where('featured', true)->whereNotIn('id', $this->shown)->first()
            ?? $this->articles()->whereNotIn('id', $this->shown)->first();
        if ($lead) {
            $this->shown[] = $lead->id;
        }
        $pinned = $curation['top_ids'] === [] ? collect() : $this->articles()->whereKey($curation['top_ids'])->whereNotIn('id', $this->shown)->get()
            ->sortBy(fn (Article $a) => array_search($a->id, $curation['top_ids'], true))->values();
        $this->take($pinned);
        // The top stories: editors' picks first, then the newest. The view splits them into the side list, the card
        // row and the headline row, in that order.
        $topSize = self::TOP_SIDE + self::TOP_CARDS + self::TOP_HEADLINES;
        $briefing = $pinned->concat($this->take($this->articles()->whereNotIn('id', $this->shown)->limit(max(0, $topSize - $pinned->count()))->get()));
        $trending = $this->trending();

        $sections = [];
        foreach (self::configuredSections() as $slug) {
            $category = Category::query()->with('children')->where('slug', $slug)->whereNull('parent_id')->first();
            if (! $category) {
                continue;
            }
            $ids = $category->children->pluck('id')->push($category->id)->all();
            $query = $this->articles()->whereNotIn('id', $this->shown);
            if (IgboSection::covers($category)) {
                // Igbo News also carries stories from other sections that have its topics (as on its own page).
                IgboSection::scope($query, $category, $ids);
            } else {
                $query->where(fn (Builder $q) => $slug === 'opinion'
                    ? $q->whereIn('category_id', $ids)->orWhere('kind', ArticleKind::Opinion->value)
                    : $q->whereIn('category_id', $ids));
            }
            $items = $this->take($query->limit(self::SECTION_SIZE)->get());
            if ($items->isNotEmpty()) {
                $sections[] = ['category' => $category, 'articles' => $items];
            }
        }

        // Without real readership the numbered list is "Latest": the newest stories not already on the page (it
        // used to repeat the top block's headlines), so on a small site it may be short or absent.
        $latest = $trending->isEmpty() ? $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(self::RANKED_SIZE)->get()) : collect();

        $more = $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(6)->get());

        // Podcast episodes get their own strip instead of crowding the news blocks above.
        $podcasts = Podcast::episodes()->limit(self::PODCAST_STRIP_SIZE)->get();

        return compact('live', 'lead', 'briefing', 'trending', 'latest', 'sections', 'more', 'podcasts');
    }

    /** @return list<string> */
    public static function configuredSections(): array
    {
        $configured = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) Setting::get('home.sections', '')) ?: [])));
        $hidden = self::curation()['hidden_sections'];

        return array_values(array_diff($configured !== [] ? $configured : self::DEFAULT_SECTIONS, $hidden));
    }

    /**
     * The editors' front-page choices (Publisher settings, audited with revisions).
     *
     * @return array{lead_id: ?int, top_ids: list<int>, hidden_sections: list<string>}
     */
    public static function curation(): array
    {
        $lead = Setting::get('home.lead_id');
        $top = Setting::get('home.top_ids', []);
        $hidden = Setting::get('home.hidden_sections', []);

        return [
            'lead_id' => is_numeric($lead) ? (int) $lead : null,
            'top_ids' => is_array($top) ? array_values(array_map('intval', $top)) : [],
            'hidden_sections' => is_array($hidden) ? array_values(array_filter($hidden, 'is_string')) : [],
        ];
    }

    /**
     * Most read in the last week, from the aggregate counter (human views only: bot views are
     * subtracted). Shown only when at least three articles have real readers; up to ten.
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

        return $counts->keys()->map(fn ($id) => $articles->get($id))->filter()->take(self::RANKED_SIZE)->values();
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
