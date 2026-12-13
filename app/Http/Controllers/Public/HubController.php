<?php

namespace App\Http\Controllers\Public;

use App\Enums\ArticleKind;
use App\Models\Country;
use App\Models\Election;
use App\Services\ContentCache;
use App\Support\Hubs;
use Illuminate\View\View;

/**
 * A durable coverage hub (config/hubs.php; audit brief of 2026-12-13, item 11): introduction, desk, key stories and
 * latest reporting drawn by rule from published stories, and, where the hub has them, verified tracker records and
 * election records. Unknown slugs are 404. A hub with fewer than THIN_UNDER stories and no records is kept out of
 * search indexes and says coverage is coming, rather than showing filler.
 */
class HubController
{
    private const THIN_UNDER = 3;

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
        $elections = ($hub['elections'] ?? false) ? $this->nigerianElections() : collect();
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
            'noindex' => $stories['total'] < self::THIN_UNDER && $records === 0,
        ]);
    }

    /** Verified election records for Nigeria from the political database, newest first. */
    private function nigerianElections(): \Illuminate\Support\Collection
    {
        $nigeria = Country::query()->where('iso_code', 'NG')->value('id');

        return $nigeria ? Election::query()->live()->where('country_id', $nigeria)->orderByDesc('election_date')->limit(10)->get() : collect();
    }
}
