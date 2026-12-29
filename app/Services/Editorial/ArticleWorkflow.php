<?php

namespace App\Services\Editorial;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Enums\Role;
use App\Jobs\SyncArticleSearch;
use App\Models\Article;
use App\Models\ArticleApproval;
use App\Models\ArticleRevision;
use App\Models\Category;
use App\Models\FactCheck;
use App\Models\Media;
use App\Models\PodcastAudio;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
use App\Services\NewsroomNotifier;
use App\Support\ArticleSlug;
use App\Support\TransferMirror;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The single write path for articles. Enforces role rules, explicit approval bound to
 * the exact reviewed content, embargoes, fact-check sign-off, and optimistic concurrency
 * (atomic compare-and-swap on `revision`, which behaves identically on SQLite and MySQL).
 */
class ArticleWorkflow
{
    /** Editable attributes accepted from forms. */
    public const INPUT_FIELDS = [
        'category_id', 'title', 'excerpt', 'body', 'body_format', 'sources', 'kind', 'status', 'publish_at',
        'embargo_until', 'seo_title', 'seo_description', 'illustration', 'lead_media_id', 'featured', 'indexable',
        'comments_enabled', 'video_url', 'sponsor', 'affiliate_links', 'audio_id', 'episode_number', 'season_number',
        'explicit', 'provenance', 'provenance_source', 'members_only', 'members_until',
        ...TransferMirror::FIELDS,
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ContentCache $cache,
        private readonly ContentRenderer $renderer,
    ) {}

    /** Set by assertTransition when a single-editor-mode publication needs its approval recorded. */
    private bool $directApproval = false;

    public function create(User $actor, array $input): Article
    {
        Gate::forUser($actor)->authorize('create', Article::class);
        $this->directApproval = false;

        // Everything the automated newsroom writes carries the AI flag, set here so it is part of what is approved.
        $aiFlag = $actor->role === Role::AiDesk ? ['ai_generated' => true] : [];
        $candidate = new Article(['user_id' => $actor->id] + $aiFlag + $this->only($input));
        $status = $candidate->status;
        $tagIds = $this->tagIds($input);
        $this->assertTransition($actor, null, $candidate, true, $candidate->currentContentHash($tagIds ?? []));

        $attributes = $this->only($input) + $aiFlag + [
            'user_id' => $actor->id,
            'slug' => $this->slugFor($input['slug'] ?? null, $candidate->title, null),
            'revision' => 1,
            'content_updated_at' => now(),
            'word_count' => $this->wordCount($candidate),
        ];
        $attributes = array_merge($attributes, $this->scheduleFields(null, $candidate, $status));
        if ($candidate->featured && $this->choosesLead($actor)) {
            $attributes['featured_at'] = now();
        }

        $save = fn (array $attributes) => DB::transaction(function () use ($actor, $attributes, $tagIds) {
            $article = Article::create($attributes);
            SyncArticleSearch::forArticle($article->id);
            if ($tagIds !== null) {
                $article->tags()->sync($tagIds);
            }
            $this->snapshot($actor, $article, 'created');
            $this->audit->record('article.created', $article, ['status' => $article->status->value], $actor);
            $this->recordDirectApproval($actor, $article);

            return $article;
        });

        try {
            $article = $save($attributes);
        } catch (UniqueConstraintViolationException $e) {
            // Another story took the same address at the same moment.
            if (filled($input['slug'] ?? null)) {
                throw ValidationException::withMessages(['slug' => 'That web address was just taken by another story. Choose a different one.']);
            }
            $attributes['slug'] = ArticleSlug::fromTitle($candidate->title).'-'.Str::lower(Str::random(4));
            $article = $save($attributes);
        }

        if ($article->status->isPublicState()) {
            $this->cache->bump();
        }
        if ($article->status === ArticleStatus::Review) {
            app(NewsroomNotifier::class)->reviewRequested($article, $actor);
        }

        return $article;
    }

    /**
     * The checks create() makes before it saves (who may create, publish or approve in this section, embargoes and the
     * other editorial rules), without saving or recording anything. A screen calls it to refuse a story before it does
     * slow or lasting work: "Post a video" copies the video's picture into the library only after this passes, so a
     * refused story leaves no image behind. create() still makes every check itself.
     *
     * @throws ValidationException|AuthorizationException
     */
    public function assertMayCreate(User $actor, array $input): void
    {
        Gate::forUser($actor)->authorize('create', Article::class);
        $aiFlag = $actor->role === Role::AiDesk ? ['ai_generated' => true] : [];
        $candidate = new Article(['user_id' => $actor->id] + $aiFlag + $this->only($input));
        try {
            $this->assertTransition($actor, null, $candidate, true, $candidate->currentContentHash($this->tagIds($input) ?? []));
        } finally {
            $this->directApproval = false;
        }
    }

