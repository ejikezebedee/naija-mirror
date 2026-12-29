<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Services\ContentCache;
use App\Support\Coverage;
use App\Support\ListingPaginator;
use App\Support\NigerianStates;
use App\Support\TransferMirror;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Global coverage pages (owner's request of 2026-12-11):
 *  - /countries/<slug>: the stories tagged with a place the site follows (config/coverage.php), in any section;
 *    (the hub and its per-country lists include the section's sub-sections)
 *  - /autonomist-movements: the Autonomist Movements hub: only its stories, newest first, with a plain filter by
 *    country (the countries that have stories). Owner's decision of 2026-12-12 (MV-9): only news on these pages; the
 *    reference list of movements, its descriptions, the rules box and the source credit are no longer shown
 *    (config/autonomist_movements.php stays, for the server's movement rules);
 *  - /autonomist-movements/<country>: the section's stories tagged with that country, news only.
 * Only visible stories are listed, as everywhere else on the site.
 */
class CoverageController
{
    /** Listings with fewer stories than this are kept out of search indexes (the same thin-page guard as topic pages). */
    private const THIN_UNDER = 3;

    public function country(Request $request, string $slug): View
    {
        abort_unless(Coverage::isCountry($slug), 404);
        $name = (string) Coverage::name($slug);
        $region = Coverage::regionOf($slug);
        $articles = $this->paginate($request, $this->tagged($this->articles(), $slug));
        $description = 'Reporting from '.$name.', sourced from '.$name.'’s own local outlets wherever we can, and checked against at least two independent sources.';

        return view('listing', [
            'articles' => $articles,
            'title' => $name,
            'description' => $description,
            'note' => Coverage::note($slug),
            'kicker' => $region['name'] ?? 'Countries',
            'kickerUrl' => $region ? Category::query()->where('slug', $region['section'])->first()?->url() : null,
            'category' => null,
            'noindex' => $articles->total() < self::THIN_UNDER,
            'isSearch' => false,
            'placement' => null,
            'statesUrl' => $slug === 'nigeria' ? route('nigeria.states') : null,
        ]);
    }

    /**
     * One of Nigeria's 36 states or the FCT (config/nigeria.php): its public stories. Noindex until it has three
     * indexable stories, the same count the sitemap uses, so the page is indexable exactly when it is listed there.
     */
    public function nigerianState(Request $request, string $state): View
    {
        abort_unless(NigerianStates::isState($state), 404);
        $title = NigerianStates::title($state);
        $ids = NigerianStates::tagIds($state);
        $articles = $this->paginate($request, $this->articles()->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids === [] ? [0] : $ids)));

        return view('listing', [
            'articles' => $articles,
            'title' => $title,
            'description' => 'Reporting from '.$title.', Nigeria, by The Naija Mirror.',
            'note' => null,
            // "Nigeria" goes to the Nigeria page; the list of states has its own link below the description.
            'kicker' => 'Nigeria',
            'kickerUrl' => route('country', 'nigeria'),
            'category' => null,
            'noindex' => NigerianStates::indexableCount($state, $ids) < NigerianStates::THIN_UNDER,
            'isSearch' => false,
            'placement' => null,
            'statesUrl' => route('nigeria.states'),
        ]);
    }

    /**
     * All 36 states and the FCT with their number of public stories; indexable once one state page is (three indexable
     * stories, as the sitemap counts them). Three queries whatever the number of states (NigerianStates::countsByState).
     */
    public function nigerianStates(): View
    {
        $byState = NigerianStates::tagIdsByState();
        $public = NigerianStates::visibleCounts($byState);
        $indexable = max(NigerianStates::indexableCounts($byState) ?: [0]) >= NigerianStates::THIN_UNDER;
        $states = [];
        foreach (array_keys(NigerianStates::all()) as $slug) {
            $states[] = ['slug' => $slug, 'name' => NigerianStates::title($slug), 'count' => $public[$slug] ?? 0, 'url' => route('nigeria.state', $slug)];
        }

        return view('coverage.nigerian-states', ['states' => $states, 'noindex' => ! $indexable]);
    }

    public function movements(Request $request): View
    {
        $category = $this->movementsCategory();
        $articles = $this->paginate($request, $this->movementStories($category));

        return view('coverage.movements', [
            'articles' => $articles,
            'title' => 'Autonomist Movements',
            'canonical' => route('movements'),
            'filters' => $this->movementFilters($category),
            'current' => null,
            'noindex' => $articles->total() === 0,
        ]);
    }

    public function movementsCountry(Request $request, string $slug): View
    {
        abort_unless(Coverage::hasMovementFilter($slug), 404);
        $category = $this->movementsCategory();
        $articles = $this->paginate($request, $category ? $this->tagged($this->movementStories($category), $slug) : $this->movementStories(null));

        return view('coverage.movements', [
            'articles' => $articles,
            'title' => 'Autonomist Movements: '.Coverage::name($slug),
            'canonical' => route('movements.country', $slug),
            'filters' => $this->movementFilters($category),
            'current' => $slug,
            'noindex' => $articles->total() < self::THIN_UNDER,
        ]);
    }

    private function movementsCategory(): ?Category
    {
        return Category::query()->where('slug', Coverage::MOVEMENTS_SECTION)->whereNull('parent_id')->first();
    }

    /** The section's visible stories (sub-sections included), newest first; none when the section does not exist. */
    private function movementStories(?Category $category): Builder
    {
        return $category ? $this->articles()->whereIn('category_id', $this->sectionIds($category)) : $this->articles()->whereRaw('1 = 0');
    }

    /**
     * The plain country filter over the section's stories: the places with a movement story list (Coverage::hasMovementFilter)
     * that have at least one visible story, by name. One query for the country topics of the section's visible stories
     * (review round 1, finding 16), cached with ContentCache, whose version every publish, unpublish and edit bumps.
     *
     * @return list<array{slug: string, name: string, url: string}>
     */
    private function movementFilters(?Category $category): array
    {
        if ($category === null) {
            return [];
        }
        $sectionIds = $this->sectionIds($category);

        return app(ContentCache::class)->remember('movements:filters:'.implode(',', $sectionIds), function () use ($sectionIds): array {
            $places = array_values(array_filter(array_keys(Coverage::movementGroups()), fn (string $slug) => Coverage::hasMovementFilter($slug)));
            $slugs = array_merge($places, array_map(fn (string $slug) => $slug.Coverage::CLASH_SUFFIX, $places));
            $tags = Tag::query()->whereIn('slug', $slugs === [] ? [''] : $slugs)
                ->whereIn('id', fn ($q) => $q->select('tag_id')->from('article_tag')
                    ->whereIn('article_id', Article::query()->visible()->whereIn('category_id', $sectionIds)->select('id')))
                ->get(['id', 'name', 'slug']);
            $found = [];
            foreach ($tags as $tag) {
                $slug = Coverage::countryOfTag($tag);
                if ($slug !== null && Coverage::hasMovementFilter($slug)) {
                    $found[$slug] = ['slug' => $slug, 'name' => (string) Coverage::name($slug), 'url' => route('movements.country', $slug)];
                }
            }
            $found = array_values($found);
            usort($found, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

            return $found;
        });
    }

    /** Stories tagged with the topic(s) that stand for the place (Coverage::countryTagIds). */
    private function tagged(Builder $query, string $slug): Builder
    {
        $ids = Coverage::countryTagIds($slug);

        return $query->whereHas('tags', fn (Builder $q) => $q->whereIn('tags.id', $ids === [] ? [0] : $ids));
    }

    /** @return list<int> the section and its sub-sections, as the section's own listing shows them */
    private function sectionIds(Category $category): array
    {
        return $category->children()->pluck('id')->push($category->id)->map(fn ($id) => (int) $id)->all();
    }

    private function articles(): Builder
    {
        return TransferMirror::hideWhenOff(Article::query()->visible())->with(['category.parent', 'author', 'leadMedia', 'audio'])->orderByDesc('publish_at')->orderByDesc('id');
    }

    /** One address per page; invalid or out-of-range pages are 404 (App\Support\ListingPaginator). */
    private function paginate(Request $request, Builder $query): LengthAwarePaginator
    {
        return ListingPaginator::for($request, $query, (int) config('site.per_page'));
    }
}
