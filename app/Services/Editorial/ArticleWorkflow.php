<?php

namespace App\Services\Editorial;

use App\Enums\ArticleKind;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleApproval;
use App\Models\ArticleRevision;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Content\ContentRenderer;
use App\Services\ContentCache;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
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
        'comments_enabled',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ContentCache $cache,
        private readonly ContentRenderer $renderer,
    ) {}

    public function create(User $actor, array $input): Article
    {
        Gate::forUser($actor)->authorize('create', Article::class);

        $candidate = new Article(['user_id' => $actor->id] + $this->only($input));
        $status = $candidate->status;
        $this->assertTransition($actor, null, $candidate, true);

        $attributes = $this->only($input) + [
            'user_id' => $actor->id,
            'slug' => Str::limit(Str::slug($candidate->title) ?: 'article', 185, '').'-'.Str::lower(Str::random(8)),
            'revision' => 1,
            'content_updated_at' => now(),
            'word_count' => $this->wordCount($candidate),
        ];
        $attributes = array_merge($attributes, $this->scheduleFields(null, $candidate, $status));

        $article = DB::transaction(function () use ($actor, $attributes) {
            $article = Article::create($attributes);
            $this->snapshot($actor, $article, 'created');
            $this->audit->record('article.created', $article, ['status' => $article->status->value], $actor);

            return $article;
        });

        if ($article->status->isPublicState()) {
            $this->cache->bump();
        }

        return $article;
    }

    public function update(User $actor, Article $article, array $input, int $expectedRevision, string $event = 'updated'): Article
    {
        Gate::forUser($actor)->authorize('update', $article);

        $candidate = (clone $article)->fill($this->only($input));
        $contentChanged = $candidate->currentContentHash() !== $article->currentContentHash();
        $this->assertTransition($actor, $article, $candidate, $contentChanged);

        $changes = [];
        foreach ($this->only($input) as $field => $value) {
            $changes[$field] = $candidate->getAttributes()[$field] ?? $value;
        }
        $changes = array_merge($changes, $this->scheduleFields($article, $candidate, $candidate->status));
        if ($contentChanged) {
            $changes['content_updated_at'] = now();
            $changes['word_count'] = $this->wordCount($candidate);
        }

        $fresh = $this->compareAndSwap($article, $expectedRevision, $changes);

        DB::transaction(function () use ($actor, $article, $fresh, $event) {
            $this->snapshot($actor, $fresh, $event);
            $context = ['revision' => $fresh->revision];
            if ($article->status !== $fresh->status) {
                $context += ['from' => $article->status->value, 'to' => $fresh->status->value];
            }
            $this->audit->record('article.'.$event, $fresh, $context, $actor);
        });

        if ($article->status->isPublicState() || $fresh->status->isPublicState()) {
            $this->cache->bump();
        }

        return $fresh;
    }

    /** Record an approval or a change request for the content exactly as it stands. */
    public function decide(User $actor, Article $article, string $decision, ?string $note, int $expectedRevision): ArticleApproval
    {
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

        $approval = DB::transaction(function () use ($actor, $article, $decision, $note) {
            $approval = ArticleApproval::create([
                'article_id' => $article->id,
                'user_id' => $actor->id,
                'content_hash' => $article->currentContentHash(),
                'decision' => $decision,
                'note' => $note,
            ]);
            $this->audit->record('article.'.($decision === ArticleApproval::APPROVED ? 'approved' : 'changes_requested'), $article, ['revision' => $article->revision], $actor);

            return $approval;
        });

        if ($decision === ArticleApproval::CHANGES_REQUESTED && $article->status === ArticleStatus::Review) {
            $this->compareAndSwap($article, $expectedRevision, ['status' => ArticleStatus::Draft->value]);
        }

        return $approval;
    }

    /** Roll back reader-facing content to an earlier snapshot, as a new revision. */
    public function restore(User $actor, Article $article, ArticleRevision $revision, int $expectedRevision): Article
    {
        abort_unless((int) $revision->article_id === (int) $article->id, 404);

        $snapshot = $revision->snapshot ?? [];
        $input = $this->currentInput($article);
        foreach (Article::RESTORABLE_FIELDS as $field) {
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
        if (config('newsroom.independent_approval') && (int) $latest->user_id === (int) $article->user_id) {
            return null;
        }

        return $latest;
    }

    private function assertTransition(User $actor, ?Article $original, Article $candidate, bool $contentChanged): void
    {
        $to = $candidate->status;
        $from = $original?->status;
        $errors = [];

        if (! $actor->canAccess('articles.edit-any') && ! in_array($to, [ArticleStatus::Draft, ArticleStatus::Review], true)) {
            $errors['status'] = 'Authors can save drafts or submit for review. An editor publishes.';
        }

        if ($to === ArticleStatus::Archived && ! $actor->canAccess('articles.edit-any')) {
            $errors['status'] = 'Only editors can archive articles.';
        }

        if ($to->isPublicState()) {
            if (! $actor->canAccess('articles.publish')) {
                $errors['status'] = 'You do not have permission to publish.';
            }

            $alreadyPublic = $from?->isPublicState() ?? false;
            $alreadySeen = $original?->isVisible() ?? false;
            $needsApproval = ! $alreadyPublic
                || ($contentChanged && (! $alreadySeen || config('newsroom.approval_for_published_edits')));

            if ($needsApproval) {
                if ($original === null || $this->validApprovalFor($original, $candidate->currentContentHash()) === null) {
                    $errors['status'] = $original === null
                        ? 'New articles must be reviewed before publication. Save as draft or submit for review.'
                        : 'This exact version has not been approved by another editor. Request a review, or publish the approved version without changes.';
                }
            }

            if ($candidate->kind === ArticleKind::FactCheck) {
                $check = $original?->factCheck;
                if ($check === null || ! $check->isSignedOff()) {
                    $errors['kind'] = 'A fact check needs a completed, signed-off verdict before publication.';
                }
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
            // Preserve the original publication time when the article is already public.
            $publishAt = ($original !== null && $original->isVisible()) ? $original->publish_at : now();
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

        return $article->fresh();
    }

    private function snapshot(?User $actor, Article $article, string $event): void
    {
        ArticleRevision::create([
            'article_id' => $article->id,
            'user_id' => $actor?->id ?? $article->user_id,
            'snapshot' => $article->getAttributes(),
            'revision' => $article->revision,
            'event' => $event,
        ]);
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
        foreach (['featured', 'indexable', 'comments_enabled'] as $flag) {
            if (array_key_exists($flag, $input)) {
                $input[$flag] = (bool) $input[$flag];
            }
        }

        return $input;
    }

    private function conflict(): ValidationException
    {
        return ValidationException::withMessages(['title' => 'This article changed after you opened it. Reload, review the latest version, then save again.']);
    }
}