    public function update(User $actor, Article $article, array $input, int $expectedRevision, string $event = 'updated'): Article
    {
        $this->refuseAiDeskOnHumanStory($actor, $article);
        $this->refuseAiDeskAfterStaffEdit($actor, $article);
        Gate::forUser($actor)->authorize('update', $article);
        $this->directApproval = false;

        $input = $this->withoutFootballElsewhere($article, $input);
        $candidate = (clone $article)->fill($this->only($input));
        $tagIds = $this->tagIds($input);
        $candidateHash = $candidate->currentContentHash($tagIds);
        $contentChanged = $candidateHash !== $article->currentContentHash();
        $this->assertTransition($actor, $article, $candidate, $contentChanged, $candidateHash);

        $changes = [];
        foreach ($this->only($input) as $field => $value) {
            $changes[$field] = $candidate->getAttributes()[$field] ?? $value;
        }
        $changes = array_merge($changes, $this->scheduleFields($article, $candidate, $candidate->status));
        // The homepage lead's 24 hours (HomePage rule 5) start when a person turns "featured" on, or saves the story
        // again from the editor with it ticked (featured_renew). Bulk actions, AI re-saves and corrections do not renew it.
        if ($candidate->featured && $this->choosesLead($actor) && (! $article->featured || ! empty($input['featured_renew']))) {
            $changes['featured_at'] = now();
        }
        // Someone who edits other people's stories only on their desks may not move such a story to a section
        // outside those desks (it would land on another desk without its editors deciding).
        if ((int) $candidate->category_id !== (int) $article->category_id && (int) $article->user_id !== (int) $actor->id
            && ! $actor->canAccess('articles.edit-any')
            && ! $actor->canAccessFor('articles.edit-any', $candidate->category_id ? (int) $candidate->category_id : null)) {
            throw ValidationException::withMessages(['category_id' => 'You can move a colleague\'s story only between the sections of your desks.']);
        }
        $newSlug = filled($input['slug'] ?? null) ? $this->slugFor($input['slug'], $candidate->title, $article) : $article->slug;
        if ($newSlug !== $article->slug) {
            if ($article->status->isPublicState() && ! $actor->canAccessFor('articles.publish', $article->category_id ? (int) $article->category_id : null)) {
                throw ValidationException::withMessages(['slug' => 'Only an editor can change the web address of a published story.']);
            }
            $changes['slug'] = $newSlug;
        }
        if ($contentChanged) {
            $changes['content_updated_at'] = now();
            $changes['word_count'] = $this->wordCount($candidate);
        }

        try {
            $fresh = $this->compareAndSwap($article, $expectedRevision, $changes);
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages(['slug' => 'That web address was just taken by another story. Choose a different one.']);
        }

        DB::transaction(function () use ($actor, $article, $fresh, $event, $tagIds) {
            if ($tagIds !== null) {
                $fresh->tags()->sync($tagIds);
            }
            if ($fresh->slug !== $article->slug) {
                $this->rememberOldSlug($actor, $fresh, $article->slug);
            }
            $this->snapshot($actor, $fresh, $event);
            $context = ['revision' => $fresh->revision];
            if ($article->status !== $fresh->status) {
                $context += ['from' => $article->status->value, 'to' => $fresh->status->value];
            }
            foreach (TransferMirror::FIELDS as $field) {
                if ($article->getAttribute($field) !== $fresh->getAttribute($field)) {
                    $context[$field] = ($article->getAttribute($field) ?? 'none').' => '.($fresh->getAttribute($field) ?? 'none');
                }
            }
            $this->audit->record('article.'.$event, $fresh, $context, $actor);
            $this->recordDirectApproval($actor, $fresh);
        });

        if ($article->status->isPublicState() || $fresh->status->isPublicState()) {
            $this->cache->bump();
        }
        if ($fresh->status === ArticleStatus::Review && $article->status !== ArticleStatus::Review) {
            app(NewsroomNotifier::class)->reviewRequested($fresh, $actor);
        }

        return $fresh;
    }

