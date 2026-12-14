<?php

namespace App\Support;

use App\Models\Tag;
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
}
