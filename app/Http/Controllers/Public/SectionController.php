<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Admin\ArticleController as AdminArticles;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\Seo\SchemaBuilder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SectionController
{
    public function __construct(private readonly ContentCache $cache) {}

    public function home(SchemaBuilder $schema): View
    {
        $data = $this->cache->remember('home', function () {
            $featured = $this->articles()->where('featured', true)->first() ?? $this->articles()->first();
            $latest = $this->articles()->when($featured, fn ($q) => $q->whereKeyNot($featured->id))->limit(12)->get();
            $politics = Category::query()->where('slug', 'politics')->first();
            $politicsLatest = $politics
                ? $this->articles()->whereIn('category_id', $politics->children()->pluck('id')->push($politics->id))
                    ->when($featured, fn ($q) => $q->whereKeyNot($featured->id))->limit(4)->get()
                : collect();

            return compact('featured', 'latest', 'politicsLatest');
        });

        return view('home', $data + [
            'schema' => $schema->website(),
            'placement' => $this->placement('home-leaderboard'),
        ]);
    }

    public function politics(Request $request): View
    {
        $category = Category::query()->with('children.parent')->where('slug', 'politics')->firstOrFail();
        $ids = $category->children->pluck('id')->push($category->id)->all();

        return $this->listing($request, $this->articles()->whereIn('category_id', $ids), 'Politics', $category);
    }

    public function politicsTopic(Request $request, string $slug): View
    {
        $category = Category::query()->with(['parent', 'children.parent'])->where('slug', $slug)
            ->whereHas('parent', fn ($q) => $q->where('slug', 'politics'))->firstOrFail();

        return $this->listing($request, $this->articles()->where('category_id', $category->id), $category->name, $category);
    }

    public function section(Request $request, string $slug): View|\Illuminate\Http\RedirectResponse
    {
        $category = Category::query()->with(['parent', 'children.parent'])->where('slug', $slug)->firstOrFail();
        if ($category->isPolitics() || $category->isPoliticsTopic()) {
            return redirect()->to($category->url(), 301);
        }
        $ids = $category->children->pluck('id')->push($category->id)->all();

        return $this->listing($request, $this->articles()->whereIn('category_id', $ids), $category->name, $category);
    }

    public function tag(Request $request, Tag $tag): View
    {
        $query = $this->articles()->whereHas('tags', fn ($q) => $q->whereKey($tag->id));

        return $this->listing($request, $query, $tag->name, null, $tag->description ?: 'Reporting on '.$tag->name.' from The Naija Mirror.', thinUnder: 3);
    }

    public function author(Request $request, User $user): View
    {
        abort_unless($user->articles()->visible()->exists(), 404);
        $articles = $this->paginate($request, $this->articles()->where('user_id', $user->id));

        return view('author', ['author' => $user, 'articles' => $articles]);
    }

    public function search(Request $request): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1']]);
        $q = trim((string) ($data['q'] ?? ''));

        $query = $this->articles();
        if ($q === '' || mb_strlen($q) < 2) {
            $query->whereRaw('1 = 0');
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereFullText(['title', 'excerpt', 'body'], $q);
        } else {
            $like = '%'.AdminArticles::escapeLike($q).'%';
            $query->where(fn (Builder $b) => $b->where('title', 'like', $like)->orWhere('excerpt', 'like', $like)->orWhere('body', 'like', $like));
        }

        return view('listing', [
            'articles' => $this->paginate($request, $query, allowEmptyFirstPage: true),
            'title' => $q === '' ? 'Search' : 'Search results for “'.$q.'”',
            'description' => 'Search The Naija Mirror.',
            'category' => null,
            'noindex' => true,
            'isSearch' => true,
            'placement' => null,
        ]);
    }

    private function listing(Request $request, Builder $query, string $title, ?Category $category, ?string $description = null, int $thinUnder = 1): View
    {
        $articles = $this->paginate($request, $query);

        return view('listing', [
            'articles' => $articles,
            'title' => $title,
            'description' => $description ?? $category?->description ?? $title,
            'category' => $category,
            // Empty or thin listings are kept out of search indexes.
            'noindex' => $articles->total() < $thinUnder,
            'isSearch' => false,
            'placement' => $this->placement('listing-inline'),
        ]);
    }

    /** Out-of-range pages are 404 rather than empty 200 pages. */
    private function paginate(Request $request, Builder $query, bool $allowEmptyFirstPage = true): LengthAwarePaginator
    {
        $page = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']])['page'] ?? 1;
        $paginator = $query->paginate(config('site.per_page'), ['*'], 'page', $page)->withQueryString();
        abort_if($page > 1 && $page > $paginator->lastPage(), 404);
        abort_if(! $allowEmptyFirstPage && $paginator->total() === 0, 404);

        return $paginator;
    }

    private function articles(): Builder
    {
        return Article::query()->visible()->with(['category.parent', 'author', 'leadMedia'])->orderByDesc('publish_at')->orderByDesc('id');
    }

    private function placement(string $key): ?AdPlacement
    {
        // Wrapped so that "no placement" is cached too (a bare null counts as a cache miss).
        return $this->cache->remember('placement:'.$key, fn () => ['p' => AdPlacement::query()->with('media')->where('key', $key)->where('enabled', true)->first()], 300, 3600)['p'];
    }
}