    /** Record an approval or a change request for the content exactly as it stands. */
    public function decide(User $actor, Article $article, string $decision, ?string $note, int $expectedRevision): ArticleApproval
    {
        $this->refuseAiDeskOnHumanStory($actor, $article);
        Gate::forUser($actor)->authorize('approve', $article);

        if ($article->revision !== $expectedRevision) {
            throw $this->conflict();
        }
        if (! in_array($decision, [ArticleApproval::APPROVED, ArticleApproval::CHANGES_REQUESTED], true)) {
            throw ValidationException::withMessages(['decision' => 'Unknown review decision.']);
        }
        if ($decision === ArticleApproval::CHANGES_REQUESTED && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Explain what needs to change.']);
        }
        if ($decision === ArticleApproval::APPROVED && config('newsroom.independent_approval')
            && in_array((int) $actor->id, $this->contentContributors($article), true)) {
            throw ValidationException::withMessages(['decision' => 'You changed this content since it was last approved, so another editor must approve it.']);
        }

        // Every decision bumps the revision, so any form opened before it must be reloaded.
        $newStatus = $decision === ArticleApproval::CHANGES_REQUESTED && $article->status === ArticleStatus::Review
            ? ['status' => ArticleStatus::Draft->value] : [];
        $this->compareAndSwap($article, $expectedRevision, $newStatus);

        $approval = DB::transaction(function () use ($actor, $article, $decision, $note) {
            $approval = ArticleApproval::create([
                'article_id' => $article->id,
                'user_id' => $actor->id,
                'content_hash' => $article->currentContentHash(),
                'decision' => $decision,
                'note' => $note,
            ]);
            $this->audit->record('article.'.($decision === ArticleApproval::APPROVED ? 'approved' : 'changes_requested'), $article, ['revision' => $article->revision], $actor);
            app(NewsroomNotifier::class)->reviewDecided($article, $actor, $decision === ArticleApproval::APPROVED);

            return $approval;
        });

        return $approval;
    }

    /** Roll back reader-facing content to an earlier snapshot, as a new revision. */
    public function restore(User $actor, Article $article, ArticleRevision $revision, int $expectedRevision): Article
    {
        $this->refuseAiDeskOnHumanStory($actor, $article);
        abort_unless((int) $revision->article_id === (int) $article->id, 404);

        $snapshot = $revision->snapshot ?? [];
        $input = $this->currentInput($article);
        // The words come back, how far the transfer is does not: that is what the newsroom knows now, with its proof.
        foreach (array_diff(Article::RESTORABLE_FIELDS, TransferMirror::FIELDS) as $field) {
            if (array_key_exists($field, $snapshot)) {
                $input[$field] = $snapshot[$field];
            }
        }

        return $this->update($actor, $article, $input, $expectedRevision, 'restored');
    }

    /** Normalise stored status for scheduled articles that are now due (visibility itself is request-time). */
    public function publishDue(): int
    {
        $count = 0;
        Article::query()->where('status', ArticleStatus::Scheduled->value)->visible()->each(function (Article $article) use (&$count) {
            $affected = Article::query()->whereKey($article->id)->where('revision', $article->revision)
                ->update(['status' => ArticleStatus::Published->value, 'revision' => DB::raw('revision + 1')]);
            if ($affected === 1) {
                $count++;
                SyncArticleSearch::forArticle($article->id);
                $fresh = $article->fresh();
                $this->snapshot(null, $fresh, 'auto_published');
                $this->audit->record('article.auto_published', $fresh, ['revision' => $fresh->revision]);
            }
        });

        if ($count > 0) {
            $this->cache->bump();
        }

        return $count;
    }

    /** Single-editor mode: the editor's publication is their approval of this exact version. */
    private function recordDirectApproval(User $actor, Article $article): void
    {
        if (! $this->directApproval) {
            return;
        }
        $this->directApproval = false;
        ArticleApproval::create([
            'article_id' => $article->id,
            'user_id' => $actor->id,
            'content_hash' => $article->currentContentHash(),
            'decision' => ArticleApproval::APPROVED,
            'note' => 'Approved and published directly (single-editor mode).',
        ]);
        $this->audit->record('article.approved', $article, ['revision' => $article->revision, 'direct' => 'single-editor mode'], $actor);
    }

