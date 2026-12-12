<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Builder;

/**
 * The Igbo News section (config/igbo.php; owner's request of 2026-12-12). A story sits on an Igbo page when it is filed
 * in that section (or, for the whole section, in any of its sub-sections), or when it carries the topic whose slug is
 * the page's slug. The topic is how a story filed elsewhere (for example Politics) is cross-listed: the site keeps one
 * section per story, and topics are its many-to-many taxonomy.
 */
final class IgboSection
{
    public static function slug(): string
    {
        return (string) config('igbo.section', 'igbo');
    }

    /** @return array<string, array{name: string, topic: string, description: string}> */
    public static function subsections(): array
    {
        return (array) config('igbo.subsections', []);
    }

    /** @return list<string> the section and its sub-sections, in menu order */
    public static function slugs(): array
    {
        return [self::slug(), ...array_keys(self::subsections())];
    }

    /** @return array<string, string> topic slug => topic name, for the section and each sub-section */
    public static function topics(): array
    {
        $topics = [self::slug() => (string) config('igbo.topic', 'Igbo')];
        foreach (self::subsections() as $slug => $sub) {
            $topics[$slug] = $sub['topic'];
        }

        return $topics;
    }

    /** Whether this category is the Igbo section or one of its sub-sections. */
    public static function covers(?Category $category): bool
    {
        if ($category === null || ! in_array($category->slug, self::slugs(), true)) {
            return false;
        }
        if ($category->slug === self::slug()) {
            return $category->parent_id === null;
        }
        $parent = $category->parent;

        return $parent instanceof Category && $parent->slug === self::slug();
    }

    /**
     * The topic slugs that put a story on this category's page: its own slug, and for the section itself every
     * sub-section's slug too. [] for any other category.
     *
     * @return list<string>
     */
    public static function topicSlugsFor(Category $category): array
    {
        if (! self::covers($category)) {
            return [];
        }

        return $category->slug === self::slug() ? self::slugs() : [$category->slug];
    }

    /**
     * Narrows a story query to the stories of this category's page: filed in one of $categoryIds, or carrying one of
     * its cross-listing topics. Other categories keep the plain section filter.
     *
     * @param  list<int>  $categoryIds
     */
    public static function scope(Builder $query, Category $category, array $categoryIds): Builder
    {
        $topics = self::topicSlugsFor($category);
        if ($topics === []) {
            return $query->whereIn('category_id', $categoryIds);
        }

        return $query->where(fn (Builder $q) => $q->whereIn('category_id', $categoryIds)
            ->orWhereHas('tags', fn (Builder $t) => $t->whereIn('tags.slug', $topics)));
    }

    /** The Igbo page a topic stands for (section or sub-section slug), or null for any other topic. */
    public static function sectionOfTag(Tag $tag): ?string
    {
        return array_key_exists((string) $tag->slug, self::topics()) ? (string) $tag->slug : null;
    }

    /**
     * The sub-section filter shown on the section page and on each sub-section page: "All Igbo News" and every
     * sub-section that exists, the current one marked. [] when the section does not exist or $current is not Igbo.
     *
     * @return list<array{name: string, url: string, current: bool}>
     */
    public static function filter(Category $current): array
    {
        if (! self::covers($current)) {
            return [];
        }
        $section = $current->slug === self::slug() ? $current : $current->parent;
        if (! $section instanceof Category) {
            return [];
        }
        $items = [['name' => 'All '.$section->name, 'url' => $section->url(), 'current' => $current->is($section)]];
        /** @var iterable<Category> $children */
        $children = $section->relationLoaded('children') ? $section->getRelation('children') : $section->children()->get();
        foreach ($children as $child) {
            $items[] = ['name' => $child->name, 'url' => $child->url(), 'current' => $child->is($current)];
        }

        return $items;
    }

    /**
     * Workflow tag input for a newsroom package's `also_in` (Igbo section and sub-section slugs, validated by
     * PackageRules): the matching topics, created on first use.
     *
     * @param  array<string, mixed>  $package
     * @return list<int>
     */
    public static function tagIdsForPackage(array $package): array
    {
        $topics = self::topics();
        $slugs = array_values(array_unique(array_filter((array) ($package['also_in'] ?? []), fn ($slug) => is_string($slug) && isset($topics[$slug]))));

        return array_map(fn (string $slug): int => (int) Tag::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $topics[$slug], 'description' => 'Cross-lists a story on the Igbo News section.'],
        )->id, $slugs);
    }
}
