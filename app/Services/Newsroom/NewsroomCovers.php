<?php

namespace App\Services\Newsroom;

use App\Models\Article;
use App\Models\Media;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\NewsEngine\NewsEngine;
use App\Support\TransferMirror;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A cover photo for an automated-newsroom story that went live without one (owner, 2026-12-12: "a lot of already
 * published news has no cover image"). Same separation of duties as a package (ARCHITECTURE.md §5), enforced here:
 *
 * 1. propose(): POST /stories/{id}/cover-proposals, the research token (media:submit). The photo comes only from
 *    Wikimedia Commons, through CommonsImporter (licence and author read by the server, the free-licence policy, malware
 *    scan, re-encoding, the photo-reuse rules). Its caption and alt text pass the cover gates (EditorialGates::coverReport:
 *    G4, G5, G7) against the story's own package. Stored as a "submitted" proposal bound to a content hash
 *    (NewsroomCoverProposal::hashFor: story revision, image file, alt text, caption, source address). Readers see nothing.
 * 2. verify(): POST /cover-proposals/{id}/verification, a different token (stories:verify), with that content hash: the
 *    independent check. Pass: "verified"; fail: "refused" for good.
 * 3. attach(): POST /stories/{id}/cover, a third token (stories:cover), neither the proposer nor the checker. Inside the
 *    publication lock and a transaction that locks the image row, the story must still be live, without an image and at
 *    the proposal's revision, and the image must still be approved with exactly the checked text (its hash is computed
 *    again), so nothing that changed after the check reaches readers. At most NewsroomDesk::coverDailyLimit() a day; a
 *    proposal expires after NewsroomCoverProposal::EXPIRES_AFTER_HOURS (48) unattached. The
 *    story changes only through ArticleWorkflow::update, as a new revision bound to the revision that was checked
 *    (compare-and-swap), so its publication time is kept; audited (article.newsroom_cover_added, newsroom.cover_added).
 *
 * Gate refusals at the proposal and refusals of a checked cover at attachment count toward the desk's automatic pause at
 * their own stage, "cover" (NewsroomDesk::recordRefusal); an attached cover resets that count. Nothing is done while the
 * desk is switched off or paused.
 */
class NewsroomCovers
{
    public function __construct(
        private readonly CommonsImporter $importer,
        private readonly EditorialGates $gates,
        private readonly ArticleWorkflow $workflow,
        private readonly NewsroomDesk $desk,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Live stories of this desk without any image (no cover, no illustration) that it may still change (no staff edit),
     * newest first, at most $limit. Once there are two engines, only those in the field of the engine whose key asks.
     *
     * @return Collection<int, Article>
     */
    public function uncovered(User $desk, int $days, int $limit, NewsroomToken $token): Collection
    {
        return Article::query()->visible()->where('user_id', $desk->id)->where('ai_generated', true)
            ->whereNull('lead_media_id')->where(fn ($q) => $q->whereNull('illustration')->orWhere('illustration', ''))
            ->where('publish_at', '>=', now()->subDays($days))
            ->when(NewsEngine::apart(), fn ($q) => $q->whereRelation('category', 'slug', NewsEngine::behind($token->name)->id === NewsEngine::FOOTBALL ? '=' : '!=', TransferMirror::SECTION))
            ->with('category')->latest('publish_at')->limit($limit * 2)->get()
            ->reject(fn (Article $a) => $a->editedByStaff())->take($limit)->values();
    }

    /**
     * Step 1: import and gate a Commons photo for the story, stored as a proposal waiting for its independent check.
     *
     * @return array{proposal: NewsroomCoverProposal, media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    public function propose(Article $article, string $fileUrl, string $alt, ?string $caption, ?int $expectedRevision, User $desk, NewsroomToken $token): array
    {
        $this->assertDeskOn($token);
        $this->assertCoverable($article, $expectedRevision);
        $revision = $expectedRevision ?? (int) $article->revision;

        try {
            $result = $this->importer->import($fileUrl, $alt, $caption, $desk);
        } catch (NewsroomRefusal $e) {
            $this->refused($article, $token, $desk, $e->reason, null, $e->getMessage());
            throw $e;
        }
        /** @var Media $media */
        $media = $result['media'];
        if ($media->status !== Media::APPROVED) {
            $this->refused($article, $token, $desk, 'image_not_approved', $media);
            throw new NewsroomRefusal('The photo is in the library (media #'.$media->id.') but not approved (its malware scan was not clean), so it cannot be the cover now.', 'image_not_approved', 409);
        }

        $report = $this->gates->coverReport($this->gates->withCover(['image_media_id' => $media->id] + $this->packageOf($article)));
        if (! $report['passed']) {
            $reason = self::firstReason($report);
            $this->refused($article, $token, $desk, 'gates', $media, $reason);
            $this->limits($token)->recordRefusal('cover', 'cover proposal for story #'.$article->id);
            throw new NewsroomRefusal('The cover was refused: '.$reason, 'cover_refused', 422);
        }

        $proposal = NewsroomCoverProposal::query()->create([
            'article_id' => $article->id,
            'media_id' => $media->id,
            'newsroom_token_id' => $token->id,
            'status' => NewsroomCoverProposal::SUBMITTED,
            'content_hash' => NewsroomCoverProposal::hashFor($article->id, $revision, $media),
            'story_revision' => $revision,
            'gate_report' => $report,
        ]);
        $this->audit->record('newsroom.cover_proposed', $article, ['token' => $token->id, 'proposal' => $proposal->id, 'media' => $media->id], $desk);

        return ['proposal' => $proposal, 'media' => $media, 'created' => $result['created']];
    }

