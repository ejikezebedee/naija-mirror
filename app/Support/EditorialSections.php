<?php

namespace App\Support;

use App\Enums\ArticleKind;
use App\Models\Article;
use App\Services\ContentCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Editorial sections (config/editorial_sections.php; register item ENG-07): standing pages at /sections/<slug> whose
 * stories are drawn by rule from the newsroom's published journalism (the rule language of the coverage hubs,
 * App\Support\Hubs). A section is OPEN once it has OPEN_AT published stories; only an open section is indexable and
 * appears on the /sections page, on the front page, on story pages and in the sitemap. One rule, one place: isOpen().
 */
final class EditorialSections
{
    /** Published stories a section needs before it opens (the thin-page threshold of topics and hubs). */
    public const OPEN_AT = Hubs::THIN_UNDER;

    /** Never listed: paid content and podcast episodes are not the newsroom's written journalism. */
    public const EXCLUDED_KINDS = [ArticleKind::Sponsored, ArticleKind::Podcast];

    /** @return array<string, array{title: string, description: string, intro: string, rules: list<array<string, mixed>>}> */
    public static function all(): array
    {
        return (array) config('editorial_sections', []);
    }

    /** @return array{title: string, description: string, intro: string, rules: list<array<string, mixed>>}|null */
    public static function get(string $slug): ?array
    {
        $section = self::all()[$slug] ?? null;

        return is_array($section) ? $section : null;
    }

    public static function url(string $slug): string
    {
        return route('section', $slug);
    }

    /**
     * The section's public stories (Article::visible(), never paid or podcast), unordered and without eager loading:
     * callers add those. An unknown slug, or a section without rules, matches nothing.
     *
     * @return Builder<Article>
     */
    public static function stories(string $slug): Builder
    {
        $rules = array_values(array_filter(self::get($slug)['rules'] ?? [], fn (array $rule) => $rule !== []));
        $query = TransferMirror::hideWhenOff(Article::query()->visible())->whereNotIn('articles.kind', array_map(fn (ArticleKind $k) => $k->value, self::EXCLUDED_KINDS));

        return $rules === [] ? $query->whereRaw('1 = 0') : $query->where(fn (Builder $any) => Hubs::orRules($any, $rules));
    }

    /**
     * Published stories per section, counted once per content version (every publish, edit and unpublish starts a new
     * one), so /sections, the front page and story pages agree with the section's own page.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        return app(ContentCache::class)->remember('editorial-sections:counts:v2', function () {
            // One query for every section: a count sub-query per section, read back by its position.
            $slugs = array_map('strval', array_keys(self::all()));
            if ($slugs === []) {
                return [];
            }
            $query = DB::query();
            foreach ($slugs as $i => $slug) {
                $query->selectSub(self::stories($slug)->toBase()->selectRaw('count(*)'), 'c'.$i);
            }
            $row = (array) $query->first();
            $counts = [];
            foreach ($slugs as $i => $slug) {
                $counts[$slug] = (int) ($row['c'.$i] ?? 0);
            }

            return $counts;
        });
    }

    public static function isOpen(string $slug): bool
    {
        return self::get($slug) !== null && (self::counts()[$slug] ?? 0) >= self::OPEN_AT;
    }

    /** @return list<string> the open sections, in config order */
    public static function open(): array
    {
        return array_values(array_filter(array_map('strval', array_keys(self::all())), fn (string $slug) => self::isOpen($slug)));
    }

    /**
     * The open sections this story belongs to (the same rules as the section's list, tested on the story in memory),
     * for the "part of" line on the story page.
     *
     * @return list<array{slug: string, title: string, url: string}>
     */
    public static function forArticle(Article $article): array
    {
        if (! $article->isVisible() || in_array($article->kind, self::EXCLUDED_KINDS, true)) {
            return [];
        }
        $section = (string) $article->category->slug;
        $topics = $article->relationLoaded('tags') ? $article->tags->pluck('slug')->all() : $article->tags()->pluck('slug')->all();
        $found = [];
        foreach (self::open() as $slug) {
            foreach (self::get($slug)['rules'] ?? [] as $rule) {
                if (Hubs::ruleMatches($rule, $section, $topics, $article->kind->value)) {
                    $found[] = ['slug' => $slug, 'title' => (string) self::get($slug)['title'], 'url' => self::url($slug)];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Every section with its count and whether it is open, for the newsroom's SEO page (counted, never estimated).
     *
     * @return list<array{slug: string, title: string, url: string, stories: int, open: bool}>
     */
    public static function status(): array
    {
        $counts = self::counts();

        return array_map(fn (string $slug) => [
            'slug' => $slug,
            'title' => (string) self::get($slug)['title'],
            'url' => self::url($slug),
            'stories' => $counts[$slug] ?? 0,
            'open' => self::isOpen($slug),
        ], array_map('strval', array_keys(self::all())));
    }
}
