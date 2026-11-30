<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\Category;
use App\Models\Media;
use App\Models\Tag;
use App\Services\AuditLogger;
use App\Services\Content\ContentRenderer;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Support\YouTube;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ArticleController
{
    public function __construct(
        private readonly ArticleWorkflow $workflow,
        private readonly ContentRenderer $renderer,
        private readonly AuditLogger $audit,
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
    ) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->canAccess('articles.library') || $user->canAccess('articles.create'), 403);

        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ArticleStatus::class)],
            'kind' => ['nullable', Rule::enum(ArticleKind::class)],
            'category' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:120'],
            'mine' => ['nullable', 'boolean'],
        ]);

        $articles = Article::query()->with(['category', 'author'])
            ->when(! $user->canAccess('articles.library') || ($filters['mine'] ?? false), fn ($q) => $q->where('user_id', $user->id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['kind'] ?? null, fn ($q, $k) => $q->where('kind', $k))
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
            ->when(filled($filters['q'] ?? null), fn ($q) => $q->where('title', 'like', '%'.self::escapeLike($filters['q']).'%'))
            ->latest('updated_at')
            ->paginate(25)->withQueryString();

        return view('admin.articles.index', [
            'articles' => $articles,
            'filters' => $filters,
            'categories' => Category::query()->orderBy('position')->get(),
            'canBulk' => $user->canAccess('articles.edit-any'),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Article::class);

        return $this->editor($request, new Article([
            'kind' => ArticleKind::Analysis, 'status' => ArticleStatus::Draft, 'indexable' => true, 'body_format' => 'markdown',
        ]));
    }

    public function edit(Request $request, Article $article): View
    {
        Gate::authorize('view', $article);

        return $this->editor($request, $article);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Article::class);
        $input = $this->validated($request, null) + ['tag_ids' => $this->resolveTagIds($request)];
        $article = $this->workflow->create($request->user(), $input);

        return redirect()->route('admin.edit', $article)->with('message', 'Article created.');
    }

    public function update(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('update', $article);
        $input = $this->validated($request, $article) + ['tag_ids' => $this->resolveTagIds($request)];
        $fresh = $this->workflow->update($request->user(), $article, $input, (int) $request->input('version'));

        return redirect()->route('admin.edit', $fresh)->with('message', 'Article saved (revision '.$fresh->revision.').');
    }

    public function review(Request $request, Article $article): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approved,changes_requested'],
            'note' => ['nullable', 'string', 'max:3000'],
            'version' => ['required', 'integer'],
        ]);
        $this->workflow->decide($request->user(), $article, $data['decision'], $data['note'] ?? null, (int) $data['version']);

        return back()->with('message', $data['decision'] === 'approved'
            ? 'Approved. This exact version can now be published by an editor.'
            : 'Changes requested. The article has returned to draft.');
    }

    public function preview(Article $article): View
    {
        Gate::authorize('view', $article);

        return $this->previewView($article, 'Private newsroom preview · not public');
    }

    /** Time-limited, signed link for reviewers outside the newsroom. Not available while embargoed. */
    public function share(Article $article): RedirectResponse
    {
        Gate::authorize('update', $article);
        if ($article->embargo_until?->isFuture()) {
            throw ValidationException::withMessages(['embargo_until' => 'Preview links cannot be shared while the article is under embargo.']);
        }

        $url = URL::temporarySignedRoute('preview.shared', now()->addHours(48), ['article' => $article->id, 'rev' => $article->revision]);
        $this->audit->record('article.preview_shared', $article, ['revision' => $article->revision, 'expires_hours' => 48]);

        return back()->with('message', 'Preview link (valid 48 hours, this revision only): '.$url);
    }

    public function revisions(Article $article): View
    {
        Gate::authorize('view', $article);
        $revisions = ArticleRevision::query()->with('user')->where('article_id', $article->id)->latest('id')->paginate(20);

        // Field-level change summary against the preceding snapshot.
        $previous = null;
        $changes = [];
        $ordered = ArticleRevision::query()->where('article_id', $article->id)->orderBy('id')->get(['id', 'snapshot']);
        foreach ($ordered as $rev) {
            $snap = $rev->snapshot ?? [];
            $changes[$rev->id] = $previous === null ? ['created'] : array_keys(array_filter(
                array_intersect_key($snap, array_flip(array_merge(Article::RESTORABLE_FIELDS, ['status', 'publish_at', 'embargo_until', 'featured', 'indexable']))),
                fn ($value, $key) => ($previous[$key] ?? null) != $value,
                ARRAY_FILTER_USE_BOTH,
            ));
            $previous = $snap;
        }

        return view('admin.articles.revisions', ['article' => $article, 'revisions' => $revisions, 'changes' => $changes]);
    }

    public function restore(Request $request, Article $article, ArticleRevision $revision): RedirectResponse
    {
        $data = $request->validate(['version' => ['required', 'integer']]);
        $fresh = $this->workflow->restore($request->user(), $article, $revision, (int) $data['version']);

        return redirect()->route('admin.edit', $fresh)->with('message', 'Content restored from revision '.$revision->revision.' as new revision '.$fresh->revision.'.');
    }

    public function renderPreview(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAccess('articles.create') || $request->user()->canAccess('articles.edit-any'), 403);
        $data = $request->validate(['body' => ['nullable', 'string', 'max:100000']]);

        return response()->json(['html' => $this->renderer->render((string) ($data['body'] ?? ''))]);
    }

    public function bulk(Request $request): RedirectResponse
    {
        Gate::authorize('articles.edit-any');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'action' => ['required', 'in:review,draft,archive,category'],
            'category_id' => ['required_if:action,category', 'nullable', 'integer', 'exists:categories,id'],
        ]);

        $done = 0;
        $failed = [];
        foreach (Article::query()->whereIn('id', $data['ids'])->get() as $article) {
            $input = $this->workflow->currentInput($article);
            match ($data['action']) {
                'review' => $input['status'] = ArticleStatus::Review->value,
                'draft' => $input['status'] = ArticleStatus::Draft->value,
                'archive' => $input['status'] = ArticleStatus::Archived->value,
                'category' => $input['category_id'] = (int) $data['category_id'],
            };
            try {
                $this->workflow->update($request->user(), $article, $input, $article->revision, 'bulk_'.$data['action']);
                $done++;
            } catch (ValidationException $e) {
                $failed[] = Str::limit($article->title, 40).': '.collect($e->errors())->flatten()->first();
            }
        }

        $message = $done.' article(s) updated.';
        if ($failed !== []) {
            $message .= ' Not changed: '.implode(' | ', array_slice($failed, 0, 5));
        }

        return back()->with('message', $message);
    }

    private function editor(Request $request, Article $article): View
    {
        $user = $request->user();
        $article->loadMissing(['tags', 'corrections', 'sourceRecords.verifier', 'approvals.user', 'factCheck.checker', 'liveUpdates.author', 'author', 'leadMedia']);

        $statuses = $user->canAccess('articles.edit-any')
            ? ArticleStatus::cases()
            : [ArticleStatus::Draft, ArticleStatus::Review];

        return view('admin.articles.edit', [
            'article' => $article,
            'categories' => Category::query()->with('parent')->orderBy('position')->get(),
            'statuses' => $statuses,
            'canEdit' => $article->exists ? $user->can('update', $article) : true,
            'canApprove' => $article->exists && $user->can('approve', $article),
            'canPublish' => $user->canAccess('articles.publish'),
            'approval' => $article->exists ? $this->workflow->validApprovalFor($article, $article->currentContentHash()) : null,
            'leadMedia' => Media::query()->where('status', Media::APPROVED)->latest()->limit(60)->get()
                ->when($article->leadMedia && ! $article->leadMedia->isPublic(), fn ($list) => $list->prepend($article->leadMedia)),
            'tagList' => $article->exists ? $article->tags->pluck('name')->implode(', ') : '',
        ]);
    }

    private function previewView(Article $article, string $banner): View
    {
        $article->load(['category.parent', 'author', 'tags', 'corrections', 'sourceRecords', 'liveUpdates.author', 'factCheck', 'leadMedia']);

        return view('article', [
            'article' => $article,
            'bodyHtml' => $this->renderer->renderArticle($article),
            'related' => collect(),
            'comments' => collect(),
            'schema' => [],
            'preview' => $banner,
            'commentsOpen' => false,
        ]);
    }

    private function validated(Request $request, ?Article $article): array
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'title' => ['required', 'string', 'max:200'],
            'excerpt' => ['required', 'string', 'max:500'],
            'body' => ['required', 'string', 'max:100000'],
            'body_format' => ['required', 'in:text,markdown'],
            'sources' => ['nullable', 'string', 'max:12000'],
            'kind' => ['required', Rule::enum(ArticleKind::class)],
            'status' => ['required', Rule::enum(ArticleStatus::class)],
            'publish_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'embargo_until' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'seo_description' => ['nullable', 'string', 'max:170'],
            'illustration' => ['nullable', Rule::in(Article::ILLUSTRATIONS)],
            // A cover may still be awaiting approval while the article is a draft (checked again before publication).
            // Unapproved covers: only the uploader's own, unless the user may approve media.
            'lead_media_id' => ['nullable', 'integer', Rule::exists('media', 'id')->where(function ($q) use ($request) {
                $q->where('status', Media::APPROVED)->orWhere(function ($staged) use ($request) {
                    $staged->where('status', Media::STAGING);
                    if (! $request->user()->canAccess('media.approve')) {
                        $staged->where('uploaded_by', $request->user()->id);
                    }
                });
            })],
            'video_url' => ['nullable', 'string', 'max:255'],
            'sponsor' => ['nullable', 'required_if:kind,sponsored', 'string', 'max:120'],
            'affiliate_links' => ['nullable', 'boolean'],
            'cover_file' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
            'cover_alt' => ['nullable', 'required_with:cover_file', 'string', 'max:300'],
            'cover_caption' => ['nullable', 'string', 'max:500'],
            'cover_credit' => ['nullable', 'required_with:cover_file', 'string', 'max:200'],
            'cover_license' => ['nullable', 'required_with:cover_file', 'string', 'max:200'],
            'tags' => ['nullable', 'string', 'max:500'],
            'version' => [$article ? 'required' : 'nullable', 'integer', 'min:1'],
        ]);

        // Disclosure data: a sponsor name only makes sense on sponsored content.
        $data['sponsor'] = ($data['kind'] ?? null) === 'sponsored' ? trim((string) ($data['sponsor'] ?? '')) : null;
        $data['affiliate_links'] = $request->boolean('affiliate_links');
        foreach (['publish_at', 'embargo_until'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data[$field], 'UTC') : null;
        }
        // Placement and distribution flags are editorial decisions: authors cannot change them.
        if ($request->user()->canAccess('articles.edit-any')) {
            $data['featured'] = $request->boolean('featured');
            $data['indexable'] = $request->boolean('indexable');
            $data['comments_enabled'] = $request->boolean('comments_enabled');
        } else {
            $data['featured'] = $article !== null && $article->featured;
            $data['indexable'] = $article === null || $article->indexable;
            $data['comments_enabled'] = $article !== null && $article->comments_enabled;
        }

        // Featured video: only genuine YouTube links, stored in one canonical form.
        if (filled($data['video_url'] ?? null)) {
            $videoId = YouTube::id($data['video_url']);
            if ($videoId === null) {
                throw ValidationException::withMessages(['video_url' => 'Enter a YouTube video link (youtube.com/watch?v=…, youtu.be/…, or a Shorts link).']);
            }
            $data['video_url'] = YouTube::canonical($videoId);
        } else {
            $data['video_url'] = null;
        }

        // Cover image uploaded from the editor: same pipeline as the media library (MIME sniffing, pixel
        // limit, malware scan, metadata stripped, derivatives). Editors' covers are approved at once when
        // they pass every check; authors' covers wait for an editor in the media library.
        if ($request->hasFile('cover_file')) {
            abort_unless($request->user()->canAccess('media.upload'), 403);
            $media = $this->ingestor->ingest($request->file('cover_file'), $request->user(), [
                'alt' => $data['cover_alt'], 'caption' => $data['cover_caption'] ?? null,
                'credit' => $data['cover_credit'], 'license' => $data['cover_license'],
            ]);
            if ($request->user()->canAccess('media.approve') && $media->canBeApproved()) {
                $this->publisher->approve($media, $request->user());
            }
            $data['lead_media_id'] = $media->id;
        }

        // Single-editor mode: an editor who chooses a complete, scanned library image as the cover approves
        // it by doing so, instead of making a separate trip to the media library.
        if (MediaPublisher::singleEditorApproves($request->user()) && filled($data['lead_media_id'] ?? null)) {
            $cover = Media::query()->find($data['lead_media_id']);
            if ($cover !== null && $cover->canBeApproved()) {
                $this->publisher->approve($cover, $request->user());
            }
        }

        $public = in_array($data['status'], ['published', 'scheduled'], true);
        if ($public && filled($data['lead_media_id'] ?? null)
            && ! Media::query()->whereKey($data['lead_media_id'])->where('status', Media::APPROVED)->exists()) {
            throw ValidationException::withMessages(['lead_media_id' => 'The cover image has not been approved yet. An editor can approve it in the media library, or save as draft/review for now.']);
        }

        // Public articles may only reference approved library images.
        if ($public && $data['body_format'] === 'markdown') {
            $ids = ContentRenderer::referencedMediaIds($data['body']);
            $approved = Media::query()->whereIn('id', $ids)->where('status', Media::APPROVED)->pluck('id')->all();
            $missing = array_diff($ids, $approved);
            if ($missing !== []) {
                throw ValidationException::withMessages(['body' => 'These images are not approved yet: media:'.implode(', media:', $missing).'.']);
            }
        }

        unset($data['tags'], $data['version'], $data['cover_file'], $data['cover_alt'], $data['cover_caption'], $data['cover_credit'], $data['cover_license']);

        return $data;
    }

    /**
     * Resolve the comma-separated tag field to ids (creating tags only for taxonomy managers).
     * The ids are saved by ArticleWorkflow so tag changes are part of the approved content.
     *
     * @return list<int>
     */
    private function resolveTagIds(Request $request): array
    {
        $names = collect(explode(',', (string) $request->input('tags')))
            ->map(fn ($n) => trim(preg_replace('/\s+/u', ' ', $n) ?? ''))
            ->filter(fn ($n) => $n !== '' && mb_strlen($n) <= 80)
            ->unique(fn ($n) => Str::slug($n))
            ->take(12);

        $canCreate = $request->user()->canAccess('taxonomy.manage');
        $ids = [];
        foreach ($names as $name) {
            $slug = Str::slug($name);
            if ($slug === '') {
                continue;
            }
            $tag = Tag::query()->where('slug', $slug)->first();
            if ($tag === null && $canCreate) {
                $tag = Tag::create(['name' => $name, 'slug' => $slug]);
            }
            if ($tag !== null) {
                $ids[] = (int) $tag->id;
            }
        }

        return $ids;
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
