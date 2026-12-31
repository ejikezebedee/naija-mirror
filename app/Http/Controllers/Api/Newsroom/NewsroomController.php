<?php

namespace App\Http\Controllers\Api\Newsroom;

use App\Enums\ArticleStatus;
use App\Http\Middleware\AuthenticateNewsroomToken;
use App\Http\Middleware\NewsroomIdempotency;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\ArticleSource;
use App\Models\Category;
use App\Models\Correction;
use App\Models\Media;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\NewsroomVerification;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ContentCache;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Newsroom\AskFirst;
use App\Services\Newsroom\CommonsImporter;
use App\Services\NewsEngine\NewsEngine;
use App\Services\Newsroom\DrawnCovers;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\NewsroomCovers;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\Newsroom\NewsroomPublisher;
use App\Services\Newsroom\NewsroomRefusal;
use App\Services\Newsroom\PackageRules;
use App\Services\Newsroom\ReaderText;
use App\Services\Newsroom\TransferProof;
use App\Support\PhotoFocus;
use App\Support\StoryCover;
use App\Support\TransferMirror;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The automated newsroom API, /api/newsroom/v1 (docs/newsroom/ARCHITECTURE.md §5). Every request is authenticated by
 * a scoped token (AuthenticateNewsroomToken) and acts as the newsroom system account; every POST carries an
 * Idempotency-Key (NewsroomIdempotency). Package and source text is data: it is stored and checked, never followed.
 */
class NewsroomController
{
    public function __construct(
        private readonly EditorialGates $gates,
        private readonly NewsroomDesk $desk,
        private readonly NewsroomPublisher $publisher,
        private readonly AuditLogger $audit,
        private readonly ArticleWorkflow $workflow,
        private readonly ContentCache $cache,
    ) {}