    /**
     * Step 2: the independent check, from a token that did not propose the cover, bound to the proposal's content hash.
     * Of two checks racing for one proposal only one moves it out of "submitted" (conditional update).
     *
     * @param  list<string>  $problems
     *
     * @throws NewsroomRefusal
     */
    public function verify(NewsroomCoverProposal $proposal, string $verdict, string $contentHash, array $problems, User $desk, NewsroomToken $token): NewsroomCoverProposal
    {
        $refuse = function (int $status, string $code, string $message) use ($proposal, $token, $desk): NewsroomRefusal {
            $this->audit->record('newsroom.cover_verification_refused', 'Newsroom cover proposal #'.$proposal->id, ['token' => $token->id, 'reason' => $code], $desk);

            return new NewsroomRefusal($message, $code, $status);
        };
        if ((int) $proposal->newsroom_token_id === (int) $token->id) {
            throw $refuse(403, 'same_token', 'A cover must be checked with a different token from the one that proposed it.');
        }
        if ($proposal->status !== NewsroomCoverProposal::SUBMITTED) {
            throw $refuse(409, 'wrong_status', 'Only a proposed cover can be checked; this one is '.$proposal->status.'.');
        }
        if (! hash_equals($proposal->content_hash, strtolower($contentHash))) {
            throw $refuse(409, 'hash_mismatch', 'The content_hash does not match the proposal: the checker did not see this version.');
        }
        $problems = array_values(array_filter(array_map(fn ($p) => Str::limit(trim((string) $p), 300), $problems), fn ($p) => $p !== ''));
        $passed = $verdict === 'pass' && $problems === [];
        $status = $passed ? NewsroomCoverProposal::VERIFIED : NewsroomCoverProposal::REFUSED;
        $reason = $passed ? null : Str::limit('independent check: '.($verdict !== 'pass' ? 'verdict fail' : '').($problems !== [] ? ' '.implode(' | ', $problems) : ''), 480);
        $claimed = NewsroomCoverProposal::query()->whereKey($proposal->id)->where('status', NewsroomCoverProposal::SUBMITTED)->update([
            'status' => $status, 'verified_by_token_id' => $token->id, 'verified_at' => now(), 'reason' => $reason, 'updated_at' => now(),
        ]);
        if ($claimed !== 1) {
            throw $refuse(409, 'wrong_status', 'Only a proposed cover can be checked; this one is '.($proposal->fresh()->status ?? 'gone').'.');
        }
        $this->audit->record($passed ? 'newsroom.cover_verified' : 'newsroom.cover_check_failed', 'Newsroom cover proposal #'.$proposal->id, array_filter([
            'token' => $token->id, 'article' => $proposal->article_id, 'reason' => $reason,
        ], fn ($v) => $v !== null), $desk);

        return $proposal->fresh() ?? $proposal;
    }

