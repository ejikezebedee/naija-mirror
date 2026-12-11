<?php

namespace App\Services\Newsroom;

use App\Models\Category;

/**
 * Where the automated desk may file (config newsroom_api.sections; global coverage, owner's request of 2026-12-11):
 *  - `allowed`: the sections it may use, and their sub-sections;
 *  - `owner_switched`: sections the owner must switch on first (Autonomist Movements stays closed until the owner has
 *    read docs/newsroom/COVERAGE-DECISIONS.md and set NEWSROOM_MOVEMENTS_DESK=true);
 *  - `all_claims_corroborated`: sections where every claim, not only consequential ones, needs two independent
 *    websites (gate G3), so a movement's own statement is never published on its word alone;
 *  - `no_opinion`: sections where the desk writes no editorials.
 * Gate G7 refuses a package filed against these rules; GET /status lists them so the PC can plan.
 */
final class DeskSections
{
    /** The top-level section of a section slug (itself, or its parent), or null when the section does not exist. */
    public static function root(string $slug): ?string
    {
        $category = Category::query()->where('slug', $slug)->first(['id', 'slug', 'parent_id']);
        if ($category === null) {
            return null;
        }

        return $category->parent_id ? (string) Category::query()->whereKey($category->parent_id)->value('slug') : $category->slug;
    }

    /** @return list<string> the sections (and their sub-sections) the desk may file into */
    public static function allowed(): array
    {
        return array_values((array) config('newsroom_api.sections.allowed', []));
    }

    /** @return list<string> sections the owner has not switched on */
    public static function closed(): array
    {
        return array_keys(array_filter((array) config('newsroom_api.sections.owner_switched', []), fn ($on) => ! $on));
    }

    /**
     * G7 reasons for a package whose section exists: outside the allowed sections, in a section the owner has not
     * switched on, or an opinion piece in a section without editorials.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    public static function problems(array $p): array
    {
        $slug = (string) ($p['section'] ?? '');
        $root = self::root($slug);
        if ($root === null) {
            return [];
        }
        $reasons = [];
        $names = array_unique([$slug, $root]);
        if (array_intersect($names, self::allowed()) === []) {
            $reasons[] = 'the automated desk may not file in section "'.$slug.'"; allowed: '.implode(', ', self::allowed()).' (and their sub-sections)';
        }
        if (array_intersect($names, self::closed()) !== []) {
            $reasons[] = 'section "'.$slug.'" is closed to the automated desk until the owner switches it on (see docs/newsroom/COVERAGE-DECISIONS.md)';
        }
        if (($p['kind'] ?? null) === 'opinion' && array_intersect($names, (array) config('newsroom_api.sections.no_opinion', [])) !== []) {
            $reasons[] = 'the automated desk writes no editorials in section "'.$slug.'": use news, analysis or explainer';
        }

        return $reasons;
    }

    /**
     * Whether every claim of this package needs two independent websites (G3), not only the consequential ones.
     *
     * @param  array<string, mixed>  $p
     */
    public static function allClaimsCorroborated(array $p): bool
    {
        $slug = (string) ($p['section'] ?? '');
        $root = self::root($slug);

        return $root !== null && array_intersect(array_unique([$slug, $root]), (array) config('newsroom_api.sections.all_claims_corroborated', [])) !== [];
    }

    /** @return array{allowed: list<string>, closed: list<string>, all_claims_corroborated: list<string>, no_opinion: list<string>, max_countries: int} for GET /status */
    public static function status(): array
    {
        return [
            'allowed' => self::allowed(),
            'closed' => self::closed(),
            'all_claims_corroborated' => array_values((array) config('newsroom_api.sections.all_claims_corroborated', [])),
            'no_opinion' => array_values((array) config('newsroom_api.sections.no_opinion', [])),
            'max_countries' => (int) config('newsroom_api.max_countries'),
        ];
    }
}
