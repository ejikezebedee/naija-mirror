<?php

namespace App\Support;

use App\Models\Category;
use Illuminate\Support\Collection;

/**
 * The header navigation in two rows (config/navigation.php): row 1 the main sections, row 2 the sub-sections of the
 * section the reader is in. The same data drives the header, the footer's section row and the /sections page.
 * Every top-level section appears somewhere: one the config does not name is added to the last entry's row 2.
 */
final class Navigation
{
    /**
     * The menu holds absolute links built from the request (scheme, host, port and base path), so it is kept only for
     * requests to the site's own address (APP_URL), under one fixed key; any other root (a request through /index.php,
     * another port in the Host header) gets a menu built for it alone (one query) and never stored, so it can neither
     * put its links into the menu every reader gets nor add cache entries.
     *
     * @return list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>
     */
    public static function cached(): array
    {
        if (! \App\Support\PageCache::canonicalRoot(request())) {
            return self::build();
        }

        return app(\App\Services\ContentCache::class)->remember('nav:v5', fn () => self::build(), 300, 3600);
    }

    /**
     * @return list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>
     */
    public static function build(): array
    {
        $categories = Category::query()->orderBy('position')->orderBy('id')->get(['id', 'parent_id', 'name', 'slug']);
        // Category::url() reads the parent (politics topics); give each its parent from this one query, no N+1.
        $byId = $categories->keyBy('id');
        foreach ($categories as $category) {
            $category->setRelation('parent', $category->parent_id !== null ? $byId->get($category->parent_id) : null);
        }
        $bySlug = $categories->keyBy('slug');
        $named = [];
        $rows = [];

        foreach ((array) config('navigation.rows', []) as $entry) {
            $url = self::url($entry, $bySlug, $named);
            if ($url === null) {
                continue;
            }
            $sub = [];
            $roots = isset($entry['section']) ? [(string) $entry['section']] : [];
            foreach ((array) ($entry['sub'] ?? []) as $item) {
                $itemUrl = self::url($item, $bySlug, $named);
                if ($itemUrl !== null) {
                    $sub[] = ['label' => (string) ($item['label'] ?? self::name($item, $bySlug)), 'url' => $itemUrl];
                    if (isset($item['section'])) {
                        $roots[] = (string) $item['section'];
                    }
                }
            }
            // A section's own sub-sections follow (Igbo News: its six; World: Asia and Americas).
            $parent = isset($entry['section']) ? $bySlug->get($entry['section']) : null;
            foreach ($parent ? $categories->where('parent_id', $parent->id) : [] as $child) {
                $named[$child->slug] = true;
                $sub[] = ['label' => (string) $child->name, 'url' => $child->url()];
            }
            $rows[] = [
                'key' => (string) $entry['key'],
                'label' => (string) $entry['label'],
                'url' => $url,
                'sub' => self::unique($sub),
                'roots' => array_values(array_unique($roots)),
            ];
        }

        // No page may lose its place: top-level sections the config does not name go into the last entry's row 2.
        $missing = $categories->whereNull('parent_id')->reject(fn (Category $c) => isset($named[$c->slug]));
        if ($missing->isNotEmpty()) {
            $extra = $missing->map(fn (Category $c) => ['label' => (string) $c->name, 'url' => $c->url()])->values()->all();
            if ($rows === []) {
                $rows[] = ['key' => 'more', 'label' => 'More', 'url' => route('sections'), 'sub' => [], 'roots' => []];
            }
            $last = array_key_last($rows);
            $rows[$last]['sub'] = self::unique([...$rows[$last]['sub'], ...$extra]);
            $rows[$last]['roots'] = [...$rows[$last]['roots'], ...$missing->pluck('slug')->all()];
        }

        return $rows;
    }

    /**
     * The row-1 entry the reader is in: the entry whose own page this is; else the entry that owns the page's section
     * (a sub-section counts as its parent; the front page's regions do not make Home current); else the entry whose
     * row 2 holds this page. Null when the page belongs to no section (About, a search).
     *
     * @param  list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>  $rows
     */
    public static function current(array $rows, string $url, ?Category $category = null): ?string
    {
        foreach ($rows as $row) {
            if ($row['url'] === $url) {
                return $row['key'];
            }
        }
        $others = array_values(array_filter($rows, fn (array $row) => $row['key'] !== 'home'));
        if ($category !== null) {
            $parent = $category->parent_id !== null ? $category->parent : null;
            $root = $parent instanceof Category ? $parent->slug : $category->slug;
            foreach ($others as $row) {
                if (in_array($root, $row['roots'], true) || in_array($category->slug, $row['roots'], true)) {
                    return $row['key'];
                }
            }
        }
        foreach ($others as $row) {
            foreach ($row['sub'] as $item) {
                if ($item['url'] === $url) {
                    return $row['key'];
                }
            }
        }

        return null;
    }

    /**
     * The footer's section row: the main sections, then the front page's news regions (Asia, Americas, Autonomist
     * Movements, ...), then what sits under "More" (Podcast, Science, ...), then a link to every section. So every
     * section is one click away from every page.
     *
     * @param  list<array{key: string, label: string, url: string, sub: list<array{label: string, url: string}>, roots: list<string>}>  $rows
     * @return list<array{label: string, url: string}>
     */
    public static function footer(array $rows): array
    {
        $links = [];
        $regions = [];
        $more = [];
        foreach ($rows as $row) {
            if ($row['key'] === 'more') {
                $more = $row['sub'];

                continue;
            }
            if ($row['key'] === 'home') {
                $regions = $row['sub'];
            }
            $links[] = ['label' => $row['label'], 'url' => $row['url']];
        }

        return self::unique([...$links, ...$regions, ...$more, ['label' => 'All sections', 'url' => route('sections')]]);
    }

    /**
     * @param  list<array{label: string, url: string}>  $items
     * @return list<array{label: string, url: string}>
     */
    private static function unique(array $items): array
    {
        $seen = [];

        return array_values(array_filter($items, function (array $item) use (&$seen) {
            if (isset($seen[$item['url']])) {
                return false;
            }
            $seen[$item['url']] = true;

            return true;
        }));
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Category>  $bySlug
     * @param  array<string, true>  $named
     */
    private static function url(array $item, Collection $bySlug, array &$named): ?string
    {
        if (isset($item['route'])) {
            return route((string) $item['route']);
        }
        if (isset($item['country'])) {
            return Coverage::isCountry((string) $item['country']) ? route('country', $item['country']) : null;
        }
        if (isset($item['editorial'])) {
            // An editorial section is in the menu only once it has opened (EditorialSections::isOpen).
            return EditorialSections::isOpen((string) $item['editorial']) ? EditorialSections::url((string) $item['editorial']) : null;
        }
        $category = isset($item['section']) ? $bySlug->get($item['section']) : null;
        if ($category === null) {
            return null;
        }
        $named[$category->slug] = true;

        return $category->url();
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Category>  $bySlug
     */
    private static function name(array $item, Collection $bySlug): string
    {
        if (isset($item['country'])) {
            return (string) Coverage::name((string) $item['country']);
        }
        if (isset($item['editorial'])) {
            return (string) (EditorialSections::get((string) $item['editorial'])['title'] ?? '');
        }

        return (string) $bySlug->get($item['section'])?->name;
    }
}
