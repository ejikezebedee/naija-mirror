<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Nigeria's 36 states and the FCT as pages built on the existing topics (config/nigeria.php). A topic stands for a
 * state when its slug is one of the state's topic slugs and its name says the same thing ("Imo", "Imo State"), so a
 * topic that only shares a slug keeps its own page, as with countries (Coverage::countryOfTag). Countries and Igbo
 * News topics are decided first (Tag::url).
 */
final class NigerianStates
{
    /** Fewer public stories than this: the page is noindex and stays out of the sitemap (as country pages). */
    public const THIN_UNDER = 3;

    /** @return array<string, string> slug => display name, in alphabetical order with the FCT last */
    public static function all(): array
    {
        return array_map(fn (array $state) => (string) $state['name'], (array) config('nigeria.states', []));
    }

    public static function isState(string $slug): bool
    {
        return array_key_exists($slug, (array) config('nigeria.states', []));
    }

    /** "Imo State", "Federal Capital Territory" */
    public static function title(string $slug): string
    {
        $name = (string) config('nigeria.states.'.$slug.'.name');

        return $slug === 'fct' ? $name : $name.' State';
    }

    /** @return list<string> the topic slugs that stand for the state */
    public static function topicSlugs(string $slug): array
    {
        if (! self::isState($slug)) {
            return [];
        }
        $extra = (array) config('nigeria.states.'.$slug.'.topics', []);
        if ($extra !== []) {
            return array_values($extra);
        }

        return Coverage::isCountry($slug) ? [$slug.'-state'] : [$slug.'-state', $slug];
    }

    public static function stateOfTag(Tag $tag): ?string
    {
        $slug = (string) $tag->slug;
        foreach (array_keys(self::all()) as $state) {
            $topics = self::topicSlugs($state);
            if (! in_array($slug, $topics, true)) {
                continue;
            }
            $name = Str::slug((string) $tag->name);
            $names = array_merge($topics, [Str::slug((string) config('nigeria.states.'.$state.'.name')), Str::slug(self::title($state))]);

            return in_array($name, $names, true) ? $state : null;
        }

        return null;
    }

    /** @return list<int> */
    public static function tagIds(string $slug): array
    {
        $topics = self::topicSlugs($slug);
        if ($topics === []) {
            return [];
        }

        return Tag::query()->whereIn('slug', $topics)->get()
            ->filter(fn (Tag $tag) => self::stateOfTag($tag) === $slug)
            ->map(fn (Tag $tag) => (int) $tag->id)->values()->all();
    }

    /** @return array<string, list<int>> state => the ids of the topics that stand for it, for every state, in one query */
    public static function tagIdsByState(): array
    {
        $byState = array_fill_keys(array_keys(self::all()), []);
        $slugs = [];
        foreach (array_keys($byState) as $state) {
            array_push($slugs, ...self::topicSlugs($state));
        }
        foreach (Tag::query()->whereIn('slug', array_values(array_unique($slugs)))->orderBy('id')->get() as $tag) {
            $state = self::stateOfTag($tag);
            if ($state !== null) {
                $byState[$state][] = (int) $tag->id;
            }
        }

        return $byState;
    }

    /**
     * The number of indexable stories (Article::scopeIndexable, the rule the sitemap uses) of one state: what decides
     * whether its page is noindex.
     *
     * @param  list<int>|null  $ids  from tagIds(), when the caller already has them
     */
    public static function indexableCount(string $slug, ?array $ids = null): int
    {
        $ids ??= self::tagIds($slug);

        return $ids === [] ? 0 : TransferMirror::hideWhenOff(Article::query()->indexable())->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids))->count();
    }

    /**
     * How many pages the state page has: its public stories (Article::scopeVisible, as the page lists them) at the
     * listing's page size, and at least one. A page beyond this is a 404 on the state page (ListingPaginator).
     */
    public static function pageCount(string $slug): int
    {
        $ids = self::tagIds($slug);
        $total = $ids === [] ? 0 : TransferMirror::hideWhenOff(Article::query()->visible())->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids))->count();

        return max(1, (int) ceil($total / max(1, (int) config('site.per_page'))));
    }

    /**
     * Indexable stories per state (Article::scopeIndexable): one query for the topics and one grouped query for the counts,
     * however many states there are.
     *
     * @param  array<string, list<int>>|null  $byState  from tagIdsByState(), when the caller already has it
     * @return array<string, int>
     */
    public static function indexableCounts(?array $byState = null): array
    {
        return self::countsByState(TransferMirror::hideWhenOff(Article::query()->indexable()), $byState ?? self::tagIdsByState());
    }

    /**
     * Public stories per state (Article::scopeVisible), as the state pages list them; same two queries.
     *
     * @param  array<string, list<int>>|null  $byState  from tagIdsByState(), when the caller already has it
     * @return array<string, int>
     */
    public static function visibleCounts(?array $byState = null): array
    {
        return self::countsByState(TransferMirror::hideWhenOff(Article::query()->visible()), $byState ?? self::tagIdsByState());
    }

    /**
     * One grouped query over the article_tag pivot joined to the given stories: how many distinct stories each state
     * has. A story tagged with two of a state's topics ("Imo" and "Imo State") counts once.
     *
     * @param  Builder<Article>  $articles
     * @param  array<string, list<int>>  $byState
     * @return array<string, int> every state, in config order; 0 when it has none
     */
    private static function countsByState(Builder $articles, array $byState): array
    {
        $counts = array_fill_keys(array_keys($byState), 0);
        $cases = [];
        $bindings = [];
        $ids = [];
        foreach ($byState as $state => $tagIds) {
            if ($tagIds === []) {
                continue;
            }
            // Tag ids are integers read from the database; the state slug is bound.
            $cases[] = 'WHEN article_tag.tag_id IN ('.implode(',', array_map('intval', $tagIds)).') THEN ?';
            $bindings[] = $state;
            array_push($ids, ...$tagIds);
        }
        if ($cases === []) {
            return $counts;
        }
        $rows = $articles->join('article_tag', 'article_tag.article_id', '=', 'articles.id')
            ->whereIn('article_tag.tag_id', $ids)
            ->selectRaw('CASE '.implode(' ', $cases).' END AS state_slug, COUNT(DISTINCT articles.id) AS stories', $bindings)
            ->groupBy('state_slug')
            ->toBase()->get();
        foreach ($rows as $row) {
            $state = (string) $row->state_slug;
            if (array_key_exists($state, $counts)) {
                $counts[$state] = (int) $row->stories;
            }
        }

        return $counts;
    }
}
