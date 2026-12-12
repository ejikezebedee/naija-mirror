<?php

namespace App\Support;

use App\Models\Category;

/**
 * The header menu (config/navigation.php): a short top row of links and groups with sub-menus, built from the config
 * and the sections in the database. The same data drives the desktop dropdowns, the phone menu and the /sections page.
 * Every top-level section appears somewhere: one the config does not name is added to the last group.
 */
final class Navigation
{
    /**
     * @return list<array{label: string, url: string, key?: string, items?: list<array{label: string, url: string}>}>
     */
    public static function build(): array
    {
        $categories = Category::query()->orderBy('position')->get(['id', 'parent_id', 'name', 'slug']);
        $bySlug = $categories->keyBy('slug');
        $named = [];
        $top = [];

        foreach ((array) config('navigation.top', []) as $entry) {
            if (! isset($entry['items'])) {
                $url = self::url($entry, $bySlug, $named);
                if ($url !== null) {
                    $top[] = ['label' => (string) $entry['label'], 'url' => $url];
                }

                continue;
            }
            $items = [];
            foreach ($entry['items'] as $item) {
                if (isset($item['children'])) {
                    $parent = $bySlug->get($item['children']);
                    foreach ($parent ? $categories->where('parent_id', $parent->id) : [] as $child) {
                        $items[] = ['label' => (string) $child->name, 'url' => $child->url()];
                    }

                    continue;
                }
                $url = self::url($item, $bySlug, $named);
                if ($url !== null) {
                    $items[] = ['label' => (string) ($item['label'] ?? self::name($item, $bySlug)), 'url' => $url];
                }
            }
            if ($items === []) {
                continue;
            }
            $link = $entry['link'] ?? ['sections' => true];
            $top[] = [
                'key' => (string) $entry['key'],
                'label' => (string) $entry['label'],
                'url' => self::url($link, $bySlug, $named) ?? route('sections').'#'.$entry['key'],
                'items' => $items,
            ];
        }

        // No page may lose its menu entry: top-level sections the config does not name go into the last group.
        $missing = $categories->whereNull('parent_id')->reject(fn (Category $c) => isset($named[$c->slug]));
        if ($missing->isNotEmpty()) {
            $last = null;
            foreach ($top as $i => $entry) {
                if (isset($entry['items'])) {
                    $last = $i;
                }
            }
            $extra = $missing->map(fn (Category $c) => ['label' => (string) $c->name, 'url' => $c->url()])->values()->all();
            if ($last === null) {
                $top[] = ['key' => 'more', 'label' => 'More', 'url' => route('sections').'#more', 'items' => $extra];
            } else {
                $top[$last]['items'] = [...$top[$last]['items'], ...$extra];
            }
        }

        return $top;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  \Illuminate\Support\Collection<string, Category>  $bySlug
     * @param  array<string, true>  $named
     */
    private static function url(array $item, $bySlug, array &$named): ?string
    {
        if (isset($item['route'])) {
            return route((string) $item['route']);
        }
        if (isset($item['country'])) {
            return Coverage::isCountry((string) $item['country']) ? route('country', $item['country']) : null;
        }
        if (! empty($item['sections']) && ! isset($item['section'])) {
            return null;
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
     * @param  \Illuminate\Support\Collection<string, Category>  $bySlug
     */
    private static function name(array $item, $bySlug): string
    {
        if (isset($item['country'])) {
            return (string) Coverage::name((string) $item['country']);
        }

        return (string) $bySlug->get($item['section'])?->name;
    }
}
