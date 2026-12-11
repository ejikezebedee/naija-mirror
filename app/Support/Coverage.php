<?php

namespace App\Support;

use App\Models\Category;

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
     * The places of the region whose section is this category, grouped as in the owner's list; [] for other sections.
     *
     * @return array<string, list<array{slug: string, name: string, url: string}>>
     */
    public static function placesForCategory(?Category $category): array
    {
        if ($category === null) {
            return [];
        }
        foreach ((array) config('coverage.regions', []) as $data) {
            if ($data['section'] === $category->slug) {
                $groups = [];
                foreach ($data['groups'] as $group => $places) {
                    $groups[(string) $group] = array_map(fn (string $slug) => [
                        'slug' => $slug, 'name' => (string) self::name($slug), 'url' => route('country', $slug),
                    ], $places);
                }

                return $groups;
            }
        }

        return [];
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

    /** Whether the movements hub has a per-country story list for this group (it is a place the site follows). */
    public static function hasMovementFilter(string $countrySlug): bool
    {
        return array_key_exists($countrySlug, self::movementGroups()) && self::isCountry($countrySlug);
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
}
