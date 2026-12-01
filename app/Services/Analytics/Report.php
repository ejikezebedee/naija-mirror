<?php

namespace App\Services\Analytics;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read side of first-party reader analytics: totals, trends, top stories and topics, sources, devices,
 * countries, clicks and shares for a date range, compared with the period just before it.
 * Optionally narrowed to one story.
 */
class Report
{
    public function __construct(private readonly Carbon $from, private readonly Carbon $to, private readonly ?int $articleId = null) {}

    /** The equally long period immediately before this one. */
    private function previous(): array
    {
        $days = $this->from->diffInDays($this->to) + 1;

        return [$this->from->copy()->subDays($days)->toDateString(), $this->from->copy()->subDay()->toDateString()];
    }

    private function range(): array
    {
        return [$this->from->toDateString(), $this->to->toDateString()];
    }

    /** @return array{views: int, visitors: int, completions: int, bots: int} */
    public function totals(?array $range = null): array
    {
        $range ??= $this->range();
        if ($this->articleId) {
            $row = DB::table('analytics_pages_daily')->where('article_id', $this->articleId)->whereBetween('day', $range)
                ->selectRaw('COALESCE(SUM(views),0) AS views, COALESCE(SUM(visitors),0) AS visitors, COALESCE(SUM(completions),0) AS completions')->first();

            return ['views' => (int) $row->views, 'visitors' => (int) $row->visitors, 'completions' => (int) $row->completions, 'bots' => 0];
        }
        $row = DB::table('analytics_site_daily')->whereBetween('day', $range)
            ->selectRaw('COALESCE(SUM(views),0) AS views, COALESCE(SUM(visitors),0) AS visitors, COALESCE(SUM(completions),0) AS completions, COALESCE(SUM(bot_views),0) AS bots')->first();

        return ['views' => (int) $row->views, 'visitors' => (int) $row->visitors, 'completions' => (int) $row->completions, 'bots' => (int) $row->bots];
    }

    public function previousTotals(): array
    {
        return $this->totals($this->previous());
    }

    /** One entry per day in the range (days without data are zero). @return list<array{day: string, views: int, visitors: int}> */
    public function daily(): array
    {
        $query = $this->articleId
            ? DB::table('analytics_pages_daily')->where('article_id', $this->articleId)->selectRaw('day, SUM(views) AS views, SUM(visitors) AS visitors')->groupBy('day')
            : DB::table('analytics_site_daily')->select('day', 'views', 'visitors');
        $rows = $query->whereBetween('day', $this->range())->get()->keyBy(fn ($r) => substr((string) $r->day, 0, 10));

        $days = [];
        for ($d = $this->from->copy(); $d->lte($this->to); $d->addDay()) {
            $r = $rows->get($d->toDateString());
            $days[] = ['day' => $d->toDateString(), 'views' => (int) ($r->views ?? 0), 'visitors' => (int) ($r->visitors ?? 0)];
        }

        return $days;
    }

    /** Stories ranked by views, with readers, read-through and the change against the previous period. */
    public function stories(int $limit = 20): Collection
    {
        $current = $this->storyTotals($this->range());
        $before = $this->storyTotals($this->previous())->keyBy('article_id');
        $shares = DB::table('analytics_events_daily')->where('kind', 'share')->whereBetween('day', $this->range())
            ->groupBy('article_id')->selectRaw('article_id, SUM(hits) AS hits')->pluck('hits', 'article_id');

        return $current->take($limit)->map(function ($row) use ($before, $shares) {
            $row->previous_views = (int) ($before[$row->article_id]->views ?? 0);
            $row->shares = (int) ($shares[$row->article_id] ?? 0);

            return $row;
        });
    }

