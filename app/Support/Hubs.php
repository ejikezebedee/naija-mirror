<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Category;
use App\Models\Country;
use App\Models\Election;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Durable coverage hubs (config/hubs.php; audit brief of 2026-12-13, item 11). A hub's story list is drawn from
 * published stories by rule (section, topic, kind, and for the accountability hub the stories linked to its verified
 * tracker records), so it stays current without hand-picking. Only stories in Article::visible() are ever listed.
 */
final class Hubs
{
    /** A hub with fewer stories than this and no verified records is kept out of search indexes and the sitemap. */
    public const THIN_UNDER = 3;

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return (array) config('hubs', []);
    }

    /** @return array<string, mixed>|null */
    public static function get(string $slug): ?array
    {
        $hub = self::all()[$slug] ?? null;

        return is_array($hub) ? $hub : null;
    }

    public static function url(string $slug): string
    {
        return route('hub', $slug);
    }

    /**
     * The hub's visible stories, newest first (no eager loading or ordering beyond publish time; callers add those).
     */
    public static function stories(string $slug): Builder
    {
        $hub = self::get($slug) ?? [];
        $query = TransferMirror::hideWhenOff(Article::query()->visible());
        $rules = array_values(array_filter((array) ($hub['rules'] ?? []), fn ($rule) => is_array($rule) && $rule !== []));
        $trackers = (array) ($hub['trackers'] ?? []);

        if ($rules === [] && $trackers === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $any) use ($rules, $trackers) {
            self::orRules($any, $rules);
            if ($trackers !== []) {
                $any->orWhereIn('articles.id', fn (QueryBuilder $s) => self::trackerLinks($s, $trackers));
            }
        });
    }

    /**
     * Adds the rules as OR conditions (inside one rule every condition must hold): sections (category slugs), topics
     * (tag slugs), kinds (ArticleKind values). Shared with the editorial sections (App\Support\EditorialSections).
     *
     * @param  list<array<string, mixed>>  $rules
     */
    public static function orRules(Builder $any, array $rules): Builder
    {
        foreach ($rules as $rule) {
            $any->orWhere(function (Builder $q) use ($rule) {
                if (isset($rule['sections'])) {
                    $q->whereIn('articles.category_id', self::ids(Category::query(), (array) $rule['sections']));
                }
                if (isset($rule['topics'])) {
                    $tagIds = self::ids(Tag::query(), (array) $rule['topics']);
                    $q->whereIn('articles.id', fn (QueryBuilder $s) => $s->select('article_id')->from('article_tag')->whereIn('tag_id', $tagIds));
                }
                if (isset($rule['kinds'])) {
                    $q->whereIn('articles.kind', (array) $rule['kinds']);
                }
            });
        }

        return $any;
    }

    /**
     * Whether a story with this section, these topics and this kind matches one rule (the same test as orRules, in memory).
     *
     * @param  array<string, mixed>  $rule
     * @param  list<string>  $topics
     */
    public static function ruleMatches(array $rule, string $section, array $topics, string $kind): bool
    {
        return $rule !== []
            && (! isset($rule['sections']) || in_array($section, (array) $rule['sections'], true))
            && (! isset($rule['topics']) || array_intersect($topics, (array) $rule['topics']) !== [])
            && (! isset($rule['kinds']) || in_array($kind, (array) $rule['kinds'], true));
    }

    /**
     * Verified tracker projects of the hub's states, for the tracker table (projects only: promises have their own
     * tracker page, linked from the hub).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, PublicProject>
     */
    public static function trackerProjects(string $slug, int $limit = 50): \Illuminate\Database\Eloquent\Collection
    {
        $states = (array) (self::get($slug)['trackers'] ?? []);
        if ($states === []) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return PublicProject::query()->live()->whereIn('state', $states)->with(['latestUpdate', 'figure'])
            ->orderBy('state')->orderBy('title')->limit($limit)->get();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, PublicCommitment> */
    public static function trackerPromises(string $slug, int $limit = 20): \Illuminate\Database\Eloquent\Collection
    {
        $states = (array) (self::get($slug)['trackers'] ?? []);
        if ($states === []) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return PublicCommitment::query()->live()->whereIn('state', $states)->with('figure')->orderByDesc('made_on')->limit($limit)->get();
    }

    /**
     * Verified election records for Nigeria from the political database, newest first, for hubs with 'elections'.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Election>
     */
    public static function elections(string $slug, int $limit = 10): \Illuminate\Database\Eloquent\Collection
    {
        $nigeria = (self::get($slug)['elections'] ?? false) ? Country::query()->where('iso_code', 'NG')->value('id') : null;

        return $nigeria ? Election::query()->live()->where('country_id', $nigeria)->orderByDesc('election_date')->limit($limit)->get()
            : new \Illuminate\Database\Eloquent\Collection;
    }

    /** Verified records the hub shows: tracker projects and promises of its states, and its election records. */
    public static function recordCount(string $slug): int
    {
        return self::trackerProjects($slug)->count() + self::trackerPromises($slug)->count() + self::elections($slug)->count();
    }

    /**
     * The one rule for whether a hub may be indexed, shared by its page (robots) and the sitemap: at least THIN_UNDER
     * published stories, or at least one verified record. Callers that already counted may pass the counts.
     */
    public static function indexable(string $slug, ?int $stories = null, ?int $records = null): bool
    {
        if (self::get($slug) === null) {
            return false;
        }
        $records ??= self::recordCount($slug);

        return $records > 0 || ($stories ?? self::stories($slug)->count()) >= self::THIN_UNDER;
    }

    /**
     * The hubs this story belongs to, for the "part of" link on the story page (the same rules as the hub's list).
     * Uses the story's already loaded section, topics and kind; one query only when a hub has trackers.
     *
     * @return list<array{slug: string, title: string, url: string, desk: string}>
     */
    public static function forArticle(Article $article): array
    {
        if (! $article->isVisible()) {
            return [];
        }
        $section = $article->category->slug;
        $topics = $article->relationLoaded('tags') ? $article->tags->pluck('slug')->all() : $article->tags()->pluck('slug')->all();
        $kind = $article->kind->value;

        $found = [];
        foreach (self::all() as $slug => $hub) {
            $match = false;
            foreach ((array) ($hub['rules'] ?? []) as $rule) {
                if (is_array($rule) && self::ruleMatches($rule, $section, $topics, $kind)) {
                    $match = true;
                    break;
                }
            }
            $trackers = (array) ($hub['trackers'] ?? []);
            if (! $match && $trackers !== []) {
                $match = DB::table('article_politics')->where('article_id', $article->id)
                    ->whereIn('id', fn (QueryBuilder $s) => self::trackerLinks($s, $trackers, 'id'))->exists();
            }
            if ($match) {
                $found[] = ['slug' => (string) $slug, 'title' => (string) $hub['title'], 'url' => self::url((string) $slug), 'desk' => (string) $hub['desk']];
            }
        }

        return $found;
    }

    /**
     * Hubs to point to from a section page: those whose rules name the section, or whose parent is the section.
     *
     * @return list<array{slug: string, title: string, url: string}>
     */
    public static function forCategory(?Category $category): array
    {
        if ($category === null) {
            return [];
        }
        $found = [];
        foreach (self::all() as $slug => $hub) {
            $named = ($hub['parent']['section'] ?? null) === $category->slug;
            foreach ((array) ($hub['rules'] ?? []) as $rule) {
                $named = $named || (is_array($rule) && in_array($category->slug, (array) ($rule['sections'] ?? []), true));
            }
            if ($named) {
                $found[] = ['slug' => (string) $slug, 'title' => (string) $hub['title'], 'url' => self::url((string) $slug)];
            }
        }

        return $found;
    }

    /**
     * A link list entry from config ("section" => category slug, or "route" [+ "params"]); null when the section
     * does not exist, so a missing section never becomes a broken link, and null for a politics sub-section with no
     * visible story yet (App\Support\PoliticsTopics), so a hub never links to an empty, noindex page.
     *
     * @param  array<string, mixed>  $link
     * @return array{label: string, url: string}|null
     */
    public static function link(array $link): ?array
    {
        if (isset($link['section'])) {
            $category = PoliticsTopics::withFlag(Category::query()->with('parent'))->where('slug', $link['section'])->first();

            return $category && PoliticsTopics::linkable($category) ? ['label' => (string) $link['label'], 'url' => $category->url()] : null;
        }
        if (isset($link['route'])) {
            if (str_starts_with((string) $link['route'], 'politics.topic')) {
                $topic = ((array) ($link['params'] ?? []))[0] ?? null;
                $category = PoliticsTopics::withFlag(Category::query()->with('parent'))->where('slug', $topic)
                    ->whereHas('parent', fn ($q) => $q->where('slug', 'politics'))->first();
                if ($category === null || ! PoliticsTopics::linkable($category)) {
                    return null;
                }
            }

            return ['label' => (string) $link['label'], 'url' => route((string) $link['route'], (array) ($link['params'] ?? []))];
        }

        return null;
    }

    /**
     * Article ids (or article_politics row ids) linked to verified tracker records of these states.
     *
     * @param  list<string>  $states
     */
    private static function trackerLinks(QueryBuilder $query, array $states, string $column = 'article_id'): QueryBuilder
    {
        return $query->select($column)->from('article_politics')->where(function (QueryBuilder $q) use ($states) {
            foreach ([PublicProject::class, PublicCommitment::class] as $model) {
                $q->orWhere(fn (QueryBuilder $w) => $w->where('politicable_type', (new $model)->getMorphClass())
                    ->whereIn('politicable_id', $model::query()->live()->whereIn('state', $states)->select('id')));
            }
        });
    }

    /**
     * Ids of the rows with these slugs (as a sub-select). An unknown slug matches nothing.
     *
     * @param  list<string>  $slugs
     */
    private static function ids(Builder $query, array $slugs): Builder
    {
        return $query->whereIn('slug', $slugs === [] ? [''] : $slugs)->select('id');
    }
}