    /**
     * The article's web address: what the editor typed (normalised), or a short one made from the headline
     * for a new article. A slug used now or earlier by another article is refused, so an old link never
     * lands on a different story.
     */
    private function slugFor(?string $typed, ?string $title, ?Article $article): string
    {
        if (blank($typed)) {
            return $article->slug ?? ArticleSlug::uniqueFor($title);
        }
        $slug = ArticleSlug::normalise($typed);
        if ($slug === '') {
            throw ValidationException::withMessages(['slug' => 'Use letters, numbers and dashes for the web address.']);
        }
        if ($slug !== $article?->slug && ! ArticleSlug::isFree($slug, $article?->id)) {
            throw ValidationException::withMessages(['slug' => 'That web address is already used by another story. Choose a different one.']);
        }

        return $slug;
    }

    /** Keep the previous address so links to it forward (301) to the new one. */
    private function rememberOldSlug(User $actor, Article $article, string $oldSlug): void
    {
        DB::table('article_slug_history')->where('article_id', $article->id)->where('slug', $article->slug)->delete();
        DB::table('article_slug_history')->insertOrIgnore(['article_id' => $article->id, 'slug' => $oldSlug, 'created_at' => now()]);
        $this->audit->record('article.slug_changed', $article, ['from' => $oldSlug, 'to' => $article->slug], $actor);
    }

