<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Tag;
use Illuminate\Support\Str;

/**
 * The places the site follows (config/coverage.php) and the Autonomist Movements reference list
 * (config/autonomist_movements.php). A place is a country page, /countries/<slug>, listing the stories tagged with a
 * topic of the same slug; the automated desk sets those tags from a package's `countries` field.
 */
final class Coverage
{
    /** The section (category slug) of the Autonomist Movements hub. */
    public const MOVEMENTS_SECTION = 'autonomist-movements';

    /** @return array<string, array{name: string, note?: string}> */
    public static function countries(): array
    {
        return (array) config('coverage.countries', []);
    }

    public static function isCountry(string $slug): bool
    {
        return array_key_exists($slug, self::countries());
    }

    public static function name(string $slug): ?string
    {
        return self::countries()[$slug]['name'] ?? null;
    }

    public static function note(string $slug): ?string
    {
        return self::countries()[$slug]['note'] ?? null;
    }

    /**
     * The first region that lists a place (Egypt is listed in Africa and Asia: Africa comes first).
     *
     * @return array{slug: string, name: string, section: string}|null
     */
    public static function regionOf(string $slug): ?array
    {
        foreach ((array) config('coverage.regions', []) as $region => $data) {
            foreach ($data['groups'] as $places) {
                if (in_array($slug, $places, true)) {
                    return ['slug' => $region, 'name' => $data['name'], 'section' => $data['section']];
                }
            }
        }

        return null;
    }

    /**
     * The places of the regions whose section is this category, grouped as in config/coverage.php, region by region
     * (Europe and Oceania share the World section since 2026-12-14); [] for other sections.
     *
     * @return array<string, list<array{slug: string, name: string, url: string}>>
     */
    public static function placesForCategory(?Category $category): array
    {
        if ($category === null) {
            return [];
        }
        $groups = [];
        foreach ((array) config('coverage.regions', []) as $data) {
            if ($data['section'] !== $category->slug) {
                continue;
            }
            foreach ($data['groups'] as $group => $places) {
                $groups[(string) $group] = array_map(fn (string $slug) => [
                    'slug' => $slug, 'name' => (string) self::name($slug), 'url' => route('country', $slug),
                ], $places);
            }
        }

        return $groups;
    }

    /** @return array<string, array{name: string, movements: list<array{slug: string, name: string, claim: string, description: string}>}> */
    public static function movementGroups(): array
    {
        return (array) config('autonomist_movements.countries', []);
    }

    public static function movementCount(): int
    {
        return array_sum(array_map(fn (array $group) => count($group['movements']), self::movementGroups()));
    }

    /**
     * Whether the movements hub has a per-country story list for this group: a place the site follows, except the
     * groups whose movements concern overseas territories (config autonomist_movements.no_country_list).
     */
    public static function hasMovementFilter(string $countrySlug): bool
    {
        return array_key_exists($countrySlug, self::movementGroups()) && self::isCountry($countrySlug)
            && ! in_array($countrySlug, (array) config('autonomist_movements.no_country_list', []), true);
    }

    /** @return array{title: string, url: string, publisher: string, licence: string, licence_url: string, revision: string, revision_date: string, read_on: string} */
    public static function movementsSource(): array
    {
        return (array) config('autonomist_movements.source');
    }

    /** @return list<string> */
    public static function outsideAfrica(): array
    {
        return array_values((array) config('autonomist_movements.outside_africa', []));
    }

    /** The slug a country topic takes when a different topic already holds the country's own slug (CountryTags). */
    public const CLASH_SUFFIX = '-country';

    /**
     * The place a topic stands for, or null: a topic with a country's slug whose name is that country's name (an
     * unrelated topic that happens to share the slug, such as "Georgia" the US state named differently or "Jordan" a
     * person, stays a topic), or the country topic CountryTags made under "<slug>-country" because of such a clash.
     */
    public static function countryOfTag(Tag $tag): ?string
    {
        $slug = (string) $tag->slug;
        if (self::isCountry($slug)) {
            return Str::slug((string) $tag->name) === Str::slug((string) self::name($slug)) ? $slug : null;
        }
        if (str_ends_with($slug, self::CLASH_SUFFIX)) {
            $country = substr($slug, 0, -strlen(self::CLASH_SUFFIX));

            return self::isCountry($country) ? $country : null;
        }

        return null;
    }

    /** @return list<int> the ids of the topics that stand for a place (its own slug and, after a clash, "<slug>-country") */
    public static function countryTagIds(string $slug): array
    {
        if (! self::isCountry($slug)) {
            return [];
        }

        return Tag::query()->whereIn('slug', [$slug, $slug.self::CLASH_SUFFIX])->get()
            ->filter(fn (Tag $tag) => self::countryOfTag($tag) === $slug)
            ->map(fn (Tag $tag) => (int) $tag->id)->values()->all();
    }
}
