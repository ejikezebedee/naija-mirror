<?php

namespace App\Services;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\Setting;
use App\Support\Coverage;
use App\Support\EditorialSections;
use App\Support\IgboSection;
use App\Support\Podcast;
use App\Support\Rooms;
use Carbon\CarbonInterface;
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
 *
 * Placement rules (audit brief of 2026-12-13, P1 item 8 and P2 item 11), written here and on the Front page screen:
 *  1. Editors' choices come first: the lead, the pinned top stories and the "Nigeria & South East" picks.
 *  2. Without a chosen lead: the featured story, else the newest Nigeria or South-East story of the last
 *     HOME_DESK_LEAD_HOURS hours, else the newest story. Within each of the last two, a story with its own photograph
 *     comes first (2026-12-17: on a phone the lead is the first thing a reader sees, and a lead without a photo shows
 *     the "No photograph" section card, read as "images don't display"): the newest Nigeria or South-East story of the
 *     last HOME_DESK_LEAD_HOURS hours that has a photo, else the newest one without; then the newest story of the last
 *     HOME_DESK_LEAD_HOURS hours that has a photo, else the newest story. An older story is never pulled up for its
 *     photo, and the story it passes over keeps its place in the blocks below (nothing leaves the page).
 *  3. "Nigeria & South East" (HOME_DESK_SIZE stories, right under the lead): the editors' picks, then the newest
 *     stories about Nigeria or the South-East (self::homeDesk). International coverage keeps its places below.
 *  4. The stories beside the lead, when not pinned: newest first, but no two from the same section and not the lead's
 *     section, so one busy desk cannot fill the top of the page. When there are not enough sections, the newest fill in.
 *  5. Choices expire (owner's complaint of 2026-12-15: one story led for three days while the newsroom published about
 *     18 a morning). The chosen lead, a featured story and the pinned top and "Nigeria & South East" stories are
 *     honoured for HOME_LEAD_MAX_HOURS (config site.home_lead_max_hours, default 24) after the later of the story's
 *     publication and the moment the choice was made: the Front page save for the screen's choices, featured_at (a
 *     person turned "featured" on or saved the story again with it ticked) for "featured". After that rules 2 to 4 fill the place. Nothing is deleted: the setting and the flag stay,
 *     and saving them again renews them.
 *  6. Editorial sections (config/editorial_sections.php, register item ENG-07): after every EDITORIAL_EVERY section blocks
 *     comes the next open editorial section (App\Support\EditorialSections::isOpen) that still has at least
 *     EDITORIAL_MIN stories not shown above it, with up to EDITORIAL_SIZE of them; open sections not placed that way
 *     follow the last section block. Like every block, each takes the newest stories not already on the page, in the
 *     order the page shows them, so a section that has not opened, or whose stories are all shown above, has no block.
 *     It never takes the last stories of a section block further down: a later section with no more than
 *     EDITORIAL_SIZE stories left keeps its newest one, so it still gets its block.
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

    /** Rule 6: an editorial section block shows up to this many stories, and only with at least EDITORIAL_MIN. */
    public const EDITORIAL_SIZE = 4;

    public const EDITORIAL_MIN = 2;

    /** Rule 6: one editorial section block after every this many section blocks. */
    public const EDITORIAL_EVERY = 2;

    /** The numbered list (Most read, or Latest when there is no real readership). */
    public const RANKED_SIZE = 10;

    public const TRENDING_DAYS = 7;

    /** Stories the readership ranking looks at (some may no longer be public). */
    public const MOST_READ_POOL = 20;

    public const PODCAST_STRIP_SIZE = 4;

    /** The Watch room on the front page: one large video and a row of three. */
    public const VIDEO_BAND_SIZE = 4;

    public const SHOP_SHELF_SIZE = 4;

    /** Top stories an editor may pin in "Latest news" (the rest fills with the newest stories). */
    public const TOP_MAX = 5;

    /** The "Nigeria & South East" row under the lead (rule 3). */
    public const HOME_DESK_SIZE = 4;

    /** How recent a Nigeria or South-East story must be to become the automatic lead (rule 2). */
    public const HOME_DESK_LEAD_HOURS = 24;

    /** Rule 2: stories with an approved photo looked at for the automatic lead. */
    private const LEAD_PHOTO_POOL = 10;

    /** Rule 2: kinds the photo preference never lifts into the lead (paid and opinion content). */
    private const NOT_LIFTED_FOR_PHOTO = [ArticleKind::Sponsored->value, ArticleKind::Opinion->value];

    /** Candidates looked at when spreading the side stories across sections (rule 4). */
    private const SIDE_POOL = 40;

    /** @var list<int> */
    private array $shown = [];

    /** @return array<string, mixed> */
    public function build(): array
    {
        $this->shown = [];

        $live = $this->take($this->articles()->where('kind', ArticleKind::Live->value)->whereNull('live_ended_at')->limit(3)->get());
        // Editors' choices (Homepage builder) come first; a choice that is no longer public, or no longer fresh (rule 5),
        // is skipped.
        $curation = self::curation();
        $chosenAt = self::chosenAt();
        $chosenLead = $curation['lead_id'] ? $this->articles()->whereKey($curation['lead_id'])->whereNotIn('id', $this->shown)->first() : null;
        $cutoff = now()->subHours(self::choiceHours());
        $recent = now()->subHours(self::HOME_DESK_LEAD_HOURS);
        // Rule 2: editors' choices as they are; in the automatic places, a story with a photo first (same window).
        $lead = ($chosenLead && self::isFresh($chosenLead->publish_at, $chosenAt['lead']) ? $chosenLead : null)
            ?? $this->articles()->where('featured', true)->whereNotIn('id', $this->shown)
                ->where(fn (Builder $q) => $q->where('publish_at', '>=', $cutoff)->orWhere('featured_at', '>=', $cutoff))->first()
            ?? $this->newestWithPhoto(self::homeDesk($this->articles())->whereNotIn('id', $this->shown)->where('publish_at', '>=', $recent))
            ?? self::homeDesk($this->articles())->whereNotIn('id', $this->shown)->where('publish_at', '>=', $recent)->first()
            ?? $this->newestWithPhoto($this->articles()->whereNotIn('id', $this->shown)->where('publish_at', '>=', $recent))
            ?? $this->articles()->whereNotIn('id', $this->shown)->first();
        if ($lead) {
            $this->shown[] = $lead->id;
        }
        $pinned = $this->take($this->chosen($curation['top_ids'], $chosenAt['top']));
        // Nigeria & South East (rule 3): taken before the automatic top stories, so the newest home stories sit in their
        // own row and the top stories beside the lead stay open to every desk, international included.
        $deskPicks = $this->take($this->chosen($curation['desk_ids'], $chosenAt['desk'])->take(self::HOME_DESK_SIZE));
        $homeDesk = $deskPicks->concat($this->take(self::homeDesk($this->articles())->whereNotIn('id', $this->shown)
            ->limit(max(0, self::HOME_DESK_SIZE - $deskPicks->count()))->get()));
        // The top stories: editors' picks first, then the side list spread across sections (rule 4), then the newest.
        // The view splits them into the side list, the card row and the headline row, in that order.
        $topSize = self::TOP_SIDE + self::TOP_CARDS + self::TOP_HEADLINES;
        $side = $this->take($this->spread(self::TOP_SIDE - min(self::TOP_SIDE, $pinned->count()), $lead, $pinned));
        $briefing = $pinned->concat($side)->concat($this->take($this->articles()->whereNotIn('id', $this->shown)
            ->limit(max(0, $topSize - $pinned->count() - $side->count()))->get()));
        $trending = $this->trending();

        $sections = [];
        $editorial = [];
        $queue = EditorialSections::open();
        $categories = [];
        foreach (self::configuredSections() as $slug) {
            $category = Category::query()->with('children')->where('slug', $slug)->whereNull('parent_id')->first();
            if ($category) {
                $categories[] = $category;
            }
        }
        foreach ($categories as $i => $category) {
            $items = $this->take($this->sectionStories($category)->whereNotIn('id', $this->shown)->limit(self::SECTION_SIZE)->get());
            if ($items->isNotEmpty()) {
                $sections[] = ['category' => $category, 'articles' => $items];
                // Rule 6: after every second section block, the next open editorial section that still has stories.
                if (count($sections) % self::EDITORIAL_EVERY === 0) {
                    $this->nextEditorial($queue, $editorial, count($sections) - 1, array_slice($categories, $i + 1));
                }
            }
        }
        // Open editorial sections not placed yet follow the last section block.
        while ($queue !== []) {
            $this->nextEditorial($queue, $editorial, null, []);
        }

        // Without real readership the numbered list is "Latest": the newest stories not already on the page (it
        // used to repeat the top block's headlines), so on a small site it may be short or absent.
        $latest = $trending->isEmpty() ? $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(self::RANKED_SIZE)->get()) : collect();

        $more = $this->take($this->articles()->whereNotIn('id', $this->shown)->limit(6)->get());

        // Podcast episodes get their own strip instead of crowding the news blocks above.
        $podcasts = Podcast::episodes()->limit(self::PODCAST_STRIP_SIZE)->get();

        // The rooms (App\Support\Rooms) are shelves of their own: a video story may also stand in the news above, but
        // never the cover story again.
        $videos = Rooms::videos()->when($lead, fn (Builder $q) => $q->whereKeyNot($lead->id))->limit(self::VIDEO_BAND_SIZE)->get();
        $products = Rooms::shopEnabled() ? Product::query()->onSale()->with('media')->limit(self::SHOP_SHELF_SIZE)->get() : collect();

        return compact('live', 'lead', 'homeDesk', 'briefing', 'trending', 'latest', 'sections', 'editorial', 'more', 'podcasts', 'videos', 'products');
    }

    /**
     * Rule 6: takes open editorial sections off the queue until one has at least EDITORIAL_MIN stories not shown above,
     * and adds its block (up to EDITORIAL_SIZE stories), shown after section block $after (null: after the last one).
     *
     * The block never takes the last stories of a section block further down ($later, review of PR 89, finding 2): a
     * later section with no more than EDITORIAL_SIZE stories left keeps its newest one, so it still gets its block.
     *
     * @param  list<string>  $queue
     * @param  list<array{slug: string, title: string, url: string, articles: Collection<int, Article>, after: ?int}>  $editorial
     * @param  list<Category>  $later
     */
    private function nextEditorial(array &$queue, array &$editorial, ?int $after, array $later): void
    {
        if ($queue === []) {
            return;
        }
        $kept = [];
        foreach ($later as $category) {
            $left = $this->sectionStories($category)->whereNotIn('id', $this->shown)->limit(self::EDITORIAL_SIZE + 1)->pluck('id');
            if ($left->isNotEmpty() && $left->count() <= self::EDITORIAL_SIZE) {
                $kept[] = (int) $left->first();
            }
        }
        while ($queue !== []) {
            $slug = array_shift($queue);
            $items = EditorialSections::stories($slug)->with(['category.parent', 'author', 'leadMedia'])
                ->whereNotIn('articles.id', array_merge($this->shown, $kept))->orderByDesc('publish_at')->orderByDesc('id')
                ->limit(self::EDITORIAL_SIZE)->get();
            if ($items->count() >= self::EDITORIAL_MIN) {
                $editorial[] = ['slug' => $slug, 'title' => (string) EditorialSections::get($slug)['title'], 'url' => EditorialSections::url($slug),
                    'articles' => $this->take($items), 'after' => $after];

                return;
            }
        }
    }

    /**
     * Rule 2: the newest story of the query whose lead photo readers can see (Media::isPublic, so not the section card),
     * or null. Looks at the newest LEAD_PHOTO_POOL stories with an approved photo.
     *
     * Only reporting is lifted this way: a sponsored (paid) post or an opinion piece usually has a photo while news often
     * does not, so letting them through would put paid or opinion content in the lead over newer news (review of
     * feature/google-ready, finding 1). They can still lead as before, by being chosen, featured or simply the newest.
     *
     * @param  Builder<Article>  $query
     */
    private function newestWithPhoto(Builder $query): ?Article
    {
        return $query->whereNotIn('kind', self::NOT_LIFTED_FOR_PHOTO)->whereHas('leadMedia', fn (Builder $m) => $m->where('status', Media::APPROVED)->whereNotNull('variants'))
            ->limit(self::LEAD_PHOTO_POOL)->get()->first(fn (Article $a) => $a->leadMedia?->isPublic() === true);
    }

    /**
     * The stories a section block may show, newest first (not yet limited to stories not shown above).
     *
     * @return Builder<Article>
     */
    private function sectionStories(Category $category): Builder
    {
        $ids = $category->children->pluck('id')->push($category->id)->all();
        $query = $this->articles();
        if (IgboSection::covers($category)) {
            // Igbo News also carries stories from other sections that have its topics (as on its own page).
            IgboSection::scope($query, $category, $ids);
        } else {
            $query->where(fn (Builder $q) => $category->slug === 'opinion'
                ? $q->whereIn('category_id', $ids)->orWhere('kind', ArticleKind::Opinion->value)
                : $q->whereIn('category_id', $ids));
        }

        return $query;
    }

    /**
     * Stories about Nigeria or the South-East (rule 3): filed in the Igbo section or its sub-sections or in a section
     * called Nigeria, or carrying the Nigeria country topic or one of the Igbo section's topics (South-East, Igbo
     * diaspora ...). The same topics put these stories on the Nigeria and Igbo pages.
     *
     * @param  Builder<Article>  $query
     * @return Builder<Article>
     */
    public static function homeDesk(Builder $query): Builder
    {
        $sections = Category::query()->whereIn('slug', [IgboSection::slug(), 'nigeria'])->pluck('id')->all();
        $sections = array_merge($sections, Category::query()->whereIn('parent_id', $sections === [] ? [0] : $sections)->pluck('id')->all());
        $topics = Coverage::countryTagIds('nigeria');

        return $query->where(fn (Builder $q) => $q->whereIn('category_id', $sections === [] ? [0] : $sections)
            ->orWhereHas('tags', fn (Builder $t) => $t->whereIn('tags.id', $topics === [] ? [0] : $topics)->orWhereIn('tags.slug', IgboSection::slugs())));
    }

    /**
     * Stories an editor chose, in the editor's order; a choice that is no longer public (or already shown), or no longer
     * fresh (rule 5), is skipped.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Article>
     */
    private function chosen(array $ids, ?CarbonInterface $chosenAt): Collection
    {
        return $ids === [] ? collect() : $this->articles()->whereKey($ids)->whereNotIn('id', $this->shown)->get()
            ->filter(fn (Article $a) => self::isFresh($a->publish_at, $chosenAt))
            ->sortBy(fn (Article $a) => array_search($a->id, $ids, true))->values();
    }

    /** How many hours an editor's choice holds (rule 5): HOME_LEAD_MAX_HOURS, at least one. */
    public static function choiceHours(): int
    {
        return max(1, (int) config('site.home_lead_max_hours', 24));
    }

    /**
     * When a choice stops being honoured (rule 5): choiceHours() after the later of the story's publication and the
     * moment it was chosen. Null when neither time is known.
     */
    public static function choiceUntil(?CarbonInterface $publishAt, ?CarbonInterface $chosenAt): ?CarbonInterface
    {
        $from = $publishAt && $chosenAt ? ($publishAt->greaterThan($chosenAt) ? $publishAt : $chosenAt) : ($publishAt ?? $chosenAt);

        return $from?->copy()->addHours(self::choiceHours());
    }

    public static function isFresh(?CarbonInterface $publishAt, ?CarbonInterface $chosenAt): bool
    {
        $until = self::choiceUntil($publishAt, $chosenAt);

        return $until !== null && $until->isFuture();
    }

    /**
     * Until when a featured story may lead (rule 5): measured from its publication or from when a person last chose it
     * (featured_at), the later. Not updated_at: automatic writes (AI corrections and re-saves, scheduled publication)
     * move that too, and would quietly bring a stale lead back.
     */
    public static function featuredUntil(Article $article): ?CarbonInterface
    {
        return self::choiceUntil($article->publish_at, $article->featured_at);
    }

    /**
     * When the editors last saved the lead, the pinned top stories and the "Nigeria & South East" picks (the Front page
     * screen renews all three on every save).
     *
     * @return array{lead: ?CarbonInterface, top: ?CarbonInterface, desk: ?CarbonInterface}
     */
    public static function chosenAt(): array
    {
        $times = Setting::query()->whereIn('key', ['home.lead_id', 'home.top_ids', 'home.desk_ids'])->pluck('updated_at', 'key');
        $at = fn (string $key): ?CarbonInterface => ($time = $times->get($key)) instanceof CarbonInterface ? $time : null;

        return ['lead' => $at('home.lead_id'), 'top' => $at('home.top_ids'), 'desk' => $at('home.desk_ids')];
    }

    /** A time for the newsroom screens, in the site's display time zone ("16 Dec, 09:15 WAT"). */
    public static function displayTime(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone((string) config('site.display_timezone'))->format('j M, H:i').' '.config('site.display_timezone_label');
    }

    /**
     * Up to $count of the newest stories, no two from the same top-level section and none from the lead's or a pinned
     * story's section (rule 4); when the pool has too few sections, the newest of the rest fill the gap.
     *
     * @param  Collection<int, Article>  $pinned
     * @return Collection<int, Article>
     */
    private function spread(int $count, ?Article $lead, Collection $pinned): Collection
    {
        if ($count <= 0) {
            return collect();
        }
        $desk = fn (Article $a): int => (int) ($a->category->parent_id ?? $a->category_id);
        $used = $pinned->map($desk)->push($lead ? $desk($lead) : 0)->all();
        $pool = $this->articles()->whereNotIn('id', $this->shown)->limit(self::SIDE_POOL)->get();
        $picked = collect();
        foreach ($pool as $story) {
            if ($picked->count() < $count && ! in_array($desk($story), $used, true)) {
                $picked->push($story);
                $used[] = $desk($story);
            }
        }
        foreach ($pool as $story) {
            if ($picked->count() < $count && ! $picked->contains('id', $story->id)) {
                $picked->push($story);
            }
        }

        // Shown newest first, as before.
        return $picked->sortByDesc(fn (Article $a) => [$a->publish_at?->getTimestamp(), $a->id])->values();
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
     * @return array{lead_id: ?int, top_ids: list<int>, desk_ids: list<int>, hidden_sections: list<string>}
     */
    public static function curation(): array
    {
        $lead = Setting::get('home.lead_id');
        $top = Setting::get('home.top_ids', []);
        $desk = Setting::get('home.desk_ids', []);
        $hidden = Setting::get('home.hidden_sections', []);

        return [
            'lead_id' => is_numeric($lead) ? (int) $lead : null,
            'top_ids' => is_array($top) ? array_values(array_map('intval', $top)) : [],
            'desk_ids' => is_array($desk) ? array_values(array_map('intval', $desk)) : [],
            'hidden_sections' => is_array($hidden) ? array_values(array_filter($hidden, 'is_string')) : [],
        ];
    }

    /**
     * Most read in the last week, up to ten (self::mostRead).
     *
     * @return Collection<int, Article>
     */
    private function trending(): Collection
    {
        return self::mostRead(['category.parent', 'author'])->take(self::RANKED_SIZE)->values();
    }

    /**
     * The public stories most read in the last week, from the aggregate counter (human views only: bot views are
     * subtracted), most readers first; none unless at least three articles have real readers. Never a retracted story:
     * a bare headline cannot say that it was retracted. Also the list under a story (MostReadList).
     *
     * @param  list<string>  $with
     * @param  list<string>  $columns
     * @return Collection<int, Article>
     */
    public static function mostRead(array $with = [], array $columns = ['*']): Collection
    {
        $counts = DB::table('article_views')
            ->where('day', '>=', now()->subDays(self::TRENDING_DAYS)->toDateString())
            ->groupBy('article_id')
            ->selectRaw('article_id, SUM(views - bot_views) as readers')
            ->havingRaw('SUM(views - bot_views) > 0')
            ->orderByDesc('readers')
            ->limit(self::MOST_READ_POOL)
            ->pluck('readers', 'article_id');
        if ($counts->count() < 3) {
            return collect();
        }

        $articles = Article::query()->visible()->whereKey($counts->keys())
            ->whereDoesntHave('corrections', fn (Builder $q) => $q->where('type', 'retraction'))
            ->with($with)->get($columns)->keyBy('id');

        return $counts->keys()->map(fn ($id) => $articles->get($id))->filter()->values();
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