    /** GET /status: the desk's state, as the engine of this token has it, and what this token may do. */
    public function status(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $desk = $this->limits($request);
        $last = $desk->lastPublishedAt();
        $gap = $desk->gapSeconds();
        $limit = $desk->dailyLimit();
        $today = $desk->publishedToday();

        return response()->json([
            'desk' => [
                'enabled' => $desk->enabled(),
                'paused' => $desk->pausedReason() !== null,
                'paused_reason' => $desk->pausedReason(),
                'refusals_in_a_row' => $desk->refusals(),
                'daily_limit' => $limit,
                'published_today' => $today,
                'remaining_today' => max(0, $limit - $today),
                'min_gap_seconds' => $gap,
                'next_publish_after' => $last?->copy()->addSeconds($gap)->toIso8601String(),
                'independent_approval' => (bool) config('newsroom.independent_approval'),
                'publish_block' => $desk->publishBlock()['code'] ?? null,
                // Updates and corrections of live stories (packages with `change`) count apart from new stories.
                'changes_remaining_today' => max(0, $desk->changeDailyLimit() - $desk->changesToday()),
                // The movements desk (owner decisions of 2026-12-12): its own daily cap inside the daily limit (0 = none).
                'movement_daily_limit' => $movementLimit = $desk->movementDailyLimit(),
                'movements_published_today' => $movementsToday = $desk->movementsPublishedToday(),
                // Round 2, findings 9 and 10: 0 while movement stories are closed; null when there is no separate cap
                // (0), so the runner keeps no room for movement stories ahead of general news.
                'movements_remaining_today' => ! \App\Services\Newsroom\DeskSections::movementsOpen() ? 0
                    : ($movementLimit > 0 ? max(0, min($movementLimit - $movementsToday, $limit - $today)) : null),
            ],
            'token' => ['name' => $token->name, 'scopes' => $token->scopes, 'expires_at' => $token->expires_at?->toIso8601String()]
                // Two engines: for which of them this token works (null: its name fits both, so it may only read).
                + (NewsEngine::apart() ? ['engine' => NewsEngine::unclear($token->name) ? null : NewsEngine::behind($token->name)->id] : []),
            // Global coverage: where the desk may file, which sections the owner has not switched on (DeskSections).
            'sections' => \App\Services\Newsroom\DeskSections::status(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /stories?since=&ai=: recent public stories and this desk's own stories (any status) for duplicate checks. People's
     * unpublished drafts are never listed. ai=1 lists only AI stories, ai=0 only the others.
     */
    public function stories(Request $request): JsonResponse
    {
        $request->validate(['since' => ['nullable', 'date'], 'ai' => ['nullable', 'boolean']]);
        $since = $request->filled('since') ? Carbon::parse((string) $request->query('since')) : now()->subDays(14);
        $since = $since->max(now()->subDays(60));
        $desk = $this->user($request);

        $articles = Article::query()->where('created_at', '>=', $since)
            ->where(fn ($q) => $q->where('user_id', $desk->id)->orWhere(fn ($v) => $v->visible()))
            ->when($request->filled('ai'), fn ($q) => $q->where('ai_generated', $request->boolean('ai')))
            ->latest('id')->limit(500)->get(['id', 'title', 'slug', 'status', 'ai_generated', 'user_id', 'created_at', 'publish_at', 'embargo_until', 'revision']);
        $sources = ArticleSource::query()->whereIn('article_id', $articles->pluck('id'))->whereNotNull('url')->get(['article_id', 'url'])->groupBy('article_id');
        $packages = NewsroomPackage::query()->whereIn('article_id', $articles->pluck('id'))->groupBy('article_id')->selectRaw('article_id, MAX(id) AS last_id')->pluck('last_id', 'article_id');

        return response()->json(['since' => $since->toIso8601String(), 'stories' => $articles->map(fn (Article $a) => [
            'id' => $a->id,
            'title' => $a->title,
            'slug' => $a->slug,
            'status' => $a->status->value,
            'ai_generated' => $a->ai_generated,
            // PR 79 review, PR79-2: a correction names the revision its check read (POST /stories/{id}/corrections).
            'revision' => $a->revision,
            // The package whose text the story carries now, so that a caller whose answer was lost can see how it ended.
            'package_id' => isset($packages[$a->id]) ? (int) $packages[$a->id] : null,
            'url' => $a->isVisible() ? $a->url() : null,
            'created_at' => $a->created_at?->toIso8601String(),
            'source_urls' => ($sources[$a->id] ?? collect())->pluck('url')->values()->all(),
        ])->values()->all()]);
    }

    /** POST /media: an image by Wikimedia Commons file page. */
    public function media(Request $request, CommonsImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'file_url' => ['required', 'string', 'max:500'],
            'alt' => ['required', 'string', 'min:5', 'max:300'],
            'caption' => ['nullable', 'string', 'max:500'],
            // The point that must stay in view when the photo is cut: [from the left, from the top], each from 0 to 1.
            'focus' => ['nullable', 'array', 'list', 'size:2'],
            'focus.*' => ['required', 'numeric', 'between:0,1'],
            'news_only' => ['nullable', 'boolean'],
        ]);
        try {
            $result = $importer->import(trim($data['file_url']), trim($data['alt']), isset($data['caption']) ? trim($data['caption']) : null, $this->user($request),
                isset($data['focus']) ? [(float) $data['focus'][0], (float) $data['focus'][1]] : null, (bool) ($data['news_only'] ?? false));
        } catch (NewsroomRefusal $e) {
            if ($e->status >= 500) {
                // commons_unavailable: refused before anything was stored, so the key is released for a retry.
                NewsroomIdempotency::markNothingWritten($request);
            }

            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        }

        return $this->mediaAnswer($result, ['texts_kept' => $result['texts_kept']]);
    }

    /** POST /media/cover: the site's own cover, drawn here from the headline and the desk (DrawnCovers). */
    public function drawCover(Request $request, DrawnCovers $covers): JsonResponse
    {
        $data = $request->validate([
            'headline' => ['required', 'string', 'min:10', 'max:160'],
            'desk' => ['required', 'string', Rule::in(array_keys(StoryCover::DESKS))],
        ]);
        if (($refusal = $this->outsideField($request, 'Drawn cover', $data['desk'] === 'football' ? TransferMirror::SECTION : '')) !== null) {
            return $refusal;
        }
        try {
            return $this->mediaAnswer($covers->make(trim($data['headline']), $data['desk'], $this->user($request)));
        } catch (NewsroomRefusal $e) {
            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        }
    }

    /** POST /media/graphic: a finished cover from our own engine for football, for a football story only (NewsEngine::draws, DrawnCovers::take). */
    public function graphic(Request $request, DrawnCovers $covers): JsonResponse
    {
        $token = $this->token($request);
        if (! NewsEngine::draws($token->name)) {
            return AuthenticateNewsroomToken::error(403, 'engine_only', 'Only the engine that writes the football stories of this site may hand in a graphic.');
        }
        $data = $request->validate([
            'section' => ['required', 'string', Rule::in([TransferMirror::SECTION])],
            'alt' => ['required', 'string', 'min:5', 'max:300'],
            'photo' => ['present', 'nullable', 'integer'],
            // Base64 makes three bytes four letters: what is longer than the largest file is refused before it is decoded.
            'image' => ['required', 'string', 'max:'.(4 * (int) ceil((int) config('newsroom_api.media.graphic.max_bytes') / 3))],
        ]);
        $key = 'newsroom-graphics:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, (int) config('newsroom_api.media.graphics_per_hour'))) {
            return AuthenticateNewsroomToken::error(429, 'graphic_hourly_limit', 'Too many graphics in this hour.')->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 3600);
        try {
            return $this->mediaAnswer($covers->take((string) base64_decode($data['image'], true), trim($data['alt']), isset($data['photo']) ? (int) $data['photo'] : null, $this->user($request)));
        } catch (NewsroomRefusal $e) {
            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        }
    }

    /**
     * @param  array{media: \App\Models\Media, created: bool}  $result
     * @param  array<string, bool>  $more
     */
    private function mediaAnswer(array $result, array $more = []): JsonResponse
    {
        $media = $result['media'];

        return response()->json(['media' => [
            'id' => $media->id,
            'status' => $media->status,
            'approved' => $media->status === \App\Models\Media::APPROVED,
            'licence' => $media->license,
            'credit' => $media->credit,
            'alt' => $media->alt,
            'source_url' => $media->source_url,
            'scan_status' => $media->scan_status,
            'caption' => $media->caption,
            'focus' => PhotoFocus::read($media->focus),
            'news_only' => $media->news_only === true,
            'licence_url' => $media->licence_url,
            'taken_year' => $media->taken_year,
        ], 'created' => $result['created']] + $more, $result['created'] ? 201 : 200);
    }

    /**
     * POST /packages/check: a dry run of submission. Runs exactly the submission gates (G1-G5, G7, duplicates) on a
     * package and answers {ok, gates, reasons, content_hash}. Nothing is stored (not even for Idempotency-Key replay:
     * the route's idempotency is "dry-run", so every call runs the gates again), nothing is audited, and a failing check
     * does not count toward the refusal limit that pauses the desk. Same validation and source cap as POST /packages.
     */
    public function check(Request $request): JsonResponse
    {
        $input = (array) $request->json()->all();
        if (($tooMany = $this->tooManySources($input)) !== null) {
            return $tooMany;
        }
        $payload = $this->gates->withCover(PackageRules::validate($input));
        if (($refusal = $this->outsideField($request, null, ...self::sectionsOf($payload))) !== null) {
            return $refusal;
        }
        $report = $this->gates->submissionReport($payload, null, $this->token($request)->id);
        $reasons = [];
        foreach ($report['gates'] as $name => $gate) {
            foreach ($gate['reasons'] as $reason) {
                $reasons[] = $name.': '.$reason;
            }
        }

        return response()->json([
            'ok' => $report['passed'],
            'gates' => $report['gates'],
            'quality' => $report['quality'],
            'reasons' => $reasons,
            'content_hash' => NewsroomPackage::hashPayload($payload),
            'warnings' => PackageRules::warnings($input),
        ] + $this->waitsFor($request, $report));
    }

    /**
     * For the football engine: a refusal that the owner's yes to this very text would lift, told apart from a real one.
     *
     * @param  array{passed: bool, gates: array<string, array{pass: bool, reasons: list<string>}>}  $report
     * @return array{waits_for?: string}
     */
    private function waitsFor(Request $request, array $report): array
    {
        return $this->isFootballs($request) && EditorialGates::waitsForOwner($report) ? ['waits_for' => AskFirst::CODE] : [];
    }

    private function isFootballs(Request $request): bool
    {
        return NewsEngine::behind($this->token($request)->name)->id === NewsEngine::FOOTBALL;
    }

    /** @return array{code: string, message: string, retry_after: null} */
    private static function ownerFirst(string $what): array
    {
        return ['code' => AskFirst::CODE, 'message' => $what, 'retry_after' => null];
    }

    /** POST /packages: store a candidate story and run gates G1-G5 and G7 and duplicate detection. */
    public function submit(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $input = (array) $request->json()->all();
        if (($tooMany = $this->tooManySources($input)) !== null) {
            return $tooMany;
        }
        $payload = $this->gates->withCover(PackageRules::validate($input));
        if (($refusal = $this->outsideField($request, 'Newsroom package', ...self::sectionsOf($payload))) !== null) {
            return $refusal;
        }
        $report = $this->gates->submissionReport($payload, null, $this->token($request)->id);

        $package = NewsroomPackage::query()->create([
            'newsroom_token_id' => $token->id,
            'status' => $report['passed'] ? NewsroomPackage::SUBMITTED : NewsroomPackage::REFUSED,
            'content_hash' => NewsroomPackage::hashPayload($payload),
            'payload' => $payload,
            'changes_article_id' => ($report['gates']['change']['pass'] ?? false) ? $payload['change']['story'] : null,
            'gate_report' => ['submission' => $report],
            'reason' => $this->publisher->firstReason($report),
        ]);

        if ($report['passed']) {
            $this->audit->record('newsroom.submitted', 'Newsroom package #'.$package->id, ['token' => $token->id], $this->user($request));
            $this->limits($request)->resetRefusals('submit');
        } else {
            $this->audit->record('newsroom.refused', 'Newsroom package #'.$package->id, ['stage' => 'submit', 'token' => $token->id, 'reason' => $package->reason], $this->user($request));
            if (! EditorialGates::nobodysFault($report, $this->isFootballs($request))) {
                $this->limits($request)->recordRefusal('submit', 'package #'.$package->id);
            }
            NewsroomIdempotency::markStored($request);
        }

        return response()->json(['package' => $this->packageJson($package), 'warnings' => PackageRules::warnings($input)] + $this->waitsFor($request, $report), $report['passed'] ? 201 : 422);
    }

    /** POST /packages/{id}/verification: the independent verifier's result (gate G6), from a different token. */
    public function verify(Request $request, int $id): JsonResponse
    {
        $token = $this->token($request);
        $package = NewsroomPackage::query()->find($id);
        if ($package === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such package.');
        }
        if (($refusal = $this->outsideField($request, 'Newsroom package #'.$package->id, ...self::sectionsOf($package->payload))) !== null) {
            return $refusal;
        }
        $data = $request->validate([
            'verdict' => ['required', Rule::in(['pass', 'fail'])],
            'unsupported_statements' => ['present', 'array', 'list', 'max:200'],
            'unsupported_statements.*' => ['string', 'max:1000'],
            'neutrality_notes' => ['nullable', 'string', 'max:5000'],
            'content_hash' => ['required', 'string', 'size:64'],
        ]);

        $refuse = function (int $status, string $code, string $message) use ($request, $package, $token): JsonResponse {
            $this->audit->record('newsroom.verification_refused', 'Newsroom package #'.$package->id, ['token' => $token->id, 'reason' => $code], $this->user($request));

            return AuthenticateNewsroomToken::error($status, $code, $message);
        };
        if ((int) $package->newsroom_token_id === (int) $token->id) {
            return $refuse(403, 'same_token', 'A package must be verified with a different token from the one that submitted it.');
        }
        if ($package->status !== NewsroomPackage::SUBMITTED) {
            return $refuse(409, 'wrong_status', 'Only a submitted package can be verified; this one is '.$package->status.'.');
        }
        if (! hash_equals($package->content_hash, strtolower($data['content_hash']))) {
            return $refuse(409, 'hash_mismatch', 'The content_hash does not match the package: the verifier did not read this version.');
        }

        $unsupported = array_values(array_filter(array_map('trim', $data['unsupported_statements']), fn ($s) => $s !== ''));
        $passed = $data['verdict'] === 'pass' && $unsupported === [];
        // The status check above is advisory; this conditional update is the decision. Of two verifications racing for
        // the same package only one moves it out of "submitted", so a recorded fail can never be overwritten by a pass
        // (nor a pass by a fail), and a withdrawn package cannot be verified.
        $recorded = DB::transaction(function () use ($package, $token, $data, $unsupported, $passed) {
            $claimed = NewsroomPackage::query()->whereKey($package->id)->where('status', NewsroomPackage::SUBMITTED)
                ->update(['status' => $passed ? NewsroomPackage::VERIFIED : NewsroomPackage::REFUSED, 'updated_at' => now()]);
            if ($claimed !== 1) {
                return false;
            }
            NewsroomVerification::query()->create([
                'newsroom_package_id' => $package->id,
                'newsroom_token_id' => $token->id,
                'verdict' => $data['verdict'],
                'content_hash' => $package->content_hash,
                'unsupported_statements' => $unsupported,
                'neutrality_notes' => $data['neutrality_notes'] ?? null,
                'passed' => $passed,
            ]);
            $report = (array) $package->gate_report;
            $report['verification'] = ['pass' => $passed, 'reasons' => $passed ? [] : [
                $data['verdict'] !== 'pass' ? 'the verifier\'s verdict is fail' : 'the verifier listed '.count($unsupported).' unsupported statement(s)',
            ]];
            $package->forceFill([
                'verified_by_token_id' => $token->id,
                'status' => $passed ? NewsroomPackage::VERIFIED : NewsroomPackage::REFUSED,
                'gate_report' => $report,
                'reason' => $passed ? null : 'G6: '.$report['verification']['reasons'][0],
            ])->save();

            return true;
        });
        if (! $recorded) {
            $package->refresh();

            return $refuse(409, 'wrong_status', 'Only a submitted package can be verified; this one is '.$package->status.'.');
        }

        if ($passed) {
            $this->audit->record('newsroom.verified', 'Newsroom package #'.$package->id, ['token' => $token->id], $this->user($request));
            $this->limits($request)->resetRefusals('verification');

            return response()->json(['package' => $this->packageJson($package->fresh() ?? $package)]);
        }
        // A fail verdict refuses the package for good (status "refused"), so it no longer counts as an open duplicate.
        $this->audit->record('newsroom.refused', 'Newsroom package #'.$package->id, ['stage' => 'verification', 'code' => 'verification_failed', 'token' => $token->id, 'reason' => $package->reason], $this->user($request));
        $this->limits($request)->recordRefusal('verification', 'verification of package #'.$package->id);
        NewsroomIdempotency::markStored($request);

        return response()->json([
            'error' => ['code' => 'verification_failed', 'message' => (string) $package->reason],
            'package' => $this->packageJson($package->fresh() ?? $package),
        ], 422);
    }

    /**
     * POST /packages/{id}/withdraw: the submitting token takes back a package that is not yet published (submitted,
     * verified or held). A withdrawn package is final and never counts as a duplicate, so the story may be researched
     * again. Audited as newsroom.withdrawn.
     */
    public function withdraw(Request $request, int $id): JsonResponse
    {
        $token = $this->token($request);
        $package = NewsroomPackage::query()->find($id);
        if ($package === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such package.');
        }
        if (($refusal = $this->outsideField($request, 'Newsroom package #'.$package->id, ...self::sectionsOf($package->payload))) !== null) {
            return $refusal;
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        if ((int) $package->newsroom_token_id !== (int) $token->id) {
            return AuthenticateNewsroomToken::error(403, 'not_submitter', 'Only the token that submitted a package may withdraw it.');
        }
        try {
            $withdrawn = $this->publisher->withdraw($package, trim($data['reason']));
        } catch (LockTimeoutException) {
            NewsroomIdempotency::markNothingWritten($request);

            return AuthenticateNewsroomToken::error(503, 'busy', 'A publication is in progress; try again shortly.');
        }
        if (! $withdrawn) {
            $package->refresh();

            return AuthenticateNewsroomToken::error(409, 'not_withdrawable', 'Only a submitted, verified or held package can be withdrawn; this one is '.$package->status.'.');
        }
        $this->audit->record('newsroom.withdrawn', 'Newsroom package #'.$package->id, ['token' => $token->id, 'reason' => Str::limit(trim($data['reason']), 300)], $this->user($request));

        return response()->json(['id' => $package->id, 'status' => NewsroomPackage::WITHDRAWN]);
    }

    /** POST /packages/{id}/publish: gate G8, automatic. */
    public function publish(Request $request, int $id): JsonResponse
    {
        $token = $this->token($request);
        $package = NewsroomPackage::query()->find($id);
        if ($package === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such package.');
        }
        if (($refusal = $this->outsideField($request, 'Newsroom package #'.$package->id, ...self::sectionsOf($package->payload))) !== null) {
            return $refusal;
        }
        // Separation of duties: three different tokens submit, verify and publish each package.
        $verifiers = array_filter([(int) $package->verified_by_token_id, (int) $package->verifications()->value('newsroom_token_id')]);
        $sameToken = match (true) {
            (int) $package->newsroom_token_id === (int) $token->id => 'The token that submitted a package may not publish it.',
            in_array((int) $token->id, $verifiers, true) => 'The token that verified a package may not publish it.',
            default => null,
        };
        if ($sameToken !== null) {
            $this->audit->record('newsroom.publish_refused', 'Newsroom package #'.$package->id, ['token' => $token->id, 'reason' => 'same_token'], $this->user($request));

            return AuthenticateNewsroomToken::error(403, 'same_token', $sameToken);
        }

        try {
            $result = $this->publisher->publish($package, $token);
        } catch (NewsroomRefusal $e) {
            if ($e->status < 500) {
                $this->audit->record('newsroom.publish_refused', 'Newsroom package #'.$package->id, ['token' => $token->id, 'reason' => $e->reason], $this->user($request));
            } else {
                // no_account: refused before anything was written, so the key is released for a retry.
                NewsroomIdempotency::markNothingWritten($request);
            }

            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        } catch (LockTimeoutException) {
            NewsroomIdempotency::markNothingWritten($request);

            return AuthenticateNewsroomToken::error(503, 'busy', 'Another publication is in progress; try again shortly.');
        }
        if ($result['outcome'] === 'refused') {
            NewsroomIdempotency::markStored($request);
        }
        $package = $result['package'];
        $body = ['outcome' => $result['outcome'], 'package' => $this->packageJson($package)];

        return match ($result['outcome']) {
            'published', 'review' => response()->json($body + ['article' => $this->articleJson(Article::query()->findOrFail($package->article_id))], $result['outcome'] === 'published' ? 200 : 202),
            'held' => response()->json($body + ['error' => ['code' => $result['block']['code'] ?? 'held', 'message' => $result['block']['message'] ?? 'held']],
                in_array($result['block']['code'] ?? '', ['daily_limit', 'movement_daily_limit', 'change_daily_limit', 'min_gap'], true) ? 429 : 423,
                ($result['block']['retry_after'] ?? null) !== null ? ['Retry-After' => (string) $result['block']['retry_after']] : []),
            default => response()->json($body + $this->waitsFor($request, $package->gate_report['publication']), 422),
        };
    }

    /** POST /stories/{id}/corrections: a correction, clarification, update, editor's note or retraction (public, permanent). */
    public function correct(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Correction::TYPES))],
            'note' => ['required', 'string', 'min:10', 'max:3000'],
            // PR 79 review, PR79-2: the story revision the correction's check read; 409 when the story changed since.
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);
        $checkedRevision = isset($data['revision']) ? (int) $data['revision'] : null;
        unset($data['revision']);
        [$article, $refusal] = $this->ownStory($request, $id, 'manageCorrections');
        if ($refusal !== null) {
            return $refusal;
        }
        $this->refuseMovementAddress($article, 'note', $data['note']);
        // Security audit 2026-12, NM-SEC-01: the kill switch and the pause stop corrections too, and the daily limits
        // are the server's, not only the runner's.
        if (($block = $this->limits($request)->storyChangeBlock()) !== null) {
            return self::deskBlocked($block);
        }

        $publishedAt = now();
        try {
            $correction = Cache::lock('newsroom-corrections', 10)->block(5, function () use ($data, $article, $request, $publishedAt, $checkedRevision) {
                // PR 79 review: checked again once the lock is held, so a pause set by a retraction filed while this
                // request waited (or the owner switching the desk off meanwhile) stops it too.
                $block = $this->limits($request)->storyChangeBlock()
                    ?? self::revisionBlock($checkedRevision, (int) Article::query()->whereKey($article->id)->value('revision'))
                    ?? $this->noteBlock($request, $article, $data['type'], $data['note'])
                    ?? $this->limits($request)->correctionLimitBlock((int) $this->user($request)->id, $data['type'] === 'retraction');

                if ($block !== null) {
                    return $block;
                }
                $correction = Correction::query()->create($data + ['article_id' => $article->id, 'user_id' => $this->user($request)->id, 'published_at' => $publishedAt]);
                // Written down while the lock is held: the notes of each engine are counted from the log (NewsroomDesk).
                $this->audit->record('article.correction_added', $article, ['type' => $correction->type, 'token' => $this->token($request)->id], $this->user($request));

                return $correction;
            });
        } catch (LockTimeoutException) {
            // Nothing was written: the key is freed, so the runner's retry with the same key runs the request again.
            NewsroomIdempotency::markNothingWritten($request);

            return AuthenticateNewsroomToken::error(503, 'busy', 'Another correction is being filed; try again shortly.');
        }
        if (is_array($correction)) {
            if ($correction['code'] === AskFirst::CODE && $data['type'] === 'retraction') {
                // The story is still on the site and its own desk says that it is wrong: nothing more until the owner has looked.
                $this->limits($request)->pause('retraction requested on AI story #'.$article->id.' (note not filed: '.AskFirst::CODE.')');
            }

            return self::deskBlocked($correction);
        }
        // A correction is a content change for readers and search engines (dateModified), as in the newsroom screen.
        Article::query()->whereKey($article->id)->update(['content_updated_at' => now()]);
        $this->cache->bump();

        return response()->json(['correction' => ['id' => $correction->id, 'type' => $correction->type, 'published_at' => $publishedAt->toIso8601String()],
            'desk_paused' => $this->limits($request)->pausedReason() !== null], 201);
    }

    /** @return array{code: string, message: string, retry_after: null}|null why this note waits for the owner */
    private function noteBlock(Request $request, Article $article, string $type, string $note): ?array
    {
        return TransferProof::noteWaits($article, $type, $note, $this->token($request)->id)
            ? self::ownerFirst('Readers would see this note at once, so the owner must say yes to it first.') : null;
    }

    /**
     * Review round 1, finding 4: a correction note is published at once, so it may not name the address of a movement's
     * own website (config autonomist_movements.movement_domains, or the website of a statement of this story that sits
     * on the movement's own site), as the gates refuse in the story itself (G7).
     */
    private function refuseMovementAddress(Article $article, string $field, string $text): void
    {
        // Round 2, finding 11: only sources marked as on a movement's site (true; not a reprint, not unknown). Final review
        // of 49161a7: the same websites the page keeps unlinked (ArticleSource::movementDomainsIn), so a mark on a known
        // independent outlet or a shared host (vanguardngr.com, facebook.com) never makes naming that website a refusal.
        // Round 8 of PR 62: but never the page itself of a source readers see unlinked ("facebook.com/ipob/posts/1"), with
        // or without "https://" or "www." (ReaderText, the one check for text readers see, also applied when it is shown).
        $reader = ReaderText::forSources(ArticleSource::query()->where('article_id', $article->id)->get());
        $named = $reader->named($text);
        if ($named !== null && $reader->isPage($named)) {
            throw ValidationException::withMessages([$field => 'The '.$field.' names the address of a source of this story that readers see unlinked ('.$named.'); name the outlet or the movement instead, never that page\'s address.']);
        }
        if ($named !== null) {
            throw ValidationException::withMessages([$field => 'The '.$field.' names the address of a movement\'s own website ('.$named.'); movement websites are never named or linked to readers.']);
        }
    }

    /** POST /stories/{id}/unpublish: archive (the page answers 410) with a reason; a retraction also pauses the desk. */
    public function unpublish(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'retraction' => ['nullable', 'boolean'],
        ]);
        [$article, $refusal] = $this->ownStory($request, $id, 'update', true);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($request->boolean('retraction')) {
            // A retraction's reason is published as its note.
            $this->refuseMovementAddress($article, 'reason', $data['reason']);
        }
        $desk = $this->user($request);
        $token = $this->token($request);
        // NM-SEC-01, PR 79 review PR79-1: a take-down is never limited or refused by the desk state; only the retraction
        // note counts towards the server's daily limit. At the limit the story still goes down and the desk is paused
        // (below); only the note is not filed.
        // PR 79 round 3, PR79-R2-6: the take-down is logged once, when the story actually goes down; a repeated call (the
        // runner's busy retry) on a story that is already archived is marked as a retry instead.
        $alreadyDown = $article->status === ArticleStatus::Archived;
        if (! $alreadyDown) {
            $input = $this->workflow->currentInput($article);
            $input['status'] = ArticleStatus::Archived->value;
            $article = $this->workflow->update($desk, $article, $input, $article->revision, 'newsroom_unpublished');
            $this->audit->record('newsroom.unpublished', $article, ['token' => $token->id, 'reason' => Str::limit($data['reason'], 300)], $desk);
        }
        $retractionNotFiled = false;
        if ($request->boolean('retraction')) {
            try {
                $retraction = Cache::lock('newsroom-corrections', 10)->block(5, function () use ($request, $desk, $article, $token, $data) {
                    $block = $this->noteBlock($request, $article, 'retraction', $data['reason']) ?? $this->limits($request)->correctionLimitBlock((int) $desk->id, true);
                    if ($block !== null) {
                        return $block;
                    }
                    $note = Correction::query()->create(['article_id' => $article->id, 'user_id' => $desk->id, 'type' => 'retraction', 'note' => $data['reason'], 'published_at' => now()]);
                    $this->audit->record('article.correction_added', $article, ['type' => 'retraction', 'token' => $token->id], $desk);

                    return $note;
                });
            } catch (LockTimeoutException) {
                $retraction = null;
            }
            if (! $retraction instanceof Correction) {
                // The story is down either way (that already happened and is audited); only the note was not filed: the
                // daily retraction limit is reached, or another correction held the lock.
                $this->audit->record('newsroom.retraction_not_filed', $article, ['token' => $token->id, 'reason' => $retraction['code'] ?? 'busy'] + ($alreadyDown ? ['retry' => true] : []), $desk);
                $retractionNotFiled = true;
                // Fail closed: a retraction stops the desk until the owner resumes it whether or not its note was filed
                // (a filed note pauses it through the Correction model hook).
                $this->limits($request)->pause('retraction requested on AI story #'.$article->id.' (note not filed: '.($retraction['code'] ?? 'busy').')');
                if ($retraction === null) {
                    // PR 79 review, PR79-5: a busy lock is "not now": a retryable 503 that frees the Idempotency-Key, so
                    // the runner's retry with the same key files the note. Repeating the call is safe: the story is
                    // already archived, so the retry only files the note.
                    $this->cache->bump();
                    NewsroomIdempotency::markNothingWritten($request);

                    return AuthenticateNewsroomToken::error(503, 'busy', 'The story is down and the desk is paused; another correction held the lock, so the retraction note was not filed yet. Send the same request again shortly.');
                }
            }
        }
        $this->cache->bump();

        return response()->json(['article' => $this->articleJson($article->fresh() ?? $article), 'desk_paused' => $this->limits($request)->pausedReason() !== null]
            + ($retractionNotFiled ? ['retraction_filed' => false] : []));
    }

    /** POST /stories/{id}/restore: roll the story back to an earlier revision, as a new revision. */
    public function restore(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['revision_id' => ['required', 'integer', 'min:1']]);
        [$article, $refusal] = $this->ownStory($request, $id, 'update', true);
        if ($refusal !== null) {
            return $refusal;
        }
        // NM-SEC-01: a restore changes the text readers see, so the kill switch and the pause stop it.
        if (($block = $this->limits($request)->storyChangeBlock()) !== null) {
            return self::deskBlocked($block);
        }
        $revision = ArticleRevision::query()->whereKey((int) $data['revision_id'])->where('article_id', $article->id)->first();
        if ($revision === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such revision of this story.');
        }
        // An older version brings its section back too, and that may be the other engine's.
        $section = Category::query()->whereKey($revision->snapshot['category_id'] ?? $article->category_id)->value('slug');
        if (($refusal = $this->outsideField($request, $article, (string) $section)) !== null) {
            return $refusal;
        }
        $older = (array) $revision->snapshot;
        if (TransferProof::olderTextWaits(['section' => (string) $section, 'headline' => (string) ($older['title'] ?? ''), 'summary' => (string) ($older['excerpt'] ?? ''), 'format' => $article->football_format,
            'transfer_status' => $article->transfer_status, 'deal' => $article->deal()], $this->token($request)->id)) {
            return self::deskBlocked(self::ownerFirst('This would put an older text before readers, so the owner, or a person on the staff, brings it back in the office.'));
        }
        $desk = $this->user($request);
        try {
            // PR 79 review, PR79-4: restores are counted and serialised like corrections. The desk state is checked again
            // once the lock is held; a restore may not bring back text from before the story's latest correction (that
            // would put back what the correction disowned); and there is a daily limit (newsroom_api.restore_daily_limit).
            // Commit security review of eb14a38: the same lock as corrections and retraction notes, so no correction can
            // be filed between the check and the restore; and a revision from the same second as the correction counts
            // as before it (timestamps have whole seconds; refusing is the safe side).
            $restored = Cache::lock('newsroom-corrections', 10)->block(5, function () use ($article, $revision, $desk, $request) {
                $latestCorrection = Correction::query()->where('article_id', $article->id)->max('created_at');
                $block = $this->limits($request)->storyChangeBlock()
                    ?? ($latestCorrection !== null && $revision->created_at !== null && $revision->created_at->lte(Carbon::parse((string) $latestCorrection))
                        ? ['code' => 'restore_before_correction', 'message' => 'That revision is older than the story\'s latest correction, so restoring it would bring back corrected text.', 'retry_after' => null]
                        : null)
                    ?? $this->limits($request)->restoreLimitBlock((int) $desk->id);
                if ($block !== null) {
                    return $block;
                }
                $article = $this->workflow->restore($desk, $article, $revision, $article->revision);
                $this->audit->record('newsroom.restored', $article, ['token' => $this->token($request)->id, 'revision' => $revision->id], $desk);

                return $article;
            });
        } catch (LockTimeoutException) {
            NewsroomIdempotency::markNothingWritten($request);

            return AuthenticateNewsroomToken::error(503, 'busy', 'Another restore or correction is in progress; try again shortly.');
        }
        if (is_array($restored)) {
            return self::deskBlocked($restored);
        }

        return response()->json(['article' => $this->articleJson($restored)]);
    }

    /**
     * GET /stories/uncovered?days=&limit=: this desk's live stories that have no image at all (no cover, no
     * illustration) and that no person has edited, with what the image-rights agent needs to choose a photo (the text
     * readers see and the sources' outlets and titles). At most 50, from the last 60 days.
     */
    public function uncovered(Request $request, NewsroomCovers $covers): JsonResponse
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:60'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $stories = $covers->uncovered($this->user($request), (int) ($data['days'] ?? 30), (int) ($data['limit'] ?? 20), $this->token($request));
        $sources = ArticleSource::query()->whereIn('article_id', $stories->pluck('id'))->orderBy('position')->get()->groupBy('article_id');

        return response()->json(['stories' => $stories->map(fn (Article $a) => [
            'id' => $a->id,
            'revision' => $a->revision,
            'title' => $a->title,
            'summary' => $a->excerpt,
            'body' => Str::limit((string) $a->body, 12000, ''),
            'section' => $a->category->slug,
            'kind' => $a->kind->value,
            'url' => $a->url(),
            'published_at' => ($a->first_published_at ?? $a->publish_at)?->toIso8601String(),
            // A source readers see unlinked is never named by its address here either (ArticleSource::isShownUnlinked: a
            // movement's statement, a movement's website, a publisher naming a movement; final review of f0f844a).
            'sources' => self::sourcesForAgents($sources[$a->id] ?? collect()),
        ])->values()->all()]);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ArticleSource>  $sources  one story's sources
     * @return list<array{outlet: ?string, title: string, url: ?string}>
     */
    private static function sourcesForAgents(\Illuminate\Support\Collection $sources): array
    {
        $domains = ArticleSource::movementDomainsIn($sources);
        // Titles and publishers as readers see them (round 8 of PR 62): one naming a movement website's address, or the
        // page of a source readers see unlinked, is withheld here as on the page (ReaderText).
        $terms = ReaderText::forSources($sources)->terms();

        return $sources->map(fn (ArticleSource $s) => [
            'outlet' => $s->readerText('publisher', $terms), 'title' => $s->readerText('title', $terms) ?? 'Title withheld',
            'url' => $s->isShownUnlinked($sources, $domains) ? null : $s->url,
        ])->values()->all();
    }

    /**
     * POST /stories/{id}/cover-proposals (research token, media:submit): step 1 of a cover for this desk's live story
     * that has none (NewsroomCovers::propose). Imports and gates a Wikimedia Commons photo and stores it as a proposal
     * waiting for its independent check; readers see nothing yet. 201 with the proposal and its content_hash.
     */
    public function proposeCover(Request $request, int $id, NewsroomCovers $covers): JsonResponse
    {
        $data = $request->validate([
            'file_url' => ['required', 'string', 'max:500'],
            'alt' => ['required', 'string', 'min:5', 'max:300'],
            'caption' => ['nullable', 'string', 'max:500'],
            'revision' => ['nullable', 'integer', 'min:1'],
        ]);
        [$article, $refusal] = $this->coverStory($request, $id);
        if ($refusal !== null) {
            return $refusal;
        }
        try {
            $result = $covers->propose($article, trim($data['file_url']), trim($data['alt']), isset($data['caption']) ? trim($data['caption']) : null,
                isset($data['revision']) ? (int) $data['revision'] : null, $this->user($request), $this->token($request));
        } catch (NewsroomRefusal $e) {
            if ($e->status >= 500) {
                // commons_unavailable: refused before anything was stored, so the key is released for a retry.
                NewsroomIdempotency::markNothingWritten($request);
            }

            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        }

        return response()->json(['proposal' => $this->proposalJson($result['proposal'], $result['media']), 'media_created' => $result['created']], 201);
    }

    /**
     * POST /cover-proposals/{id}/verification (verify token, stories:verify): step 2, the independent check of a
     * proposed cover, from a token that did not propose it, bound to the proposal's content_hash.
     */
    public function verifyCover(Request $request, int $id, NewsroomCovers $covers): JsonResponse
    {
        $proposal = NewsroomCoverProposal::query()->with('media')->find($id);
        if ($proposal === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such cover proposal.');
        }
        if (($refusal = $this->outsideField($request, $proposal->article, $proposal->article->category->slug)) !== null) {
            return $refusal;
        }
        $data = $request->validate([
            'verdict' => ['required', Rule::in(['pass', 'fail'])],
            'problems' => ['present', 'array', 'list', 'max:50'],
            'problems.*' => ['string', 'max:1000'],
            'content_hash' => ['required', 'string', 'size:64'],
        ]);
        try {
            $proposal = $covers->verify($proposal, $data['verdict'], $data['content_hash'], $data['problems'], $this->user($request), $this->token($request));
        } catch (NewsroomRefusal $e) {
            return AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
        }

        return response()->json(['proposal' => $this->proposalJson($proposal, $proposal->media)]);
    }

    /**
     * POST /stories/{id}/cover (publish token, stories:cover) with {proposal_id}: step 3, a cover that passed its
     * independent check goes on the story (NewsroomCovers::attach), from a token that neither proposed nor checked it.
     */
    public function cover(Request $request, int $id, NewsroomCovers $covers): JsonResponse
    {
        $data = $request->validate(['proposal_id' => ['required', 'integer', 'min:1']]);
        [$article, $refusal] = $this->coverStory($request, $id);
        if ($refusal !== null) {
            return $refusal;
        }
        if (TransferProof::pictureWaits($this->token($request)->id)) {
            return self::deskBlocked(self::ownerFirst('The owner is asked before anything about football changes for readers, so he, or a person on the staff, gives this story its picture in the office.'));
        }
        $proposal = NewsroomCoverProposal::query()->find((int) $data['proposal_id']);
        if ($proposal === null) {
            return AuthenticateNewsroomToken::error(404, 'not_found', 'No such cover proposal.');
        }
        try {
            $result = $covers->attach($article, $proposal, $this->user($request), $this->token($request));
        } catch (NewsroomRefusal $e) {
            $error = AuthenticateNewsroomToken::error($e->status, $e->reason, $e->getMessage());
            if ($e->reason === 'cover_daily_limit') {
                $error->headers->set('Retry-After', (string) max(60, now()->diffInSeconds(now()->addDay()->startOfDay())));
            }

            return $error;
        } catch (LockTimeoutException) {
            NewsroomIdempotency::markNothingWritten($request);

            return AuthenticateNewsroomToken::error(503, 'busy', 'A publication is in progress; try again shortly.');
        }

        return response()->json([
            'article' => $this->articleJson($result['article']),
            'proposal' => $this->proposalJson($result['proposal'], $result['media']),
        ]);
    }

    /**
     * The story for a cover step: the account may add covers, and the story is this desk's own and no person has
     * edited it.
     *
     * @return array{0: Article, 1: null}|array{0: null, 1: JsonResponse}
     */
    private function coverStory(Request $request, int $id): array
    {
        if (Gate::forUser($this->user($request))->denies('newsroom.ai_cover')) {
            return [null, AuthenticateNewsroomToken::error(403, 'forbidden', 'The newsroom account may not add covers.')];
        }

        return $this->ownStory($request, $id, 'update', true);
    }

    /** @return array<string, mixed> */
    private function proposalJson(NewsroomCoverProposal $proposal, Media $media): array
    {
        return [
            'id' => $proposal->id,
            'article_id' => $proposal->article_id,
            'status' => $proposal->status,
            'story_revision' => $proposal->story_revision,
            'content_hash' => $proposal->content_hash,
            'reason' => $proposal->reason,
            'media' => ['id' => $media->id, 'licence' => $media->license, 'credit' => $media->credit, 'alt' => $media->alt, 'caption' => $media->caption, 'source_url' => $media->source_url],
        ];
    }

    /**
     * The story, when it exists and is one this desk wrote (never a person's story), and the policy allows $ability.
     * With $untouched (unpublish, restore), also refused with 403 staff_edited once a person has saved a content
     * revision of it (Article::editedByStaff); corrections do not ask for $untouched.
     *
     * @return array{0: Article, 1: null}|array{0: null, 1: JsonResponse}
     */
    /**
     * 423 for a switched-off or paused desk, 429 (with Retry-After) for a daily limit (NewsroomDesk::storyChangeBlock,
     * correctionLimitBlock). Neither is stored by NewsroomIdempotency, so the same key may be tried again later.
     *
     * @param  array{code: string, message: string, retry_after: int|null}  $block
     */
    private static function deskBlocked(array $block): JsonResponse
    {
        $status = match (true) {
            in_array($block['code'], ['conflict', 'restore_before_correction', AskFirst::CODE], true) => 409,
            str_ends_with($block['code'], '_limit') => 429,
            default => 423,
        };
        $response = AuthenticateNewsroomToken::error($status, $block['code'], $block['message']);
        if ($block['retry_after'] !== null) {
            $response->headers->set('Retry-After', (string) $block['retry_after']);
        }

        return $response;
    }

    /**
     * PR 79 review, PR79-2: a 409 when the caller names the revision its check read and the story has moved on since.
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    private static function revisionBlock(?int $checked, int $current): ?array
    {
        if ($checked === null || $checked === $current) {
            return null;
        }

        return ['code' => 'conflict', 'message' => 'The story changed after it was checked (revision '.$current.', not '.$checked.'). Check it again first.', 'retry_after' => null];
    }

    private function ownStory(Request $request, int $id, string $ability, bool $untouched = false): array
    {
        $article = Article::query()->find($id);
        if ($article === null) {
            return [null, AuthenticateNewsroomToken::error(404, 'not_found', 'No such story.')];
        }
        $desk = $this->user($request);
        if ((int) $article->user_id !== (int) $desk->id || ! $article->ai_generated || Gate::forUser($desk)->denies($ability, $article)) {
            $this->audit->record('newsroom.forbidden', $article, ['token' => $this->token($request)->id, 'route' => (string) $request->route()?->getName()], $desk);

            return [null, AuthenticateNewsroomToken::error(403, 'forbidden', 'The automated newsroom may act only on its own stories.')];
        }
        if (($refusal = $this->outsideField($request, $article, $article->category->slug)) !== null) {
            return [null, $refusal];
        }
        if ($untouched && $article->editedByStaff()) {
            $this->audit->record('newsroom.forbidden', $article, ['token' => $this->token($request)->id, 'route' => (string) $request->route()?->getName(), 'reason' => 'staff_edited'], $desk);

            return [null, AuthenticateNewsroomToken::error(403, 'staff_edited', 'A person on our staff has edited this story, so the automated newsroom may no longer unpublish or restore it. Corrections are still possible.')];
        }

        return [$article, null];
    }

    /**
     * 422 too_many_sources when a package lists more sources than G1 may fetch (config gates.max_sources): refused
     * before validation and before any fetch, not stored, not counted as a gate refusal.
     *
     * @param  array<string, mixed>  $input
     */
    private function tooManySources(array $input): ?JsonResponse
    {
        $max = (int) config('newsroom_api.gates.max_sources');
        if (is_array($input['sources'] ?? null) && count($input['sources']) > $max) {
            return AuthenticateNewsroomToken::error(422, 'too_many_sources', 'A package may list at most '.$max.' sources; this one lists '.count($input['sources']).'.');
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function packageJson(NewsroomPackage $package): array
    {
        return [
            'id' => $package->id,
            'status' => $package->status,
            'content_hash' => $package->content_hash,
            'reason' => $package->reason,
            'gates' => $package->gate_report,
            'article_id' => $package->article_id,
            'created_at' => $package->created_at?->toIso8601String(),
            'published_at' => $package->published_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function articleJson(Article $article): array
    {
        return [
            'id' => $article->id,
            'slug' => $article->slug,
            'status' => $article->status->value,
            'revision' => $article->revision,
            'url' => $article->url(),
            'ai_generated' => $article->ai_generated,
            'lead_media_id' => $article->lead_media_id,
        ];
    }

    /**
     * Null when the key of this request may touch stories of all these sections, otherwise the refusal (audited, unless there
     * is no subject). Once there are two engines, football's keys work on the football stories and all others on the rest.
     */
    private function outsideField(Request $request, Article|string|null $subject, string ...$sections): ?JsonResponse
    {
        $token = $this->token($request);
        if (array_filter($sections, fn (string $section) => ! NewsEngine::inField($token->name, $section)) === []) {
            return null;
        }
        if ($subject !== null) {
            $this->audit->record('newsroom.forbidden', $subject, ['token' => $token->id, 'route' => (string) $request->route()?->getName(), 'reason' => 'other_engine'], $this->user($request));
        }

        return AuthenticateNewsroomToken::error(403, 'other_engine', 'Football stories (section '.TransferMirror::SECTION.') are the football engine\'s, and all others the live newsroom\'s. This token is the other one\'s.');
    }

    /**
     * Where a package stands: its own section, and the one of the story that it changes.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function sectionsOf(array $payload): array
    {
        $story = isset($payload['change']) ? Article::query()->with('category')->find((int) $payload['change']['story']) : null;

        return [(string) ($payload['section'] ?? ''), ...($story === null ? [] : [$story->category->slug])];
    }

    /** The pause and the numbers of the day of the engine whose key this is. */
    private function limits(Request $request): NewsroomDesk
    {
        return $this->desk->for(NewsEngine::behind($this->token($request)->name));
    }

    private function token(Request $request): NewsroomToken
    {
        $token = $request->attributes->get('newsroom_token');
        abort_unless($token instanceof NewsroomToken, 401);

        return $token;
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_system, 401);

        return $user;
    }
}
