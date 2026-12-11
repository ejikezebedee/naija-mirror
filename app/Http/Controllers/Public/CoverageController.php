<?php

namespace App\Http\Controllers\Public;

use App\Models\Article;
use App\Models\Category;
use App\Support\Coverage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Global coverage pages (owner's request of 2026-12-11):
 *  - /countries/<slug>: the stories tagged with a place the site follows (config/coverage.php), in any section;
 *    (the hub and its per-country lists include the section's sub-sections)
 *  - /autonomist-movements: the Autonomist Movements hub, its latest stories, its editorial rules and the reference
 *    list of movements by country (config/autonomist_movements.php);
 *  - /autonomist-movements/<country>: the section's stories tagged with that country.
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
        ]);
    }

    public function movements(Request $request): View
    {
        $category = Category::query()->where('slug', Coverage::MOVEMENTS_SECTION)->whereNull('parent_id')->first();
        $articles = $this->paginate($request, $category ? $this->articles()->whereIn('category_id', $this->sectionIds($category)) : $this->articles()->whereRaw('1 = 0'));

        return view('coverage.movements', [
            'category' => $category,
            'articles' => $articles,
            'groups' => Coverage::movementGroups(),
            'outside' => Coverage::outsideAfrica(),
            'count' => Coverage::movementCount(),
            'source' => Coverage::movementsSource(),
        ]);
    }

    public function movementsCountry(Request $request, string $slug): View
    {
        abort_unless(Coverage::hasMovementFilter($slug), 404);
        $category = Category::query()->where('slug', Coverage::MOVEMENTS_SECTION)->whereNull('parent_id')->first();
        $query = $category ? $this->tagged($this->articles()->whereIn('category_id', $this->sectionIds($category)), $slug) : $this->articles()->whereRaw('1 = 0');
        $articles = $this->paginate($request, $query);
        $group = Coverage::movementGroups()[$slug];
        $names = array_map(fn (array $m) => $m['name'], $group['movements']);

        return view('listing', [
            'articles' => $articles,
            'title' => 'Autonomist movements: '.$group['name'],
            'description' => 'Our reporting on movements in '.$group['name'].' that the reference list names: '.implode(', ', $names).'. Inclusion is not endorsement.',
            'note' => null,
            'kicker' => 'Autonomist Movements',
            'kickerUrl' => route('movements'),
            'category' => null,
            'noindex' => $articles->total() < self::THIN_UNDER,
            'isSearch' => false,
            'placement' => null,
        ]);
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
        return Article::query()->visible()->with(['category.parent', 'author', 'leadMedia', 'audio'])->orderByDesc('publish_at')->orderByDesc('id');
    }

    /** Out-of-range pages are 404 rather than empty 200 pages. */
    private function paginate(Request $request, Builder $query): LengthAwarePaginator
    {
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']])['page'] ?? 1;
        $paginator = $query->paginate(config('site.per_page'), ['*'], 'page', $page)->withQueryString();
        abort_if($page > 1 && $page > $paginator->lastPage(), 404);

        return $paginator;
    }
}