    /** Current editable values, used to merge partial changes (bulk actions, restore). */
    public function currentInput(Article $article): array
    {
        $input = [];
        foreach (self::INPUT_FIELDS as $field) {
            $value = $article->getAttribute($field);
            $input[$field] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $input;
    }

    public function validApprovalFor(Article $article, string $contentHash): ?ArticleApproval
    {
        $latest = ArticleApproval::query()
            ->where('article_id', $article->id)
            ->where('content_hash', $contentHash)
            ->latest('id')
            ->first();

        if ($latest === null || $latest->decision !== ArticleApproval::APPROVED) {
            return null;
        }
        if (config('newsroom.independent_approval') && in_array((int) $latest->user_id, $this->contentContributors($article, $latest), true)) {
            return null;
        }

        return $latest;
    }

    /**
     * Everyone who wrote the content under review: the author, plus anyone whose revision
     * changed the content fields since the previous approved version (before $before, if given).
     *
     * @return list<int>
     */
    public function contentContributors(Article $article, ?ArticleApproval $before = null): array
    {
        $since = ArticleApproval::query()->where('article_id', $article->id)->where('decision', ArticleApproval::APPROVED)
            ->when($before, fn ($q) => $q->where('id', '<', $before->id))
            ->latest('id')->value('created_at');

        $contributors = [(int) $article->user_id];
        $previousHash = null;
        $revisions = ArticleRevision::query()->where('article_id', $article->id)
            ->when($before, fn ($q) => $q->where('created_at', '<=', $before->created_at))
            ->orderBy('id')->get(['user_id', 'snapshot', 'created_at']);
        foreach ($revisions as $revision) {
            $hash = $revision->snapshot['_content_hash'] ?? Article::fieldsHash($revision->snapshot ?? []);
            if ($hash !== $previousHash && ($since === null || $revision->created_at->gte($since))) {
                $contributors[] = (int) $revision->user_id;
            }
            $previousHash = $hash;
        }

        return array_values(array_unique($contributors));
    }

    /** @return list<int>|null tag ids supplied with the input, or null when tags are not being changed */
    private function tagIds(array $input): ?array
    {
        if (! array_key_exists('tag_ids', $input) || ! is_array($input['tag_ids'])) {
            return null;
        }

        return array_values(array_unique(array_map('intval', $input['tag_ids'])));
    }

    private function assertTransition(User $actor, ?Article $original, Article $candidate, bool $contentChanged, string $candidateHash): void
    {
        $to = $candidate->status;
        $from = $original?->status;
        $errors = [];

        // Section editors and multimedia producers hold these rights only for their desks' sections.
        $section = $candidate->category_id ? (int) $candidate->category_id : null;
        if (! $this->holds($actor, 'articles.edit-any', $section, $original) && ! in_array($to, [ArticleStatus::Draft, ArticleStatus::Review], true)) {
            $errors['status'] = 'Authors can save drafts or submit for review. An editor publishes.';
        }

        if ($to === ArticleStatus::Archived && ! $this->holds($actor, 'articles.edit-any', $section, $original)) {
            $errors['status'] = 'Only editors can archive articles.';
        }

        // Paid content is always labelled with who paid for it (App\Support\Disclosure), whichever screen or API wrote
        // it; and the automated newsroom never writes paid content.
        if ($candidate->kind === ArticleKind::Sponsored && blank($candidate->sponsor)) {
            $errors['sponsor'] = 'Sponsored content needs the sponsor\'s name; readers are always told who paid for it.';
        }
        if ($candidate->kind === ArticleKind::Sponsored && $actor->role === Role::AiDesk) {
            $errors['kind'] = 'The automated newsroom does not write sponsored content.';
        }
        if ($candidate->kind === ArticleKind::Sponsored) {
            // What the paid post had already may stay: readers do not see it (Media::forSaleOnly), and staff can still
            // correct or archive the post.
            $chosen = function (?Article $a): array {
                preg_match_all('/\bmedia:(\d+)/', (string) $a?->body, $m);

                return ['lead_media_id' => array_map(intval(...), array_filter([$a?->lead_media_id])), 'body' => array_map(intval(...), $m[1])];
            };
            $had = $original?->kind === ArticleKind::Sponsored ? array_merge(...array_values($chosen($original))) : [];
            foreach ($chosen($candidate) as $field => $ids) {
                $ids = array_diff($ids, $had);
                if ($ids !== [] && Media::query()->whereKey($ids)->get()->contains(fn (Media $photo) => $photo->isNewsOnly())) {
                    $errors[$field] = Media::NEWS_ONLY;
                }
            }
        }
        // Transfer Mirror: the same rules as for the automated newsroom's package, whoever writes.
        if (array_filter(array_intersect_key($candidate->getAttributes(), array_flip(TransferMirror::FIELDS))) !== []) {
            $deal = $candidate->transfer_deal;
            $facts = $deal === null ? null : json_decode($deal, true);
            $errors += TransferMirror::problems(Category::query()->whereKey($candidate->category_id)->value('slug'), $candidate->football_format, $candidate->transfer_status,
                $deal === null || is_array($facts) ? $facts : ['?' => $deal]);
            // "Deal sealed" and "Deal collapsed" come through the newsroom's gates, with their proof. A person may take them off.
            $now = $candidate->only(TransferMirror::FIELDS);
            if ($actor->role !== Role::AiDesk && in_array(TransferMirror::sign($candidate->football_format, $candidate->transfer_status), TransferMirror::FINISHED, true)
                && $now !== $original?->only(TransferMirror::FIELDS)) {
                $errors += ['transfer_status' => 'The end of a transfer and its facts come from the newsroom only with its proof. You can take them off the story, not write them.'];
            }
        }

        if ($to->isPublicState()) {
            if (! $this->holds($actor, 'articles.publish', $section, $original)) {
                $errors['status'] = $actor->role->canOnDesk('articles.publish')
                    ? 'You can publish only in the sections of your desks. Submit it for review, or choose one of your sections.'
                    : 'You do not have permission to publish.';
            }

            $alreadyPublic = $from?->isPublicState() ?? false;
            $alreadySeen = $original?->isVisible() ?? false;
            $needsApproval = ! $alreadyPublic
                || ($contentChanged && (! $alreadySeen || config('newsroom.approval_for_published_edits')));

            if ($needsApproval) {
                $approved = $original !== null && $this->validApprovalFor($original, $candidateHash) !== null;
                // Single-editor mode: an editor who may approve publishes directly; the approval is recorded
                // for this exact version (recordDirectApproval) so the trail still shows who approved what.
                if (! $approved && ! config('newsroom.independent_approval') && $this->holds($actor, 'articles.approve', $section, $original)) {
                    $this->directApproval = true;
                    $approved = true;
                }
                if (! $approved) {
                    $errors['status'] = $original === null
                        ? 'New articles must be reviewed before publication. Save as draft or submit for review.'
                        : 'This exact version has not been approved by another editor. Request a review, or publish the approved version without changes.';
                }
            }

            // The cover must be an approved library image (this rule used to live only in the editing form).
            $coverChanged = $original === null || ! ($from?->isPublicState() ?? false) || (int) $original->lead_media_id !== (int) $candidate->lead_media_id;
            if ($candidate->lead_media_id !== null && $coverChanged
                && ! Media::query()->whereKey($candidate->lead_media_id)->where('status', Media::APPROVED)->exists()) {
                $errors['lead_media_id'] = 'The cover image has not been approved yet. An editor can approve it in the media library, or save as draft/review for now.';
            }

            if ($candidate->kind === ArticleKind::FactCheck) {
                $check = $original?->factCheck;
                if ($check === null || ! $check->isSignedOff()) {
                    $errors['kind'] = 'A fact check needs a completed, signed-off verdict before publication.';
                } elseif ((! $alreadyPublic || $check->saved_by !== null)
                    && ((int) $check->checked_by === (int) $original->user_id
                        || ($check->saved_by !== null && (int) $check->saved_by === (int) $check->checked_by))) {
                    // A second person (SEC-M2): a row written around signOffFactCheck is refused here too. A verdict
                    // signed before this rule (no saved_by) on a story that is already public keeps working, so the
                    // story stays editable (PR88-1); it is checked again if the story is ever published anew.
                    $errors['kind'] = 'The verdict must be signed off by someone other than the person who saved it and the story\'s author. Save it again and ask a colleague to sign it off.';
                }
            }

            // A podcast episode is its audio: it cannot go public without a stored, scanned audio file.
            if ($candidate->kind === ArticleKind::Podcast
                && ($candidate->audio_id === null || ! PodcastAudio::query()->whereKey($candidate->audio_id)->exists())) {
                $errors['audio_file'] = 'A podcast episode needs its audio file before it can be published. Choose the MP3 or M4A file under “Episode audio”, then publish.';
            }

            if ($to === ArticleStatus::Scheduled && $candidate->publish_at === null) {
                $errors['publish_at'] = 'Choose a publication time for a scheduled article.';
            }

            $embargo = $candidate->embargo_until;
            if ($embargo !== null && $embargo->isFuture()) {
                if ($to === ArticleStatus::Published && ! $alreadySeen) {
                    $errors['embargo_until'] = 'The embargo has not lifted. Schedule the article for the embargo time or later.';
                }
                if ($to === ArticleStatus::Scheduled && $candidate->publish_at !== null && $candidate->publish_at->lt($embargo)) {
                    $errors['publish_at'] = 'The publication time is before the embargo lifts.';
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** publish_at / first_published_at / archived_at consequences of a status. */
    private function scheduleFields(?Article $original, Article $candidate, ArticleStatus $status): array
    {
        $fields = [];
        $publishAt = $candidate->publish_at;

        if ($status === ArticleStatus::Published) {
            // Preserve the original publication time when the article is already public, or was before it was removed:
            // an old story must not come back as news of today.
            $back = $original?->status === ArticleStatus::Archived && $original->first_published_at !== null && $original->publish_at?->isPast();
            $publishAt = ($original !== null && ($original->isVisible() || $back)) ? $original->publish_at : now();
        }

        $fields['publish_at'] = $publishAt;

        if ($status->isPublicState() && $original?->first_published_at === null && $publishAt instanceof CarbonInterface) {
            $fields['first_published_at'] = $publishAt;
        }

        if ($status === ArticleStatus::Archived && $original?->status !== ArticleStatus::Archived) {
            $fields['archived_at'] = now();
        } elseif ($status !== ArticleStatus::Archived) {
            $fields['archived_at'] = null;
        }

        return $fields;
    }

    private function compareAndSwap(Article $article, int $expectedRevision, array $changes): Article
    {
        foreach ($changes as $field => $value) {
            if ($value instanceof \BackedEnum) {
                $changes[$field] = $value->value;
            } elseif ($value instanceof Carbon || $value instanceof CarbonInterface) {
                $changes[$field] = $value->copy()->utc()->format('Y-m-d H:i:s');
            }
        }

        $affected = Article::query()
            ->whereKey($article->id)
            ->where('revision', $expectedRevision)
            ->update($changes + ['revision' => DB::raw('revision + 1')]);

        if ($affected !== 1) {
            throw $this->conflict();
        }
        // Every edit, decision and status change passes here: keep the search index in step (after commit).
        SyncArticleSearch::forArticle($article->id);

        return $article->fresh();
    }

    /**
     * Who may write a fact-check verdict (SEC-M2). Before publication: anyone who may edit the story, or a fact-checker.
     * Once the story is public the verdict is what readers rely on, so only an editor of its section may change it.
     */
    public function mayEditFactCheck(User $actor, Article $article): bool
    {
        if ($article->status->isPublicState()) {
            return $actor->canAccessFor('articles.edit-any', $article->category_id);
        }

        return Gate::forUser($actor)->allows('update', $article) || $actor->canAccess('articles.fact-check');
    }

    /**
     * Saves a fact-check verdict (SEC-M2). Any change clears the earlier sign-off, so readers see no verdict until a
     * second person signs the new one off; the person saving it is recorded and may not sign it off. The change is
     * kept as a revision event ('fact_check_saved') and in the audit log.
     *
     * @param  array<string, mixed>  $verdict  validated FactCheck::VERDICT_FIELDS
     */
    public function saveFactCheck(User $actor, Article $article, array $verdict): FactCheck
    {
        if (! $this->mayEditFactCheck($actor, $article)) {
            throw new AuthorizationException($article->status->isPublicState()
                ? 'This fact check is published: only an editor of its section can change the verdict.'
                : 'You cannot change this verdict.');
        }
        if ($article->kind !== ArticleKind::FactCheck) {
            throw ValidationException::withMessages(['claim' => 'This article is not a fact check.']);
        }

        $check = DB::transaction(function () use ($actor, $article, $verdict): FactCheck {
            $fields = array_intersect_key($verdict, array_flip(FactCheck::VERDICT_FIELDS)) + array_fill_keys(FactCheck::VERDICT_FIELDS, null);
            $check = FactCheck::query()->updateOrCreate(['article_id' => $article->id],
                $fields + ['saved_by' => $actor->id, 'checked_by' => null, 'checked_at' => null]);
            $this->snapshot($actor, $article->fresh() ?? $article, 'fact_check_saved');
            $this->audit->record('article.fact_check_saved', $article, ['rating' => $check->rating->value]);

            return $check;
        });
        if ($article->status->isPublicState()) {
            $this->cache->bump();
        }

        return $check;
    }

    /**
     * Signs off a fact-check verdict: only by a second person (never its saver, never the story's author, whatever
     * newsroom.independent_approval says), and only for the exact verdict they were shown ($fingerprint, from
     * FactCheck::fingerprint() on their page). SEC-M2.
     */
    public function signOffFactCheck(User $actor, Article $article, ?string $fingerprint): FactCheck
    {
        Gate::forUser($actor)->authorize('factCheck', $article);

        $check = DB::transaction(function () use ($actor, $article, $fingerprint): FactCheck {
            $check = FactCheck::query()->where('article_id', $article->id)->lockForUpdate()->first();
            if ($check === null) {
                throw ValidationException::withMessages(['verdict' => 'There is no verdict to sign off.']);
            }
            if ($check->saved_by === null) {
                throw ValidationException::withMessages(['verdict' => 'This verdict was saved before we recorded who saved it. Save it again (unchanged is fine), then someone else signs it off.']);
            }
            // Checked again under the lock: the verdict may have been saved by this person since the page was opened.
            if ((int) $check->saved_by === (int) $actor->id || (int) $article->user_id === (int) $actor->id) {
                throw new AuthorizationException('A verdict is signed off by a second person: not the person who saved it, nor the story\'s author.');
            }
            if ($fingerprint === null || ! hash_equals($check->fingerprint(), $fingerprint)) {
                throw ValidationException::withMessages(['verdict' => 'The verdict changed after you opened this page. Reload, read it again, then sign it off.']);
            }
            $check->update(['checked_by' => $actor->id, 'checked_at' => now()]);
            $this->audit->record('article.fact_check_signed_off', $article, ['rating' => $check->rating->value, 'saved_by' => $check->saved_by]);

            return $check;
        });
        if ($article->status->isPublicState()) {
            $this->cache->bump();
        }

        return $check;
    }

    /**
     * Record a revision snapshot. Also used for changes made outside update() (sources, live
     * updates) so that every contributor to the approved content is known. The full content hash
     * (fields + tags + sources + live updates) is stored with the snapshot for contributor detection.
     */
    public function snapshot(?User $actor, Article $article, string $event): void
    {
        ArticleRevision::create([
            'article_id' => $article->id,
            'user_id' => $actor?->id ?? $article->user_id,
            'snapshot' => $article->getAttributes() + ['_content_hash' => $article->currentContentHash()],
            'revision' => $article->revision,
            'event' => $event,
        ]);
    }

    /** Only a person can choose the homepage lead; the automated newsroom never starts or renews it. */
    private function choosesLead(?User $actor): bool
    {
        return $actor !== null && $actor->role !== Role::AiDesk;
    }

    private function wordCount(Article $article): int
    {
        $text = $article->body_format === 'markdown' ? $this->renderer->plainText((string) $article->body) : (string) $article->body;

        return Article::countWords($text);
    }

    private function only(array $input): array
    {
        $input = array_intersect_key($input, array_flip(self::INPUT_FIELDS));
        // Boolean columns are NOT NULL; an unset/unknown flag means false.
        foreach (['featured', 'indexable', 'comments_enabled', 'members_only'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $input[$flag] = (bool) $input[$flag];
            }
        }
        // Like every content field, a disclosure flag that is not submitted is cleared (false, never NULL).
        $input['affiliate_links'] = (bool) ($input['affiliate_links'] ?? false);
        $input['explicit'] = (bool) ($input['explicit'] ?? false);
        // Where the copy came from (reader label): empty means "not stated" (null), never an empty string.
        foreach (['provenance', 'provenance_source'] as $field) {
            if (array_key_exists($field, $input) && blank($input[$field])) {
                $input[$field] = null;
            }
        }
        if (array_key_exists('provenance', $input) && $input['provenance'] !== null && ! array_key_exists($input['provenance'], Article::PROVENANCES)) {
            throw ValidationException::withMessages(['provenance' => 'Choose where the copy came from from the list.']);
        }
        foreach (TransferMirror::FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = blank($input[$field]) ? null : $input[$field];
                if (! TransferMirror::ready()) {
                    unset($input[$field]); // before the migration there is no place for it
                }
            }
        }

        return $input;
    }

    /**
     * A format, a transfer status and the facts of a deal belong to Transfer Mirror only, so a story that moves to
     * another section leaves them behind.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function withoutFootballElsewhere(Article $article, array $input): array
    {
        if ($article->football_format === null || ! isset($input['category_id']) || (int) $input['category_id'] === (int) $article->category_id) {
            return $input;
        }

        return array_fill_keys(TransferMirror::FIELDS, null) + $input;
    }

    /**
     * Mark an existing story as written by the automated newsroom (used once, by `newsroom:account --convert`, for the
     * stories the old unattended runs published as a real editor). A recorded change like any other: revision, snapshot,
     * audit. It changes the content hash, as the reader notice changes what readers see.
     */
    public function markAiGenerated(User $actor, Article $article): Article
    {
        if ($article->ai_generated) {
            return $article;
        }
        $fresh = $this->compareAndSwap($article, $article->revision, ['ai_generated' => true]);
        $this->snapshot($actor, $fresh, 'marked_ai_generated');
        $this->audit->record('article.marked_ai_generated', $fresh, ['revision' => $fresh->revision], $actor);
        if ($fresh->status->isPublicState()) {
            $this->cache->bump();
        }

        return $fresh;
    }

    /** The automated newsroom may work only on its own stories, never on a colleague's. */
    private function refuseAiDeskOnHumanStory(User $actor, Article $article): void
    {
        if ($actor->role === Role::AiDesk && ((int) $article->user_id !== (int) $actor->id || ! $article->ai_generated)) {
            throw new AuthorizationException('The automated newsroom cannot change a story written by a person.');
        }
    }

    /**
     * Once a person has saved a content revision of an AI story (Article::editedByStaff), the automated newsroom may no
     * longer change it, so it can neither unpublish nor restore it (both go through update()). Corrections, which are
     * not article revisions, stay possible.
     */
    private function refuseAiDeskAfterStaffEdit(User $actor, Article $article): void
    {
        if ($actor->role === Role::AiDesk && $article->editedByStaff()) {
            throw new AuthorizationException('A person on our staff has edited this story, so the automated newsroom may no longer change, unpublish or restore it.');
        }
    }

    /**
     * An editorial right in this section: held through the role (everywhere or on a desk), or, for the automated
     * newsroom's system account only, on its own AI stories (Role permission newsroom.ai_publish). The system account
     * holds no edit-any, approve or publish right over anyone else's story.
     */
    private function holds(User $actor, string $ability, ?int $section, ?Article $original): bool
    {
        if ($actor->canAccessFor($ability, $section)) {
            return true;
        }

        return $actor->is_system && $actor->role === Role::AiDesk && $actor->canAccess('newsroom.ai_publish')
            && ($original === null || ((int) $original->user_id === (int) $actor->id && $original->ai_generated));
    }

    private function conflict(): ValidationException
    {
        return ValidationException::withMessages(['title' => 'This article changed after you opened it. Reload, review the latest version, then save again.']);
    }
}
