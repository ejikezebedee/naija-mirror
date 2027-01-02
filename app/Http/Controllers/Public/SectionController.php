<?php

namespace App\Http\Controllers\Public;

use App\Enums\ArticleKind;
use App\Http\Controllers\Admin\ArticleController as AdminArticles;
use App\Models\AdPlacement;
use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\ContentCache;
use App\Services\HomePage;
use App\Services\Search\SearchIndex;
use App\Services\Seo\SchemaBuilder;
use App\Support\EditorialSections;
use App\Support\IgboSection;
use App\Support\ListingPaginator;
use App\Support\Navigation;
use App\Support\PodcastMenu;
use App\Support\PoliticsTopics;
use App\Support\TransferMirror;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SectionController
{
    public function __construct(private readonly ContentCache $cache, private readonly SearchIndex $searchIndex) {}

    public function home(SchemaBuilder $schema): View
    {
        // The key carries the data-shape version: an old cached 'home' entry (other keys) must never be read.
        $data = $this->cache->remember('home:v11', fn () => app(HomePage::class)->build());

        return view('home', $data + [
            'schema' => $schema->website(),
            'placement' => $this->placement('home-leaderboard'),
            'midPlacement' => $this->placement('home-mid'),
        ]);
    }

    public function politics(Request $request): View
    {
        // The topic bar links only the sub-sections that have a visible story (PoliticsTopics::FLAG, one query).
        $category = Category::query()->with(['children' => fn ($q) => PoliticsTopics::withFlag($q), 'children.parent'])
            ->where('slug', 'politics')->firstOrFail();
        $ids = $category->children->pluck('id')->push($category->id)->all();

        return $this->listing($request, $this->articles()->whereIn('category_id', $ids), 'Politics', $category);
    }

    public function politicsTopic(Request $request, string $slug): View
    {
        $category = Category::query()->with(['parent', 'children.parent'])->where('slug', $slug)
            ->whereHas('parent', fn ($q) => $q->where('slug', 'politics'))->firstOrFail();

        return $this->listing($request, $this->articles()->where('category_id', $category->id), $category->name, $category);
    }

    /** Every section, grouped as in the header menu: the page a menu group links to without JavaScript. */
    public function index(): View
    {
        return view('sections', ['groups' => PodcastMenu::rows(Navigation::cached())]);
    }

    public function section(Request $request, string $slug): View|\Illuminate\Http\RedirectResponse
    {
        $category = Category::query()->with(['parent', 'children.parent'])->where('slug', $slug)->first();
        if ($category === null) {
            // No section of that name: an editorial section (config/editorial_sections.php), else 404.
            return $this->editorial($request, $slug);
        }
        if ($category->isPolitics() || $category->isPoliticsTopic() || $category->url() !== route('section', $category->slug)) {
            abort_if(TransferMirror::covers($category) && ! TransferMirror::enabled(), 404);
            // The page number goes along, so page N of the old address lands on page N of the section's own address
            // (Transfer Mirror's front page has only one).
            $page = TransferMirror::covers($category) ? null : ListingPaginator::pageToForward($request);

            return redirect()->to($category->url().($page !== null ? '?page='.$page : ''), 301);
        }
        $ids = $category->children->pluck('id')->push($category->id)->all();
        // Igbo News: the page also lists stories from other sections that carry its topic, and has a sub-section filter.
        // Opinion: also the opinion pieces filed under another section, as in its box on the front page (HomePage).
        $query = $category->slug === 'opinion'
            ? $this->articles()->where(fn (Builder $q) => $q->whereIn('category_id', $ids)->orWhere('kind', ArticleKind::Opinion->value))
            : IgboSection::scope($this->articles(), $category, $ids);
        $extra = IgboSection::covers($category) ? ['subsectionFilter' => IgboSection::filter($category), 'emptyText' => 'No stories yet.'] : [];

        return $this->listing($request, $query, $category->name, $category, extra: $extra);
    }

    /**
     * An editorial section (register item ENG-07): its stories by rule, newest first. Until it opens
     * (EditorialSections::OPEN_AT stories) it is noindex and says its first stories are being prepared.
     */
    private function editorial(Request $request, string $slug): View
    {
        $section = EditorialSections::get($slug);
        abort_if($section === null, 404);
        $articles = $this->paginate($request, EditorialSections::stories($slug)->with(['category.parent', 'author', 'leadMedia', 'audio'])
            ->orderByDesc('publish_at')->orderByDesc('id'));

        return view('listing', [
            'articles' => $articles,
            'title' => $section['title'],
            'description' => $section['description'],
            'note' => $section['intro'],
            'kicker' => 'Editorial sections',
            'kickerUrl' => route('sections'),
            'category' => null,
            'noindex' => ! EditorialSections::isOpen($slug),
            'isSearch' => false,
            'emptyText' => 'The first stories for this section are being prepared. Each one appears here once it is published.',
            'placement' => $this->placement('listing-inline'),
        ]);
    }

    public function tag(Request $request, Tag $tag): View|\Illuminate\Http\RedirectResponse
    {
        // A topic that stands for a place the site follows has its country page (global coverage); the page number
        // goes along, so page N of the topic lands on page N of the country.
        if ($tag->url() !== route('tag', $tag->slug)) {
            $page = ListingPaginator::pageToForward($request);
            // A state's page has its own number of pages: a page it does not have is a 404 here, not a forward to one
            // (follow-up URL-2 of the SEO release).
            $state = \App\Support\NigerianStates::stateOfTag($tag);
            // Only a real page number past the last page is a 404; one that is not a page number is dropped, as everywhere
            // (ListingPaginator::pageToForward).
            abort_if($state !== null && $page !== null && $page > \App\Support\NigerianStates::pageCount($state), 404);

            return redirect()->to($tag->url().($page !== null ? '?page='.$page : ''), 301);
        }
        $query = $this->articles()->whereHas('tags', fn ($q) => $q->whereKey($tag->id));

        return $this->listing($request, $query, $tag->name, null, $tag->description ?: 'Reporting on '.$tag->name.' from The Naija Mirror.', thinUnder: 3);
    }

    public function author(Request $request, User $user): View|\Illuminate\Http\RedirectResponse
    {
        // An account merged into another profile (one newsroom desk, two accounts: NewsroomByline) forwards there in
        // one permanent hop; the profile it forwards to lists the stories of both.
        $profile = $user->publicProfile();
        if (! $profile->is($user)) {
            return redirect()->to($profile->publicUrl(), 301);
        }
        $ids = $user->bylineAccountIds();
        // Paid content is never listed under a journalist (it carries the sponsor's credit, not a byline).
        abort_unless(Article::query()->visible()->bylined()->whereIn('user_id', $ids)->exists(), 404);
        $articles = $this->paginate($request, $this->articles()->bylined()->whereIn('user_id', $ids));

        return view('author', ['author' => $user, 'articles' => $articles]);
    }

    /** Every section together, newest first. */
    public function latest(Request $request): View
    {
        return $this->listing($request, $this->articles(), 'Latest news', null, 'Every story in the order we published it, newest first. Times are Nigerian time.', extra: ['layout' => 'days']);
    }

    public function search(Request $request): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);
        $q = trim((string) ($data['q'] ?? ''));
        $newest = $request->query('sort') === 'new';

        $query = $this->articles();
        $ranked = ($q !== '' && mb_strlen($q) >= 2 && $this->searchIndex->enabled()) ? $this->searchIndex->search($q) : null;
        if ($q === '' || mb_strlen($q) < 2) {
            $query->whereRaw('1 = 0');
        } elseif ($ranked !== null) {
            // Meilisearch ranks; the database decides what may be shown (visible stories only) and keeps that order.
            if ($ranked === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('articles.id', $ranked)->when(! $newest, fn (Builder $b) => $b->reorder()
                    ->orderByRaw('CASE articles.id '.implode(' ', array_map(fn (int $id, int $rank) => 'WHEN '.$id.' THEN '.$rank, $ranked, array_keys($ranked))).' END'));
            }
        } elseif (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $query->whereFullText(['title', 'excerpt', 'body'], $q);
        } else {
            $like = '%'.AdminArticles::escapeLike($q).'%';
            $query->where(fn (Builder $b) => $b->where('title', 'like', $like)->orWhere('excerpt', 'like', $like)->orWhere('body', 'like', $like));
        }

        return view('listing', [
            'articles' => $this->paginate($request, $query, allowEmptyFirstPage: true, keep: $newest ? ['q', 'sort'] : ['q']),
            'newest' => $newest,
            'orders' => $ranked !== null, // the database knows no best match: it always answers newest first
            'title' => $q === '' ? 'Search' : 'Search results for “'.$q.'”',
            'description' => 'Search The Naija Mirror.',
            'category' => null,
            'noindex' => true,
            'isSearch' => true,
            'placement' => null,
        ]);
    }

    /** @param  array<string, mixed>  $extra  further view data (Igbo News: subsectionFilter, emptyText) */
    private function listing(Request $request, Builder $query, string $title, ?Category $category, ?string $description = null, int $thinUnder = 1, array $extra = []): View
    {
        $articles = $this->paginate($request, $query);

        return view('listing', $extra + [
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

    /**
     * One address per page; invalid or out-of-range pages are 404 (App\Support\ListingPaginator).
     *
     * @param  list<string>  $keep  query parameters kept in page links and canonicals
     */
    private function paginate(Request $request, Builder $query, bool $allowEmptyFirstPage = true, array $keep = []): LengthAwarePaginator
    {
        return ListingPaginator::for($request, $query, (int) config('site.per_page'), $keep, $allowEmptyFirstPage);
    }

    /** @return Builder<Article> */
    private function articles(): Builder
    {
        return TransferMirror::hideWhenOff(Article::query()->visible())->with(['category.parent', 'author', 'leadMedia', 'audio'])->orderByDesc('publish_at')->orderByDesc('id');
    }

    private function placement(string $key): ?AdPlacement
    {
        // Wrapped so that "no placement" is cached too (a bare null counts as a cache miss).
        return $this->cache->remember('placement:'.$key, fn () => ['p' => AdPlacement::query()->with('media')->where('key', $key)->where('enabled', true)->first()], 300, 3600)['p'];
    }
}
