<?php

namespace App\Http\Controllers\Public;

use App\Enums\ArticleKind;
use App\Services\ContentCache;
use App\Support\Hubs;
use Illuminate\View\View;

/**
 * A durable coverage hub (config/hubs.php; audit brief of 2026-12-13, item 11): introduction, desk, key stories and
 * latest reporting drawn by rule from published stories, and, where the hub has them, verified tracker records and
 * election records. Unknown slugs are 404. A hub that is not Hubs::indexable (fewer than Hubs::THIN_UNDER stories and no
 * verified records) is kept out of search indexes and the sitemap; an empty one says coverage is coming, not filler.
 */
class HubController
{
    /** Story kinds that make the "Key stories" list: explanation and checking rather than daily news. */
    private const KEY_KINDS = [ArticleKind::Explainer, ArticleKind::Analysis, ArticleKind::FactCheck];

    public function __construct(private readonly ContentCache $cache) {}

    public function show(string $slug): View
    {
        $hub = Hubs::get($slug);
        abort_if($hub === null, 404);

        // Story lists are cached with the public content version (bumped by every publish, unpublish and edit).
        $stories = $this->cache->remember('hub:v1:'.$slug, function () use ($slug) {
            $with = ['category.parent', 'author', 'leadMedia', 'audio'];
            $key = Hubs::stories($slug)->whereIn('articles.kind', array_map(fn (ArticleKind $k) => $k->value, self::KEY_KINDS))
                ->with($with)->orderByDesc('publish_at')->orderByDesc('id')->limit(6)->get();
            $latest = Hubs::stories($slug)->whereNotIn('articles.id', $key->modelKeys() ?: [0])
                ->with($with)->orderByDesc('publish_at')->orderByDesc('id')->limit(12)->get();

            return ['key' => $key, 'latest' => $latest, 'total' => Hubs::stories($slug)->count()];
        });

        $projects = Hubs::trackerProjects($slug);
        $promises = Hubs::trackerPromises($slug);
        $elections = Hubs::elections($slug);
        $records = $projects->count() + $promises->count() + $elections->count();

        return view('hub', [
            'slug' => $slug,
            'hub' => $hub,
            'key' => $stories['key'],
            'latest' => $stories['latest'],
            'total' => $stories['total'],
            'projects' => $projects,
            'promises' => $promises,
            'elections' => $elections,
            'hasTrackers' => ! empty($hub['trackers']),
            'parentLink' => Hubs::link($hub['parent'] + ['label' => $hub['parent']['name']]),
            'more' => array_values(array_filter(array_map(fn (array $link) => Hubs::link($link), (array) ($hub['more'] ?? [])))),
            // The same rule as the sitemap (Hubs::indexable).
            'noindex' => ! Hubs::indexable($slug, $stories['total'], $records),
        ]);
    }
}
