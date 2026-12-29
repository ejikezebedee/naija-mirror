<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Article;
use App\Models\BreakingAlert;
use App\Models\BudgetLine;
use App\Models\Category;
use App\Models\Election;
use App\Models\PublicCommitment;
use App\Models\PublicProject;
use App\Models\Tag;
use App\Models\User;
use App\Services\Newsroom\StaffPageText;
use App\Support\Podcast;
use App\Support\TransferMirror;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Public, read-only API v1 (Master plan § 24). Published material only; summaries and links, not full article
 * text (full-text syndication is a licensed product). Documented in /api/v1/openapi.json.
 */
class PublicApiController
{
    private const PER_PAGE = 20;

    public function articles(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'section' => ['nullable', 'string', 'max:100'],
            'topic' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', 'string', 'max:20'],
            'page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $query = TransferMirror::hideWhenOff(Article::query()->visible())->with(['category.parent', 'author', 'tags', 'leadMedia'])
            ->when($filters['section'] ?? null, function ($q, $slug) {
                $category = Category::query()->where('slug', $slug)->first();
                $ids = $category ? Category::query()->where('parent_id', $category->id)->pluck('id')->push($category->id)->all() : [0];
                $q->whereIn('category_id', $ids);
            })
            ->when($filters['topic'] ?? null, fn ($q, $slug) => $q->whereHas('tags', fn ($t) => $t->where('slug', $slug)))
            ->when($filters['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->orderByDesc('publish_at')->orderByDesc('id');

        return $this->paginated($query->paginate(self::PER_PAGE)->withQueryString(), fn (Article $a) => $this->articleData($a));
    }

    public function show(string $slug): JsonResponse
    {
        $article = Article::query()->visible()->where('slug', $slug)->with(['category.parent', 'author', 'tags', 'leadMedia'])->first();
        abort_if($article === null, 404);

        return $this->json(['data' => $this->articleData($article)]);
    }

    public function categories(): JsonResponse
    {
        $slugs = Category::query()->pluck('slug', 'id');

        return $this->json(['data' => Category::query()->orderBy('position')->get()
            ->reject(fn (Category $c) => TransferMirror::covers($c) && ! TransferMirror::enabled())
            ->map(fn (Category $c) => ['name' => $c->name, 'slug' => $c->slug, 'url' => $c->url(), 'parent' => $c->parent_id ? ($slugs[$c->parent_id] ?? null) : null])->values()]);
    }

    public function topics(): JsonResponse
    {
        return $this->json(app(\App\Services\ContentCache::class)->remember('api:topics', fn () => $this->topicData(), 300, 900));
    }

    private function topicData(): array
    {
        $counts = DB::table('article_tag')->join('articles', 'articles.id', '=', 'article_tag.article_id')
            ->whereIn('articles.id', TransferMirror::hideWhenOff(Article::query()->visible())->select('id'))
            ->groupBy('article_tag.tag_id')->selectRaw('article_tag.tag_id, COUNT(*) AS total')->pluck('total', 'tag_id');

        return ['data' => Tag::query()->whereIn('id', $counts->keys())->orderBy('name')->get()
            ->map(fn (Tag $t) => ['name' => $t->name, 'slug' => $t->slug, 'url' => $t->url(), 'stories' => (int) ($counts[$t->id] ?? 0)])->values()->all()];
    }

    public function authors(): JsonResponse
    {
        // One entry per public profile: an account merged into another profile (NewsroomByline) is listed as that profile.
        return $this->json(app(\App\Services\ContentCache::class)->remember('api:authors:v2', fn () => ['data' => User::query()->with('profileUser')
            ->whereIn('id', TransferMirror::hideWhenOff(Article::query()->visible())->bylined()->distinct()->pluck('user_id'))->whereNotNull('slug')->orderBy('id')->get()
            ->map(fn (User $u) => $u->publicProfile())->unique('id')->sortBy('name')
            ->map(fn (User $u) => ['name' => $u->name, 'slug' => $u->slug, 'job_title' => $u->job_title, 'url' => $u->publicUrl()])->values()->all()], 300, 900));
    }

    public function podcastEpisodes(Request $request): JsonResponse
    {
        $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:500']]);

        return $this->paginated(Podcast::episodes()->paginate(self::PER_PAGE)->withQueryString(), fn (Article $e) => $this->articleData($e) + [
            'audio' => $e->audio && ! \App\Support\Members::locks($e) ? ['url' => $e->audio->url(), 'type' => $e->audio->mime, 'duration_seconds' => $e->audio->duration_seconds, 'bytes' => $e->audio->size] : null,
            'episode' => $e->episode_number, 'season' => $e->season_number,
        ]);
    }

    public function breaking(): JsonResponse
    {
        return $this->json(['data' => array_map(fn (array $a) => ['headline' => $a['headline'], 'label' => $a['label'], ...self::staffUrl('url', $a['url']),
            'expires_at' => date(DATE_ATOM, $a['expires'])], BreakingAlert::stillShowing(BreakingAlert::forBar()))]);
    }

    public function elections(): JsonResponse
    {
        $countries = \App\Models\Country::query()->pluck('name', 'id');

        return $this->json(['data' => Election::query()->live()->orderByDesc('election_date')->limit(200)->get()
            ->map(fn (Election $e) => ['name' => $e->name, 'slug' => $e->slug, 'type' => $e->election_type, 'scope' => $e->scope,
                'date' => $e->election_date ? substr((string) $e->election_date, 0, 10) : null, 'country' => $countries[$e->country_id] ?? null,
                'url' => $e->url(), ...self::staffUrl('official_url', $e->official_url)])->values()]);
    }

    public function publicProjects(Request $request): JsonResponse
    {
        $filters = $request->validate(['sector' => ['nullable', 'string', 'max:30'], 'state' => ['nullable', 'string', 'max:40'], 'page' => ['nullable', 'integer', 'min:1', 'max:500']]);
        $query = PublicProject::query()->live()
            ->when($filters['sector'] ?? null, fn ($q, $v) => $q->where('sector', $v))
            ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
            ->orderBy('title');

        // Amounts are published only with the document that states them, as on the HTML pages (PublicProject::amountsVerified).
        return $this->paginated($query->paginate(self::PER_PAGE)->withQueryString(), fn (PublicProject $p) => [
            'title' => $p->title, 'slug' => $p->slug, 'url' => $p->url(), 'sector' => $p->sector, 'state' => $p->state, 'lga' => $p->lga,
            'agency' => $p->agency, 'contractor' => $p->contractor, 'status' => $p->project_status,
            'budget_ngn' => $p->amountsVerified() ? $p->budget_ngn : null, 'released_ngn' => $p->amountsVerified() ? $p->released_ngn : null,
            'spent_ngn' => $p->amountsVerified() ? $p->spent_ngn : null, ...self::staffUrl('amount_source_url', $p->amount_source_url),
            'expected_completion_on' => $p->expected_completion_on?->toDateString(), 'completed_on' => $p->completed_on?->toDateString(),
            ...self::staffUrl('official_url', $p->official_url), 'verified_at' => $p->verified_at?->toAtomString(),
        ]);
    }

    public function promises(): JsonResponse
    {
        return $this->json(['data' => PublicCommitment::query()->live()->with('figure')->orderByDesc('made_on')->limit(500)->get()
            ->map(fn (PublicCommitment $p) => ['title' => $p->title, 'slug' => $p->slug, 'url' => $p->url(), 'made_by' => $p->who(),
                'made_on' => $p->made_on?->toDateString(), 'deadline_on' => $p->deadline_on?->toDateString(), 'sector' => $p->sector,
                'state' => $p->state, 'assessment' => $p->commitment_status, ...self::staffUrl('official_url', $p->official_url)])->values()]);
    }

    public function budgets(Request $request): JsonResponse
    {
        $filters = $request->validate(['year' => ['nullable', 'integer', 'min:1999', 'max:2100'], 'state' => ['nullable', 'string', 'max:40']]);

        return $this->json(['data' => BudgetLine::query()->live()
            ->when($filters['year'] ?? null, fn ($q, $v) => $q->where('fiscal_year', $v))
            ->when($filters['state'] ?? null, fn ($q, $v) => $q->where('state', $v))
            ->orderByDesc('fiscal_year')->limit(1000)->get()
            ->map(fn (BudgetLine $b) => ['title' => $b->title, 'year' => $b->fiscal_year, 'government' => $b->state, 'sector' => $b->sector, 'agency' => $b->agency,
                'approved_ngn' => $b->approved_ngn, 'released_ngn' => $b->released_ngn, 'spent_ngn' => $b->spent_ngn, ...self::staffUrl('official_url', $b->official_url)])->values()]);
    }

    public function openapi(): JsonResponse
    {
        return $this->json(json_decode((string) file_get_contents(resource_path('api/openapi-v1.json')), true) + ['servers' => [['url' => url('/api/v1')]]]);
    }

    /**
     * An address staff typed for a record, as the HTML pages show it (MV-10, StaffPageText::mayLink): given when the
     * site's list allows it; a movement's website, one marked as a movement's on any story, or the page of a source a
     * story shows unlinked is null with "<field>_withheld": true, so it can be told apart from a missing address.
     *
     * @return array<string, string|bool|null>
     */
    private static function staffUrl(string $field, ?string $url): array
    {
        $url = filled($url) ? (string) $url : null;
        $withheld = $url !== null && ! StaffPageText::mayLink($url);

        return [$field => $withheld ? null : $url, $field.'_withheld' => $withheld];
    }

    /** Summary fields only: full text stays on the site (syndication is licensed). */
    private function articleData(Article $a): array
    {
        return [
            'id' => $a->id,
            'slug' => $a->slug,
            'url' => $a->url(),
            'title' => $a->titleWithSign(),
            'summary' => $a->excerpt,
            'kind' => $a->kind->value,
            'section' => ['name' => $a->category->name, 'slug' => $a->category->slug, 'url' => $a->category->url()],
            'topics' => $a->tags->map(fn (Tag $t) => ['name' => $t->name, 'slug' => $t->slug])->values(),
            'author' => $a->isSponsored() ? ['name' => (string) $a->sponsor, 'url' => null] : ['name' => $a->author->publicProfile()->name, 'url' => $a->author->publicProfile()->slug ? $a->author->publicUrl() : null],
            'image' => $a->ownImageUrl(),
            'published_at' => $a->publish_at?->toAtomString(),
            'updated_at' => $a->content_updated_at?->toAtomString(),
        ];
    }

    private function paginated(LengthAwarePaginator $page, callable $map): JsonResponse
    {
        return $this->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            'links' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
        ]);
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload, 200, [
            'Cache-Control' => 'public, max-age=60',
            'Access-Control-Allow-Origin' => '*',
            'X-Robots-Tag' => 'noindex',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