    /**
     * Step 3: put a checked cover on its story.
     *
     * @return array{article: Article, media: Media, proposal: NewsroomCoverProposal}
     *
     * @throws NewsroomRefusal
     */
    public function attach(Article $article, NewsroomCoverProposal $proposal, User $desk, NewsroomToken $token): array
    {
        $this->assertDeskOn($token);
        try {
            [$fresh, $media] = $this->attachChecked($article, $proposal, $desk, $token);
        } catch (NewsroomRefusal $e) {
            // Audited and counted here, outside the transaction that rolled the attempt back.
            $this->refused($article, $token, $desk, $e->reason, null, $e->getMessage());
            if (in_array($e->reason, ['cover_changed', 'refused', 'wrong_story', 'same_token', 'not_verified'], true)) {
                $this->limits($token)->recordRefusal('cover', 'cover for story #'.$article->id.' ('.$e->reason.')');
            }
            throw $e;
        }
        $this->limits($token)->resetRefusals('cover');

        return ['article' => $fresh, 'media' => $media, 'proposal' => $proposal->fresh() ?? $proposal];
    }

    /**
     * @return array{0: Article, 1: Media}
     *
     * @throws NewsroomRefusal
     */
    private function attachChecked(Article $article, NewsroomCoverProposal $proposal, User $desk, NewsroomToken $token): array
    {
        if ((int) $proposal->article_id !== (int) $article->id) {
            throw new NewsroomRefusal('That cover proposal is for another story.', 'wrong_story', 409);
        }
        if (in_array((int) $token->id, [(int) $proposal->newsroom_token_id, (int) $proposal->verified_by_token_id], true)) {
            throw new NewsroomRefusal('A cover must be attached with a different token from the ones that proposed and checked it.', 'same_token', 403);
        }
        if ($proposal->status !== NewsroomCoverProposal::VERIFIED || $proposal->verified_by_token_id === null) {
            throw new NewsroomRefusal('Only a cover that passed its independent check can be attached; this one is '.$proposal->status.'.', 'not_verified', 409);
        }
        if ($proposal->expired()) {
            throw new NewsroomRefusal('This cover proposal is older than '.NewsroomCoverProposal::EXPIRES_AFTER_HOURS.' hours; propose it again.', 'expired', 409);
        }
        $limit = $this->limits($token)->coverDailyLimit();
        if ($this->limits($token)->coversAttachedToday() >= $limit) {
            throw new NewsroomRefusal('The daily limit of '.$limit.' covers is reached.', 'cover_daily_limit', 429);
        }

        // One cover write at a time (with the publication lock), so a publication and a cover never interleave; the image
        // row is locked so its text cannot change between the check below and the write (CommonsImporter::retext).
        return Cache::lock('newsroom-publish', 120)->block(15, fn () => DB::transaction(function () use ($article, $proposal, $desk, $token) {
            $current = Article::query()->findOrFail($article->id);
            $this->assertCoverable($current, $proposal->story_revision);
            if ($this->limits($token)->coversAttachedToday() >= $this->limits($token)->coverDailyLimit()) {
                throw new NewsroomRefusal('The daily limit of '.$this->limits($token)->coverDailyLimit().' covers is reached.', 'cover_daily_limit', 429);
            }
            $media = Media::query()->lockForUpdate()->findOrFail($proposal->media_id);
            if ($media->status !== Media::APPROVED || ! hash_equals($proposal->content_hash, NewsroomCoverProposal::hashFor($current->id, $proposal->story_revision, $media))) {
                throw new NewsroomRefusal('The photo or the text shown with it changed after the independent check; propose it again.', 'cover_changed', 409);
            }
            $claimed = NewsroomCoverProposal::query()->whereKey($proposal->id)->where('status', NewsroomCoverProposal::VERIFIED)
                ->update(['status' => NewsroomCoverProposal::ATTACHED, 'attached_by_token_id' => $token->id, 'attached_at' => now(), 'updated_at' => now()]);
            if ($claimed !== 1) {
                throw new NewsroomRefusal('This cover proposal was already used or refused.', 'not_verified', 409);
            }
            $input = $this->workflow->currentInput($current);
            $input['lead_media_id'] = $media->id;
            try {
                $fresh = $this->workflow->update($desk, $current, $input, $proposal->story_revision, 'newsroom_cover_added');
            } catch (AuthorizationException $e) {
                throw new NewsroomRefusal($e->getMessage(), 'forbidden', 403);
            } catch (ValidationException $e) {
                // A revision conflict, or a rule of the editorial workflow (an unapproved cover).
                $message = (string) collect($e->errors())->flatten()->first();
                $code = array_key_first($e->errors()) === 'title' ? 'conflict' : 'refused';
                throw new NewsroomRefusal($message, $code, $code === 'conflict' ? 409 : 422);
            }
            $this->audit->record('newsroom.cover_added', $fresh, [
                'token' => $token->id, 'proposal' => $proposal->id, 'proposed_by' => $proposal->newsroom_token_id, 'checked_by' => $proposal->verified_by_token_id,
                'media' => $media->id, 'licence' => Str::limit((string) $media->license, 60), 'revision' => $fresh->revision,
            ], $desk);

            return [$fresh, $media];
        }));
    }