    private function storyTotals(array $range): Collection
    {
        return DB::table('analytics_pages_daily')
            ->join('articles', 'articles.id', '=', 'analytics_pages_daily.article_id')
            ->leftJoin('categories', 'categories.id', '=', 'articles.category_id')
            ->whereBetween('analytics_pages_daily.day', $range)
            ->groupBy('analytics_pages_daily.article_id', 'articles.title', 'articles.slug', 'articles.kind', 'categories.name')
            ->selectRaw('analytics_pages_daily.article_id, articles.title, articles.slug, articles.kind, categories.name AS category,
                SUM(analytics_pages_daily.views) AS views, SUM(analytics_pages_daily.visitors) AS visitors, SUM(analytics_pages_daily.completions) AS completions')
            ->orderByDesc('views')->limit(200)->get();
    }

    /** Sections (categories), topics (tags) or authors ranked by story views, with the change against the previous period. */
    public function groups(string $by, int $limit = 12): Collection
    {
        $current = $this->groupTotals($by, $this->range());
        $before = $this->groupTotals($by, $this->previous())->keyBy('name');

        return $current->take($limit)->map(function ($row) use ($before) {
            $row->previous_views = (int) ($before[$row->name]->views ?? 0);

            return $row;
        });
    }

    private function groupTotals(string $by, array $range): Collection
    {
        $query = DB::table('analytics_pages_daily')->join('articles', 'articles.id', '=', 'analytics_pages_daily.article_id')
            ->whereBetween('analytics_pages_daily.day', $range);
        $name = match ($by) {
            'section' => (function () use ($query) {
                // Sub-sections count towards their parent section, which is how readers see the site.
                $query->join('categories', 'categories.id', '=', 'articles.category_id')
                    ->leftJoin('categories AS parents', 'parents.id', '=', 'categories.parent_id');

                return 'COALESCE(parents.name, categories.name)';
            })(),
            'tag' => (function () use ($query) {
                $query->join('article_tag', 'article_tag.article_id', '=', 'articles.id')->join('tags', 'tags.id', '=', 'article_tag.tag_id');

                return 'tags.name';
            })(),
            default => (function () use ($query) {
                $query->join('users', 'users.id', '=', 'articles.user_id');

                return 'users.name';
            })(),
        };

        return $query->groupByRaw($name)
            ->selectRaw($name.' AS name, COUNT(DISTINCT articles.id) AS stories, SUM(analytics_pages_daily.views) AS views, SUM(analytics_pages_daily.visitors) AS visitors, SUM(analytics_pages_daily.completions) AS completions')
            ->orderByDesc('views')->limit(100)->get();
    }

    /** Breakdown for one kind: source | device | browser | os | country. */
    public function dimension(string $kind, int $limit = 12): Collection
    {
        return DB::table('analytics_dimensions_daily')->where('kind', $kind)->where('article_id', $this->articleId ?? 0)
            ->whereBetween('day', $this->range())->groupBy('value')
            ->selectRaw('value, SUM(hits) AS hits')->orderByDesc('hits')->limit($limit)->get();
    }

    /** Clicks grouped by the part of the page they were in. */
    public function clickAreas(int $limit = 15): Collection
    {
        return DB::table('analytics_events_daily')->where('kind', 'link')->whereBetween('day', $this->range())
            ->groupBy('label')->selectRaw('label, SUM(hits) AS hits')->orderByDesc('hits')->limit($limit)->get();
    }

    /** Most clicked links inside the site (with the story title where the link is a story). */
    public function clickedLinks(int $limit = 15): Collection
    {
        $rows = DB::table('analytics_events_daily')->where('kind', 'link')->whereBetween('day', $this->range())
            ->groupBy('target')->selectRaw('target, SUM(hits) AS hits')->orderByDesc('hits')->limit($limit)->get();
        $slugs = $rows->map(fn ($r) => str_starts_with($r->target, '/news/') ? substr($r->target, 6) : null)->filter()->values();
        $titles = $slugs->isEmpty() ? collect() : DB::table('articles')->whereIn('slug', $slugs)->pluck('title', 'slug');

        return $rows->map(function ($r) use ($titles) {
            $r->title = str_starts_with($r->target, '/news/') ? ($titles[substr($r->target, 6)] ?? null) : null;

            return $r;
        });
    }

    /** Events of one kind (share | outbound | play | signup) grouped by label or target. */
    public function events(string $kind, string $groupBy = 'label', int $limit = 12): Collection
    {
        return DB::table('analytics_events_daily')->where('kind', $kind)->whereBetween('day', $this->range())
            ->when($this->articleId, fn ($q) => $q->where('article_id', $this->articleId))
            ->groupBy($groupBy)->selectRaw($groupBy.' AS name, SUM(hits) AS hits')->orderByDesc('hits')->limit($limit)->get();
    }

    /** Podcast plays per episode. */
    public function plays(int $limit = 10): Collection
    {
        return DB::table('analytics_events_daily')->join('articles', 'articles.id', '=', 'analytics_events_daily.article_id')
            ->where('analytics_events_daily.kind', 'play')->whereBetween('analytics_events_daily.day', $this->range())
            ->groupBy('analytics_events_daily.article_id', 'articles.title')
            ->selectRaw('analytics_events_daily.article_id, articles.title, SUM(analytics_events_daily.hits) AS hits')
            ->orderByDesc('hits')->limit($limit)->get();
    }

    /** Readers seen in the last five minutes, and the pages read in the last 30 minutes. */
    public static function live(): array
    {
        $now = DB::table('analytics_live')->where('seen_at', '>=', now()->subMinutes(5))->count();
        $pages = DB::table('analytics_live')->leftJoin('articles', 'articles.id', '=', 'analytics_live.article_id')
            ->where('analytics_live.seen_at', '>=', now()->subMinutes(30))
            ->groupBy('analytics_live.path', 'articles.title')
            ->selectRaw('analytics_live.path, articles.title, COUNT(*) AS readers')->orderByDesc('readers')->limit(10)->get();

        return ['now' => $now, 'pages' => $pages];
    }

    /** "+12%" / "-5%" / "new" against the previous period, for display. @return array{text: string, up: bool}|null */
    public static function change(int $now, int $before): ?array
    {
        if ($now === 0 && $before === 0) {
            return null;
        }
        if ($before === 0) {
            return ['text' => 'new', 'up' => true];
        }
        $pct = (int) round(100 * ($now - $before) / $before);

        return ['text' => ($pct > 0 ? '+' : '').$pct.'%', 'up' => $pct >= 0];
    }

    /** Pages that are not stories (home, sections, podcast …) ranked by views. */
    public function otherPages(int $limit = 12): Collection
    {
        return DB::table('analytics_pages_daily')->whereNull('article_id')->whereBetween('day', $this->range())
            ->groupBy('path')->selectRaw('path, SUM(views) AS views, SUM(visitors) AS visitors')
            ->orderByDesc('views')->limit($limit)->get();
    }
}
