<?php

namespace App\Support;

use App\Models\Tag;

/**
 * Country topics for automated stories (global coverage): a package's `countries` (slugs of config/coverage.php,
 * validated by PackageRules) become topics with the same slug, created on first use, so the story appears on each
 * country's page (/countries/<slug>). An existing topic with that slug is reused as it is.
 */
final class CountryTags
{
    /**
     * Workflow input for ArticleWorkflow::create: ['tag_ids' => [...]] when the package names places, else [].
     *
     * @param  array<string, mixed>  $package
     * @return array{tag_ids?: list<int>}
     */
    public static function forPackage(array $package): array
    {
        $slugs = array_values(array_unique(array_filter((array) ($package['countries'] ?? []), fn ($slug) => is_string($slug) && Coverage::isCountry($slug))));
        if ($slugs === []) {
            return [];
        }

        return ['tag_ids' => array_map(fn (string $slug) => (int) Tag::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => (string) Coverage::name($slug), 'description' => 'Reporting from '.Coverage::name($slug).'.'],
        )->id, $slugs)];
    }
}