    /** The pause and the numbers of the engine whose key this is. */
    private function limits(NewsroomToken $token): NewsroomDesk
    {
        return $this->desk->for(NewsEngine::behind($token->name));
    }

    private function assertDeskOn(NewsroomToken $token): void
    {
        if ($this->limits($token)->storyChangeBlock() !== null) {
            throw new NewsroomRefusal('The automated newsroom is switched off or paused; no cover can be added now.', 'desk_off', 423);
        }
    }

    /** Refused with a stable code unless the story is live, without any image, and (when given) still at $expected. */
    private function assertCoverable(Article $article, ?int $expected): void
    {
        if (! $article->isVisible()) {
            throw new NewsroomRefusal('Only a story that is live can be given a cover this way; this one is '.$article->status->value.'.', 'not_published', 409);
        }
        if ($article->lead_media_id !== null || filled($article->illustration)) {
            throw new NewsroomRefusal('This story already has an image (cover or illustration); it is never replaced through the API.', 'has_cover', 409);
        }
        if ($expected !== null && $expected !== (int) $article->revision) {
            throw new NewsroomRefusal('The story changed after you read it (revision '.$article->revision.', not '.$expected.'). Read it again first.', 'conflict', 409);
        }
    }

    /**
     * The story's package as published (the gates' view of its sources and excerpts), or, for a story the desk wrote
     * without one, its own text with no source excerpts (so the caption may state no figure but the photo's year).
     *
     * @return array<string, mixed>
     */
    private function packageOf(Article $article): array
    {
        $payload = NewsroomPackage::query()->where('article_id', $article->id)->where('status', NewsroomPackage::PUBLISHED)->latest('id')->value('payload');
        $payload = is_array($payload) ? $payload : [];
        unset($payload['image_media_id'], $payload['cover']);

        return $payload + [
            'headline' => (string) $article->title,
            'summary' => (string) $article->excerpt,
            'body' => (string) $article->body,
            'section' => (string) $article->category->slug,
            'kind' => $article->kind->value,
            'sources' => [],
        ];
    }

    private function refused(Article $article, NewsroomToken $token, User $desk, string $reason, ?Media $media = null, ?string $detail = null): void
    {
        $this->audit->record('newsroom.cover_refused', $article, array_filter([
            'token' => $token->id, 'reason' => $reason, 'media' => $media?->id, 'detail' => $detail === null ? null : Str::limit($detail, 300),
        ], fn ($v) => $v !== null), $desk);
    }

    /** @param array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>}>} $report */
    private static function firstReason(array $report): string
    {
        foreach ($report['gates'] as $name => $gate) {
            if (! $gate['pass']) {
                return Str::limit($name.': '.($gate['reasons'][0] ?? 'failed'), 480);
            }
        }

        return 'refused';
    }
}
