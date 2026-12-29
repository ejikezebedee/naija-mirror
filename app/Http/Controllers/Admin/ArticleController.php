<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\Category;
use App\Models\Media;
use App\Models\PodcastAudio;
use App\Models\Tag;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Content\ContentRenderer;
use App\Services\Media\AudioIngestor;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Media\MediaIngestor;
use App\Services\Media\MediaPublisher;
use App\Services\Media\VideoLinks;
use App\Services\Seo\ArticleSeoInspector;
use App\Support\TransferMirror;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
    /** Cover credit and licence offered (and applied when left empty) in single-editor mode. */
    public const COVER_DEFAULT_CREDIT = 'The Naija Mirror';

    public const COVER_DEFAULT_LICENSE = 'Own photo';

    /** The cover image stored during the current save, kept selected if the save then fails. */
    private ?Media $storedCover = null;

    /** The podcast audio stored during the current save, kept selected if the save then fails. */
    private ?PodcastAudio $storedAudio = null;

    public function __construct(
        private readonly ArticleWorkflow $workflow,
        private readonly ContentRenderer $renderer,
        private readonly AuditLogger $audit,
        private readonly MediaIngestor $ingestor,
        private readonly MediaPublisher $publisher,
        private readonly AudioIngestor $audioIngestor,
        private readonly VideoLinks $videoLinks,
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
            'canBulk' => $user->canAccessAnywhere('articles.edit-any'),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Article::class);
        $podcast = $request->query('kind') === ArticleKind::Podcast->value;

        // "New podcast episode" opens the same one-page form with the type and the Podcast section chosen.
        return $this->editor($request, new Article([
            'kind' => $podcast ? ArticleKind::Podcast : ArticleKind::Analysis, 'status' => ArticleStatus::Draft, 'indexable' => true,
            'body_format' => 'markdown', 'category_id' => $podcast ? Category::query()->where('slug', 'podcast')->value('id') : null,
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
        $this->applyPublishAction($request);
        $article = $this->keepingCover($request, fn () => $this->workflow->create(
            $request->user(), $this->validated($request, null) + ['tag_ids' => $this->resolveTagIds($request)],
        ));

        return redirect()->route('admin.edit', $article)->with('message', self::savedMessage($article));
    }

    public function update(Request $request, Article $article): RedirectResponse
    {
        Gate::authorize('update', $article);
        $this->applyPublishAction($request);
        $fresh = $this->keepingCover($request, fn () => $this->workflow->update(
            $request->user(), $article, $this->withoutTransfer($request, $article) + $this->validated($request, $article) + ['tag_ids' => $this->resolveTagIds($request)], (int) $request->input('version'),
        ));

        return redirect()->route('admin.edit', $fresh)->with('message', self::savedMessage($fresh).' (Revision '.$fresh->revision.'.)');
    }

    /**
     * Staff may take the status of a transfer and its facts off a story, never write one: what says "Deal sealed" comes with
     * its proof. The format goes too when it is "Deal Sealed", which alone says the same.
     *
     * @return array<string, null>
     */
    private function withoutTransfer(Request $request, Article $article): array
    {
        if (! $request->boolean('remove_transfer') || $article->football_format === null) {
            return [];
        }

        return ['transfer_status' => null, 'transfer_deal' => null] + ($article->football_format === TransferMirror::SEALED ? ['football_format' => null] : []);
    }

    /**
     * The "Publish now" and "Save draft" buttons set the status themselves, so the one-page form needs no
     * trip to the status menu. Whether the user may publish is still decided by ArticleWorkflow.
     */
    private function applyPublishAction(Request $request): void
    {
        $status = match ($request->input('publish_action')) {
            'publish' => ArticleStatus::Published,
            'draft' => ArticleStatus::Draft,
            default => null,
        };
        if ($status !== null) {
            $request->merge(['status' => $status->value]);
        }
    }

    /** Plain confirmation of where the article now stands. */
    private static function savedMessage(Article $article): string
    {
        return match ($article->status) {
            ArticleStatus::Published => 'Published. The article is live on the site now.',
            ArticleStatus::Scheduled => 'Scheduled. The article goes live at '.$article->publish_at?->format('Y-m-d H:i').' UTC.',
            ArticleStatus::Draft => 'Saved as a draft. It is not public yet.',
            ArticleStatus::Review => 'Saved and sent for review. It is not public yet.',
            default => 'Article saved.',
        };
    }

    /**
     * Browsers cannot put a chosen file back into the form after an error. When a save fails, either keep the
     * cover that was already stored (it stays selected in "Choose from the library") or say plainly that the
     * file has to be chosen again.
     *
     * @template T
     *
     * @param  \Closure(): T  $save
     * @return T
     */
    private function keepingCover(Request $request, \Closure $save): mixed
    {
        try {
            return $save();
        } catch (ValidationException $e) {
            if (! $request->hasFile('cover_file') && ! $request->hasFile('audio_file')) {
                throw $e;
            }
            $errors = $e->errors();
            if ($request->hasFile('cover_file')) {
                if ($this->storedCover !== null) {
                    $errors['cover_kept'] = ['Your cover image is saved in the media library (#'.$this->storedCover->id.') and is still selected. You do not need to upload it again.'];
                } elseif (! array_key_exists('file', $errors) && ! array_key_exists('cover_file', $errors)) {
                    $errors['cover_file'] = ['Your cover image was not saved because of the problem above. After fixing it, choose the image file again, then save.'];
                }
            }
            if ($request->hasFile('audio_file')) {
                if ($this->storedAudio !== null) {
                    $errors['audio_kept'] = ['Your audio file is saved and still selected under “Episode audio”. You do not need to upload it again.'];
                } elseif (! array_key_exists('audio_file', $errors)) {
                    $errors['audio_file'] = ['Your audio file was not saved because of the problem above. After fixing it, choose the audio file again, then save.'];
                }
            }

            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Single-editor mode: cover details never block publication. Empty alt text becomes the headline, empty
     * credit and licence get the newsroom defaults (the form shows these prefilled, so they can be changed).
     * With independent approval on, the details stay required.
     *
     * @return array{alt: string, credit: string, license: string}|null
     */
    private static function coverDefaults(User $user, ?string $title): ?array
    {
        if (! MediaPublisher::singleEditorApproves($user)) {
            return null;
        }

        return ['alt' => Str::limit(trim((string) $title), 297), 'credit' => self::COVER_DEFAULT_CREDIT, 'license' => self::COVER_DEFAULT_LICENSE];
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
        abort_unless($request->user()->canAccess('articles.create') || $request->user()->canAccessAnywhere('articles.edit-any'), 403);
        $data = $request->validate(['body' => ['nullable', 'string', 'max:100000']]);

        return response()->json(['html' => $this->renderer->render((string) ($data['body'] ?? ''))]);
    }

    public function bulk(Request $request): RedirectResponse
    {
        // Section editors may run bulk actions too; ArticleWorkflow checks each story's section.
        abort_unless($request->user()->canAccessAnywhere('articles.edit-any'), 403);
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

    /** Takes a story off the site. It stays in the newsroom and can be brought back; its address answers "removed" (410). */
    public function remove(Request $request, Article $article): RedirectResponse
    {
        abort_unless($request->user()->canAccessFor('articles.edit-any', (int) $article->category_id), 403);
        if (! $article->status->isPublicState()) {
            return back()->with('message', 'That story is not on the site.');
        }
        $this->workflow->update($request->user(), $article, ['status' => ArticleStatus::Archived->value] + $this->workflow->currentInput($article), $article->revision, 'removed_from_site');

        return back()->with('message', 'Removed from the site: “'.$article->title.'”. You can bring it back at any time.');
    }

    /** Puts a removed story on the site again, with its own date. The normal rules for publishing apply. */
    public function bringBack(Request $request, Article $article): RedirectResponse
    {
        abort_unless($request->user()->canAccessFor('articles.edit-any', (int) $article->category_id), 403);
        if ($article->status !== ArticleStatus::Archived || $article->first_published_at === null) {
            return back()->with('message', 'That story was not removed from the site.');
        }
        $this->workflow->update($request->user(), $article, ['status' => ArticleStatus::Published->value] + $this->workflow->currentInput($article), $article->revision, 'brought_back');

        return back()->with('message', 'Back on the site: “'.$article->title.'”.');
    }

    private function editor(Request $request, Article $article): View
    {
        $user = $request->user();
        $article->loadMissing(['tags', 'corrections', 'sourceRecords.verifier', 'approvals.user', 'factCheck.checker', 'factCheck.saver', 'liveUpdates.author', 'author', 'leadMedia', 'audio']);
        // What staff chose, also when a paid post does not show it (Article::getLeadMediaAttribute).
        /** @var Media|null $cover */
        $cover = $article->getRelationValue('leadMedia');

        // Section editors get the full set for stories in (or new stories for) their desks' sections.
        $section = $article->category_id ? (int) $article->category_id : null;
        $editsAny = $article->exists ? $user->canAccessFor('articles.edit-any', $section) : $user->canAccessAnywhere('articles.edit-any');
        $publishes = $article->exists ? $user->canAccessFor('articles.publish', $section) : $user->canAccessAnywhere('articles.publish');
        $approves = $article->exists ? $user->canAccessFor('articles.approve', $section) : $user->canAccessAnywhere('articles.approve');
        $statuses = $editsAny
            ? ArticleStatus::cases()
            : [ArticleStatus::Draft, ArticleStatus::Review];

        return view('admin.articles.edit', [
            'article' => $article,
            'categories' => Category::query()->with('parent')->orderBy('position')->get(),
            'statuses' => $statuses,
            'canEdit' => $article->exists ? $user->can('update', $article) : true,
            'canApprove' => $article->exists && $user->can('approve', $article),
            'canPublish' => $publishes,
            'approval' => $article->exists ? $this->workflow->validApprovalFor($article, $article->currentContentHash()) : null,
            // The same images the form accepts as a cover (see validated()), so a staged image can be chosen
            // instead of being uploaded a second time.
            'leadMedia' => Media::query()->where(fn ($q) => self::constrainToCoverChoices($q, $user))->latest()->limit(60)->get()
                ->when($cover && ! $cover->isPublic(), fn ($list) => $list
                    ->reject(fn (Media $m) => $m->id === $cover?->id)->prepend($cover)),
            'cover' => $cover,
            'approvesOnSave' => MediaPublisher::singleEditorApproves($user),
            'coverDefaults' => self::coverDefaults($user, null),
            // "Publish now" is offered when the save would actually publish: single-editor mode for editors who
            // may approve, or a version that already has a valid approval. ArticleWorkflow decides either way.
            'canPublishNow' => $publishes && ! $article->status->isPublicState()
                && ((! config('newsroom.independent_approval') && $approves)
                    || ($article->exists && $this->workflow->validApprovalFor($article, $article->currentContentHash()) !== null)),
            'tagList' => $article->exists ? $article->tags->pluck('name')->implode(', ') : '',
            // Audio files the form accepts for an episode (see validated()), newest first.
            'audioChoices' => PodcastAudio::query()->where(fn ($q) => self::constrainToAudioChoices($q, $user))->latest('id')->limit(40)->get()
                ->when($article->audio !== null, fn ($list) => $list->reject(fn (PodcastAudio $a) => $a->id === $article->audio->id)->prepend($article->audio)),
            'audioChunkUrl' => route('admin.podcast-audio.chunk'),
            // Search advice for the saved version; it never holds or changes the story.
            'seoFindings' => $article->exists ? app(ArticleSeoInspector::class)->inspect($article) : [],
        ]);
    }

    private function previewView(Article $article, string $banner): View
    {
        $article->load(['category.parent', 'author', 'tags', 'corrections', 'sourceRecords', 'liveUpdates.author', 'factCheck', 'leadMedia', 'audio']);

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
        $this->storedCover = null;
        $this->storedAudio = null;
        $defaults = self::coverDefaults($request->user(), $request->input('title'));
        if ($defaults !== null && $request->hasFile('cover_file')) {
            $request->merge(array_filter([
                'cover_alt' => blank($request->input('cover_alt')) ? $defaults['alt'] : null,
                'cover_credit' => blank($request->input('cover_credit')) ? $defaults['credit'] : null,
                'cover_license' => blank($request->input('cover_license')) ? $defaults['license'] : null,
            ], fn ($value) => $value !== null && $value !== ''));
        }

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
            'members_until' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'seo_description' => ['nullable', 'string', 'max:170'],
            'slug' => ['nullable', 'string', 'max:120'],
            'illustration' => ['nullable', Rule::in(Article::ILLUSTRATIONS)],
            // A cover may still be awaiting approval while the article is a draft (checked again before publication).
            // Unapproved covers: only the uploader's own, unless the user may approve media.
            'lead_media_id' => ['nullable', 'integer', Rule::exists('media', 'id')->where(fn ($q) => self::constrainToCoverChoices($q, $request->user()))],
            'video_url' => ['nullable', 'string', 'max:500'],
            'sponsor' => ['nullable', 'required_if:kind,sponsored', 'string', 'max:120'],
            'affiliate_links' => ['nullable', 'boolean'],
            'cover_file' => ['nullable', 'file', 'max:'.config('media.max_upload_kb'), 'mimetypes:image/jpeg,image/png,image/webp'],
            'cover_alt' => ['nullable', 'required_with:cover_file', 'string', 'max:300'],
            'cover_caption' => ['nullable', 'string', 'max:500'],
            'cover_credit' => ['nullable', 'required_with:cover_file', 'string', 'max:200'],
            'cover_license' => ['nullable', 'required_with:cover_file', 'string', 'max:200'],
            'tags' => ['nullable', 'string', 'max:500'],
            'version' => [$article ? 'required' : 'nullable', 'integer', 'min:1'],
            // Podcast episodes. Large files arrive in parts (PodcastAudioController) and the form sends only
            // their audio_id; audio_file is the plain upload used when JavaScript is off.
            // Like covers: any file for editors who may approve media, otherwise own uploads (or the one already attached).
            'audio_id' => ['nullable', 'integer', Rule::exists('podcast_audios', 'id')->where(function ($q) use ($request, $article) {
                if (! $request->user()->canAccess('media.approve')) {
                    $q->where(fn ($own) => $own->where('uploaded_by', $request->user()->id)->orWhere('id', (int) $article?->audio_id));
                }
            })],
            'audio_file' => ['nullable', 'file', 'max:'.config('media.max_audio_kb')],
            'episode_number' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'season_number' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'explicit' => ['nullable', 'boolean'],
            // Where the story's copy came from (reader label: agency or partner copy).
            'provenance' => ['nullable', Rule::in(array_keys(Article::PROVENANCES))],
            'provenance_source' => ['nullable', 'required_if:provenance,'.Article::PROVENANCE_AGENCY, 'string', 'max:160'],
        ], [
            'provenance_source.required_if' => 'Name the news agency or partner the copy came from.',
            'title.required' => 'Write a headline.',
            'excerpt.required' => 'Write a short summary (the standfirst under the headline).',
            'body.required' => 'Write the article text.',
            'category_id.required' => 'Choose a section.',
            'category_id.exists' => 'Choose a section from the list.',
            'sponsor.required_if' => 'Sponsored content needs the sponsor\'s name.',
            'publish_at.date_format' => 'Enter the publication time as a date and time.',
            'embargo_until.date_format' => 'Enter the embargo time as a date and time.',
            'lead_media_id.exists' => 'That library image cannot be used as a cover. Choose another image or upload a file.',
            'cover_file.file' => 'The cover image did not arrive. Choose the file again.',
            'cover_file.uploaded' => 'The cover image did not upload (it may be too large: the limit is '.round(config('media.max_upload_kb') / 1024).' MB). Choose a smaller file.',
            'cover_file.max' => 'The cover image is too large: the limit is '.round(config('media.max_upload_kb') / 1024).' MB. Choose a smaller file.',
            'cover_file.mimetypes' => 'The cover image must be a JPEG, PNG or WebP picture.',
            'cover_alt.required_with' => 'Describe the cover image in a few words (alt text).',
            'cover_credit.required_with' => 'Say who took or owns the cover image (credit).',
            'cover_license.required_with' => 'Say what rights you have to use the cover image (licence).',
            'audio_id.exists' => 'That audio file cannot be used. Choose another one or upload the file again.',
            'audio_file.file' => 'The audio file did not arrive. Choose the file again.',
            'audio_file.uploaded' => 'The audio file did not upload. If it is large, keep JavaScript switched on in your browser (the page then sends it in small parts), or choose a smaller file.',
            'audio_file.max' => 'The audio file is too large: the limit is '.AudioIngestor::maxLabel().'. Export it at a lower quality (for example MP3 at 128 kbps) and try again.',
            'episode_number.integer' => 'The episode number must be a whole number.',
            'season_number.integer' => 'The season number must be a whole number.',
        ]);

        // Where the copy came from: unchanged when the form does not send the field; the partner name only for agency copy.
        if ($request->has('provenance')) {
            $data['provenance'] = filled($data['provenance'] ?? null) ? $data['provenance'] : null;
            $data['provenance_source'] = $data['provenance'] === Article::PROVENANCE_AGENCY ? trim((string) ($data['provenance_source'] ?? '')) : null;
        } else {
            unset($data['provenance'], $data['provenance_source']);
        }

        // Disclosure data: a sponsor name only makes sense on sponsored content.
        $data['sponsor'] = ($data['kind'] ?? null) === 'sponsored' ? trim((string) ($data['sponsor'] ?? '')) : null;
        $data['affiliate_links'] = $request->boolean('affiliate_links');
        // Podcast details only make sense on a podcast episode.
        if (($data['kind'] ?? null) === ArticleKind::Podcast->value) {
            $data['explicit'] = $request->boolean('explicit');
            $data['audio_id'] = filled($data['audio_id'] ?? null) ? (int) $data['audio_id'] : null;
            $data['episode_number'] = filled($data['episode_number'] ?? null) ? (int) $data['episode_number'] : null;
            $data['season_number'] = filled($data['season_number'] ?? null) ? (int) $data['season_number'] : null;
        } else {
            $data['explicit'] = false;
            $data['audio_id'] = $data['episode_number'] = $data['season_number'] = null;
        }
        foreach (['publish_at', 'embargo_until'] as $field) {
            $data[$field] = filled($data[$field] ?? null) ? Carbon::createFromFormat('Y-m-d\TH:i', $data[$field], 'UTC') : null;
        }
        // Placement and distribution flags are editorial decisions: authors cannot change them.
        if ($request->user()->canAccessFor('articles.edit-any', (int) ($data['category_id'] ?? $article?->category_id) ?: null)) {
            $data['featured'] = $request->boolean('featured');
            // Saving the editor with the box ticked renews the homepage lead (HomePage rule 5; ArticleWorkflow).
            $data['featured_renew'] = $data['featured'];
            $data['indexable'] = $request->boolean('indexable');
            $data['comments_enabled'] = $request->boolean('comments_enabled');
            $data['members_only'] = $request->boolean('members_only');
            $data['members_until'] = $data['members_only'] && filled($data['members_until'] ?? null)
                ? Carbon::createFromFormat('Y-m-d\TH:i', $data['members_until'], 'UTC') : null;
        } else {
            $data['featured'] = $article !== null && $article->featured;
            $data['indexable'] = $article === null || $article->indexable;
            $data['comments_enabled'] = $article !== null && $article->comments_enabled;
            $data['members_only'] = $article !== null && $article->members_only;
            $data['members_until'] = $article?->members_until;
        }

        // Featured video: only genuine YouTube or TikTok links (TikTok short links opened on the server), stored in one
        // canonical form (App\Support\VideoLink).
        if (filled($data['video_url'] ?? null)) {
            $data['video_url'] = $this->videoLinks->resolve((string) $data['video_url'])->url;
        } else {
            $data['video_url'] = null;
        }

        // Cover image uploaded from the editor: same pipeline as the media library (MIME sniffing, pixel
        // limit, malware scan, metadata stripped, derivatives). Editors' covers are approved at once when
        // they pass every check; authors' covers wait for an editor in the media library.
        if ($request->hasFile('cover_file')) {
            abort_unless($request->user()->canAccess('media.upload'), 403);
            $details = [
                'alt' => $data['cover_alt'], 'caption' => $data['cover_caption'] ?? null,
                'credit' => $data['cover_credit'], 'license' => $data['cover_license'],
            ];
            // The same file is already in the library: use that image rather than refusing the whole save.
            // Anything else (including someone else's staged image an author may not use) goes through
            // the ingestor, which still reports the duplicate.
            $existing = $this->ingestor->existingCopy($request->file('cover_file'));
            $media = $existing !== null && $this->mayUseAsCover($existing, $request->user())
                ? $this->completeStagedDetails($existing, $details, $request->user())
                : $this->ingestor->ingest($request->file('cover_file'), $request->user(), $details);
            if ($request->user()->canAccess('media.approve') && $media->canBeApproved()) {
                $this->publisher->approve($media, $request->user());
            }
            $data['lead_media_id'] = $media->id;
            // If anything later stops the save, the stored image stays selected in the form.
            $this->storedCover = $media;
            $request->merge(['lead_media_id' => (string) $media->id]);
        }

        // Single-editor mode: an editor who chooses a scanned library image as the cover approves it by doing
        // so, instead of making a separate trip to the media library. Missing details get the defaults.
        if ($defaults !== null && filled($data['lead_media_id'] ?? null)) {
            $cover = Media::query()->find($data['lead_media_id']);
            if ($cover !== null) {
                $this->completeStagedDetails($cover, $defaults + ['caption' => null], $request->user());
            }
            if ($cover !== null && $cover->canBeApproved()) {
                $this->publisher->approve($cover, $request->user());
            }
        }

        // Episode audio uploaded with the form itself (no JavaScript): same pipeline as the parts upload.
        if ($request->hasFile('audio_file') && $data['kind'] === ArticleKind::Podcast->value) {
            abort_unless($request->user()->canAccess('media.upload'), 403);
            $file = $request->file('audio_file');
            $audio = $this->audioIngestor->ingest((string) $file->getRealPath(), $file->getClientOriginalName(), $request->user());
            $data['audio_id'] = $audio->id;
            $this->storedAudio = $audio;
            $request->merge(['audio_id' => (string) $audio->id]);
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

        unset($data['tags'], $data['version'], $data['cover_file'], $data['cover_alt'], $data['cover_caption'], $data['cover_credit'], $data['cover_license'], $data['audio_file']);

        return $data;
    }

    /**
     * Images a user may choose as a cover: any approved image, plus staged images (still checked again before
     * publication). Staged images are limited to the user's own uploads unless they may approve media.
     *
     * @param  QueryBuilder|EloquentBuilder<Media>  $query
     */
    private static function constrainToCoverChoices(QueryBuilder|EloquentBuilder $query, User $user): void
    {
        $query->where('status', Media::APPROVED)->orWhere(function ($staged) use ($user) {
            $staged->where('status', Media::STAGING);
            if (! $user->canAccess('media.approve')) {
                $staged->where('uploaded_by', $user->id);
            }
        });
    }

    /**
     * Audio files a user may attach to an episode: their own uploads, or any upload for editors who may approve
     * media (single editor: the owner sees every file).
     *
     * @param  QueryBuilder|EloquentBuilder<PodcastAudio>  $query
     */
    private static function constrainToAudioChoices(QueryBuilder|EloquentBuilder $query, User $user): void
    {
        if (! $user->canAccess('media.approve')) {
            $query->where('uploaded_by', $user->id);
        }
    }

    private function mayUseAsCover(Media $media, User $user): bool
    {
        return $media->status === Media::APPROVED
            || ($media->status === Media::STAGING
                && ($user->canAccess('media.approve') || (int) $media->uploaded_by === (int) $user->id));
    }

    /**
     * A re-uploaded staged image takes the cover fields for any details it is still missing (never overwriting
     * what is there). Approved images are left as they are: their captions and credits are already public.
     *
     * @param  array{alt: string, caption: ?string, credit: string, license: string}  $details
     */
    private function completeStagedDetails(Media $media, array $details, User $user): Media
    {
        if ($media->status !== Media::STAGING) {
            return $media;
        }
        $missing = array_filter($details, fn ($value, $field) => filled($value) && blank($media->{$field}), ARRAY_FILTER_USE_BOTH);
        if ($missing !== []) {
            $media->update($missing);
            $this->audit->record('media.updated', $media, ['fields' => implode(',', array_keys($missing)), 'via' => 'article cover upload'], $user);
        }

        return $media;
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
