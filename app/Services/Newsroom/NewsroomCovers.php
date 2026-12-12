<?php

namespace App\Services\Newsroom;

use App\Models\Article;
use App\Models\Media;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A cover photo for an automated-newsroom story that went live without one (owner, 2026-12-12: "a lot of already
 * published news has no cover image"). POST /stories/{id}/cover (publish token, scope stories:cover, Role permission
 * newsroom.ai_cover) and GET /stories/uncovered.
 *
 * The photo comes only from Wikimedia Commons, through CommonsImporter (the server reads the licence and author, the
 * same free-licence policy, malware scan and re-encoding, the same photo-reuse rules: a photo a person added, a photo an
 * editor rejected, or a desk photo another story shows with other text is refused). Its caption and alt text then pass
 * the cover gates (EditorialGates::coverReport: G4, G5, G7) against the story's own package. The story is changed only
 * through ArticleWorkflow::update, as a new revision bound to the revision the caller read (compare-and-swap), so its
 * publication time is kept, and the change is audited (article.newsroom_cover_added and newsroom.cover_added).
 *
 * Refused: a story this desk did not write or a person has edited (the controller), a story that is not live, a story
 * that already has a cover or a branded illustration, a photo that is not approved (its scan was not clean), anything
 * the gates refuse, and any request while the desk is switched off or paused.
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
     * newest first, at most $limit.
     *
     * @return Collection<int, Article>
     */
    public function uncovered(User $desk, int $days, int $limit): Collection
    {
        return Article::query()->visible()->where('user_id', $desk->id)->where('ai_generated', true)
            ->whereNull('lead_media_id')->where(fn ($q) => $q->whereNull('illustration')->orWhere('illustration', ''))
            ->where('publish_at', '>=', now()->subDays($days))
            ->with('category')->latest('publish_at')->limit($limit * 2)->get()
            ->reject(fn (Article $a) => $a->editedByStaff())->take($limit)->values();
    }

    /**
     * @return array{article: Article, media: Media, created: bool}
     *
     * @throws NewsroomRefusal
     */
    public function attach(Article $article, string $fileUrl, string $alt, ?string $caption, ?int $expectedRevision, User $desk, NewsroomToken $token): array
    {
        if (! $this->desk->enabled() || $this->desk->pausedReason() !== null) {
            throw new NewsroomRefusal('The automated newsroom is switched off or paused; no cover can be added now.', 'desk_off', 423);
        }
        $this->assertCoverable($article, $expectedRevision);
        // The revision the caller (or, without one, this request) read: the write below succeeds only on it.
        $expected = $expectedRevision ?? $article->revision;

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
            throw new NewsroomRefusal('The cover was refused: '.$reason, 'cover_refused', 422);
        }

        // One cover write at a time (with the publication lock), so a publication and a cover never interleave.
        $fresh = Cache::lock('newsroom-publish', 120)->block(15, function () use ($article, $media, $desk, $expected, $token) {
            $current = Article::query()->findOrFail($article->id);
            $this->assertCoverable($current, $expected);
            $input = $this->workflow->currentInput($current);
            $input['lead_media_id'] = $media->id;
            try {
                $fresh = $this->workflow->update($desk, $current, $input, $expected, 'newsroom_cover_added');
            } catch (AuthorizationException $e) {
                throw new NewsroomRefusal($e->getMessage(), 'forbidden', 403);
            } catch (ValidationException $e) {
                // A revision conflict, or a rule of the editorial workflow (an unapproved cover).
                $message = (string) collect($e->errors())->flatten()->first();
                $code = array_key_first($e->errors()) === 'title' ? 'conflict' : 'refused';
                $this->refused($current, $token, $desk, $code, $media, $message);
                throw new NewsroomRefusal($message, $code, $code === 'conflict' ? 409 : 422);
            }
            $this->audit->record('newsroom.cover_added', $fresh, [
                'token' => $token->id, 'media' => $media->id, 'licence' => Str::limit((string) $media->license, 60), 'revision' => $fresh->revision,
            ], $desk);

            return $fresh;
        });

        return ['article' => $fresh, 'media' => $media, 'created' => $result['created']];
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
