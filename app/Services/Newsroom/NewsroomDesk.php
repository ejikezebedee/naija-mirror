<?php

namespace App\Services\Newsroom;

use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\NewsEngine\NewsEngine;
use App\Services\NewsroomNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The automated newsroom's switch, limits and pause (settings `newsroom.ai_*`, defaults in config/newsroom_api.php).
 *
 * - kill switch: `newsroom.ai_enabled` (off by default);
 * - daily limit (default 30) and minimum gap between publications (default 120 s), counted from published packages;
 * - the Movements desk switch `newsroom.ai_movements_desk` (DeskSections::movementsDeskOn) and the separate daily cap
 *   for movement stories `newsroom.ai_movement_daily_limit` (default 15 since MV-10, 0 = no separate cap; owner
 *   decisions of 2026-12-12: the cap keeps general news in the run, it is not a limit on the movements' news);
 * - covers for live stories without a photo (NewsroomCovers): at most `cover_daily_limit` (default 12) attached a day,
 *   counted from attached cover proposals; their refusals are counted at their own stage, "cover";
 * - automatic pause after `refusals_to_pause` server refusals in a row at one stage (default 5; failed verifications:
 *   `refusals_to_pause_verification`, default 25), or any retraction of an
 *   AI story; only the owner (screen or `php artisan newsroom:resume`) lifts it. Each stage (submit, verification,
 *   publish) keeps its own count, set back to 0 only by a success at that same stage (an accepted submission, a passing
 *   verification, a publication). So the verification pass that comes just before each publish cannot clear the count of
 *   publication refusals, and accepted submissions cannot clear the count of failed verifications;
 * - two engines: once football has keys of its own (NewsEngine::apart), each engine has its own pause, its own refusals in
 *   a row and its own count of the day, held against the same limits (for()). The switch and the numbers of the limits stay
 *   shared. Without for() this is the live newsroom's desk;
 * - these settings are read from the database on every call (Setting::uncached), never from the settings cache, so a
 *   stale cached copy can never hide a pause or a switched-off desk.
 */
class NewsroomDesk
{
    public const KEYS = ['enabled', 'daily_limit', 'gap_seconds', 'paused_reason', 'refusals_submit', 'refusals_verification', 'refusals_publish',
        'refusals_cover', 'movements_desk', 'movement_daily_limit', 'football_paused_reason', 'football_refusals_submit', 'football_refusals_verification',
        'football_refusals_publish', 'football_refusals_cover'];

    /** The stages whose server refusals are counted, each on its own (cover: covers for live stories, NewsroomCovers). */
    public const STAGES = ['submit', 'verification', 'publish', 'cover'];

    private bool $football = false;

    public function __construct(private readonly AuditLogger $audit, private readonly NewsroomNotifier $notifier) {}

    /** The desk as this engine has it. While the site has one automated newsroom, both have the same. */
    public function for(NewsEngine $engine): static
    {
        $football = $engine->id === NewsEngine::FOOTBALL && NewsEngine::apart();
        if ($football === $this->football) {
            return $this;
        }
        $desk = clone $this;
        $desk->football = $football;

        return $desk;
    }

    /** @return non-empty-list<static> the desk of each engine, the live newsroom's first */
    public function all(): array
    {
        return [$this->for(new NewsEngine), ...(NewsEngine::apart() ? [$this->for(new NewsEngine(NewsEngine::FOOTBALL))] : [])];
    }

    /** What this desk is called in a sentence. */
    public function name(): string
    {
        return NewsEngine::apart() ? (new NewsEngine($this->football ? NewsEngine::FOOTBALL : NewsEngine::NEWS))->word('who') : 'automated newsroom';
    }

    /** The name of the setting that holds this for this engine alone. */
    private function own(string $setting): string
    {
        return ($this->football ? 'football_' : '').$setting;
    }

    /** @return list<int> the ids of football's keys, old ones too */
    private static function footballKeys(): array
    {
        return NewsroomToken::query()->get(['id', 'name'])->filter(fn (NewsroomToken $token) => NewsEngine::behind($token->name)->id === NewsEngine::FOOTBALL)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * Only what this engine handed in.
     *
     * @template TModel of NewsroomPackage|NewsroomCoverProposal
     *
     * @param  Builder<TModel>  $all
     * @return Builder<TModel>
     */
    private function handedIn(Builder $all): Builder
    {
        return NewsEngine::apart() ? $all->whereIn('newsroom_token_id', self::footballKeys(), not: ! $this->football) : $all;
    }

    /**
     * How often football did this since midnight, by the keys in the audit log.
     *
     * @param  (callable(array<string, mixed>): bool)|null  $which
     */
    private static function byFootball(string $event, int $deskUserId, ?callable $which = null): int
    {
        $keys = self::footballKeys();

        return self::logged($event, $deskUserId)->get(['id', 'context'])->map(fn (AuditLog $log) => (array) $log->getAttribute('context'))
            ->filter(fn (array $context) => in_array((int) ($context['token'] ?? 0), $keys, true) && ($which === null || $which($context)))->count();
    }

    /** @return Builder<AuditLog> */
    private static function logged(string $event, int $deskUserId): Builder
    {
        return AuditLog::query()->where('event', $event)->where('user_id', $deskUserId)->where('created_at', '>=', now()->startOfDay()->utc()->format('Y-m-d H:i:s'));
    }

    /** This engine's part of a number that counts both. */
    private function part(int $all, string $event, int $deskUserId, ?callable $which = null): int
    {
        if (! NewsEngine::apart()) {
            return $all;
        }
        $football = self::byFootball($event, $deskUserId, $which);

        return $this->football ? $football : $all - $football;
    }

    public function enabled(): bool
    {
        return (bool) Setting::uncached('newsroom.ai_enabled', (bool) config('newsroom_api.enabled'));
    }

    public function dailyLimit(): int
    {
        return (int) Setting::uncached('newsroom.ai_daily_limit', (int) config('newsroom_api.daily_limit'));
    }

    public function gapSeconds(): int
    {
        return (int) Setting::uncached('newsroom.ai_gap_seconds', (int) config('newsroom_api.min_gap_seconds'));
    }

    /** The owner's Movements desk switch (DeskSections::movementsDeskOn). */
    public function movementsDesk(): bool
    {
        return DeskSections::movementsDeskOn();
    }

    /** At most this many movement stories a day (published or sent to review); 0 means no separate cap. */
    public function movementDailyLimit(): int
    {
        return max(0, (int) Setting::uncached('newsroom.ai_movement_daily_limit', (int) config('newsroom_api.sections.movement_daily_limit', 15)));
    }

    /**
     * Movement stories published (or sent to review) by the API since midnight, app time: packages marked
     * `movement: true` (the server refuses an unmarked movement story while the desk is open).
     */
    public function movementsPublishedToday(): int
    {
        return $this->handedIn(NewsroomPackage::query())->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])
            ->whereNull('changes_article_id')->where('published_at', '>=', now()->startOfDay())->get(['id', 'payload'])
            ->filter(fn (NewsroomPackage $package) => (($package->payload ?? [])['movement'] ?? null) === true)->count();
    }

    public function pausedReason(): ?string
    {
        // A pause from the time of one newsroom holds for football too, until football has a state of its own.
        $reason = Setting::uncached('newsroom.ai_'.($this->football && self::footballHasState() ? 'football_' : '').'paused_reason');

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    private static function footballHasState(): bool
    {
        return Setting::query()->whereKey('newsroom.ai_football_paused_reason')->exists();
    }

    /**
     * Pauses this desk (or ends its pause). Before the live newsroom's pause changes, football's own state is written down as
     * it is, so that only football ends it; and while there is one newsroom, football keeps the state of that one.
     */
    private function setPause(?string $reason, ?int $userId = null): void
    {
        if (! $this->football) {
            $kept = self::footballHasState();
            if (NewsEngine::apart() && ! $kept) {
                $this->put('football_paused_reason', $this->pausedReason(), $userId);
            }
            if (! NewsEngine::apart() && $kept) {
                $this->put('football_paused_reason', $reason, $userId);
            }
        }
        $this->put($this->own('paused_reason'), $reason, $userId);
    }

    /** Refusals in a row at one stage; without a stage, the highest of the stages (the one closest to a pause). */
    public function refusals(?string $stage = null): int
    {
        if ($stage === null) {
            return max(array_map(fn (string $s) => $this->refusals($s), self::STAGES));
        }

        return (int) Setting::uncached('newsroom.ai_'.$this->own('refusals_'.$this->stage($stage)), 0);
    }

    public function put(string $name, mixed $value, ?int $userId = null): void
    {
        if (! in_array($name, self::KEYS, true)) {
            throw new \InvalidArgumentException('Unknown newsroom setting "'.$name.'".');
        }
        Setting::put('newsroom.ai_'.$name, $value, $userId);
    }

    /** Live stories updated or corrected by a package since midnight, app time. */
    public function changesToday(): int
    {
        return $this->handedIn(NewsroomPackage::query())->where('status', NewsroomPackage::PUBLISHED)->whereNotNull('changes_article_id')
            ->where('published_at', '>=', now()->startOfDay())->count();
    }

    public function changeDailyLimit(): int
    {
        return max(0, (int) config('newsroom_api.change_daily_limit'));
    }

    /**
     * Null when the desk may change the text of one more live story now. Changes are no new stories: they have their own
     * daily limit and no pause between two.
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function changeBlock(): ?array
    {
        if (($block = $this->storyChangeBlock()) !== null || $this->changesToday() < $this->changeDailyLimit()) {
            return $block;
        }

        return ['code' => 'change_daily_limit', 'message' => 'The daily limit of '.$this->changeDailyLimit().' changed stories is reached.',
            'retry_after' => (int) max(60, now()->diffInSeconds(now()->addDay()->startOfDay()))];
    }

    /** Stories published (or sent to review) by the API since midnight, app time. */
    public function publishedToday(): int
    {
        return $this->handedIn(NewsroomPackage::query())->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])
            ->whereNull('changes_article_id')->where('published_at', '>=', now()->startOfDay())->count();
    }

    /** @return array{last:?string,hour:int,burst:int} Only actual new publications, excluding edits and review. */
    public function publicationWindow(): array
    {
        $now = now();
        $published = $this->handedIn(NewsroomPackage::query())->where('status', NewsroomPackage::PUBLISHED)
            ->whereNull('changes_article_id')->where('published_at', '<=', $now);
        $last = (clone $published)->latest('published_at')->first(['published_at'])?->published_at;
        $counts = $published->where('published_at', '>', $now->copy()->subHour())->toBase()
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN published_at > ? THEN 1 ELSE 0 END) AS burst', [$now->copy()->subMinutes(10)])
            ->first();

        return ['last' => $last?->utc()->toDateTimeString(), 'hour' => (int) ($counts->total ?? 0), 'burst' => (int) ($counts->burst ?? 0)];
    }

    /** At most this many covers attached to live stories a day (config newsroom_api.cover_daily_limit; 0 = none). */
    public function coverDailyLimit(): int
    {
        return max(0, (int) config('newsroom_api.cover_daily_limit', 12));
    }

    /** Covers attached to live stories since midnight, app time. */
    public function coversAttachedToday(): int
    {
        return $this->handedIn(NewsroomCoverProposal::query())->where('status', NewsroomCoverProposal::ATTACHED)->where('attached_at', '>=', now()->startOfDay())->count();
    }

    /**
     * Null when the desk may change a live story now (a correction note or a restore); otherwise why not. The kill switch
     * and the pause stop every automated write that readers see, not only new stories (security audit 2026-12,
     * NM-SEC-01). Taking a story down (unpublish) is the safe direction and is not blocked here.
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function storyChangeBlock(): ?array
    {
        if (! $this->enabled()) {
            return ['code' => 'desk_disabled', 'message' => 'The automated newsroom is switched off.', 'retry_after' => null];
        }
        if (($reason = $this->pausedReason()) !== null) {
            return ['code' => 'desk_paused', 'message' => 'The '.$this->name().' is paused: '.$reason, 'retry_after' => null];
        }

        return null;
    }

    /**
     * Null when the desk may file one more correction (or, with $retraction, one more retraction) today; otherwise why not.
     * Counted from the corrections the system account filed since midnight, app time, by either API route.
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function correctionLimitBlock(int $deskUserId, bool $retraction): ?array
    {
        $limit = max(0, (int) config($retraction ? 'newsroom_api.retraction_daily_limit' : 'newsroom_api.correction_daily_limit', $retraction ? 1 : 5));
        $filed = Correction::query()->where('user_id', $deskUserId)->where('created_at', '>=', now()->startOfDay())
            ->where('type', $retraction ? '=' : '!=', 'retraction')->count();
        $filed = $this->part($filed, 'article.correction_added', $deskUserId, fn (array $context) => (($context['type'] ?? null) === 'retraction') === $retraction);
        if (! $retraction) {
            $filed -= $this->changesToday();  // the note of a changed story counts in changeBlock()
        }
        if ($filed < $limit) {
            return null;
        }

        return [
            'code' => $retraction ? 'retraction_daily_limit' : 'correction_daily_limit',
            'message' => $retraction ? 'The daily limit of '.$limit.' retractions is reached.' : 'The daily limit of '.$limit.' corrections is reached.',
            'retry_after' => (int) max(60, now()->diffInSeconds(now()->addDay()->startOfDay())),
        ];
    }

    /**
     * Null when the desk may restore one more story today; otherwise why not (PR 79 review, PR79-4). Counted from the
     * restores the system account made since midnight, app time (audit event newsroom.restored).
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function restoreLimitBlock(int $deskUserId): ?array
    {
        $limit = max(0, (int) config('newsroom_api.restore_daily_limit', 5));
        $done = $this->part(self::logged('newsroom.restored', $deskUserId)->count(), 'newsroom.restored', $deskUserId);
        if ($done < $limit) {
            return null;
        }

        return [
            'code' => 'restore_daily_limit',
            'message' => 'The daily limit of '.$limit.' restores is reached.',
            'retry_after' => (int) max(60, now()->diffInSeconds(now()->addDay()->startOfDay())),
        ];
    }

    public function lastPublishedAt(): ?Carbon
    {
        $value = $this->handedIn(NewsroomPackage::query())->whereNull('changes_article_id')->whereNotNull('published_at')->max('published_at');

        return $value === null ? null : Carbon::parse($value);
    }

    /**
     * Null when the desk may publish now; otherwise why not: ['code' => ..., 'message' => ..., 'retry_after' => seconds|null].
     * With the package's payload, a movement story is also held once the movement daily limit is reached
     * (movement_daily_limit).
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function publishBlock(?array $payload = null): ?array
    {
        if (! $this->enabled()) {
            return ['code' => 'desk_disabled', 'message' => 'The automated newsroom is switched off.', 'retry_after' => null];
        }
        if (($reason = $this->pausedReason()) !== null) {
            return ['code' => 'desk_paused', 'message' => 'The '.$this->name().' is paused: '.$reason, 'retry_after' => null];
        }
        $limit = $this->dailyLimit();
        if ($this->publishedToday() >= $limit) {
            return ['code' => 'daily_limit', 'message' => 'The daily limit of '.$limit.' stories is reached.',
                'retry_after' => (int) max(60, now()->diffInSeconds(now()->addDay()->startOfDay()))];
        }
        $movementLimit = $this->movementDailyLimit();
        if ($payload !== null && $movementLimit > 0 && DeskSections::isMovementStory($payload) && $this->movementsPublishedToday() >= $movementLimit) {
            return ['code' => 'movement_daily_limit', 'message' => 'The daily limit of '.$movementLimit.' movement stories is reached.',
                'retry_after' => (int) max(60, now()->diffInSeconds(now()->addDay()->startOfDay()))];
        }
        $gap = $this->gapSeconds();
        $last = $this->lastPublishedAt();
        if ($gap > 0 && $last !== null && $last->gt(now()->subSeconds($gap))) {
            return ['code' => 'min_gap', 'message' => 'Less than '.$gap.' seconds since the last story.',
                'retry_after' => (int) max(1, $gap - (int) $last->diffInSeconds(now()))];
        }

        return null;
    }

    /**
     * Stop the desk until the owner resumes it: keep the first reason, audit it and tell the people who manage the
     * automated newsroom. A desk that is already paused keeps its first reason.
     */
    public function pause(string $reason): void
    {
        if ($this->pausedReason() !== null) {
            return;
        }
        $reason = Str::limit($reason, 480);
        $this->setPause($reason);
        $this->audit->record('newsroom.paused', 'Automated newsroom', $this->logs() + ['reason' => $reason]);
        try {
            $this->notifier->toAbility('newsroom.ai_manage', 'newsroom_ai', 'The '.$this->name().' paused itself: '.$reason, route('admin.newsroom-desk.index'));
        } catch (\Throwable $e) {
            // A notification problem must not undo the pause (or the correction that caused it).
            report($e);
        }
    }

    public function resume(?int $userId = null): bool
    {
        if ($this->pausedReason() === null && $this->refusals() === 0) {
            return false;
        }
        $this->setPause(null, $userId);
        foreach (self::STAGES as $stage) {
            if ($this->refusals($stage) !== 0) {
                $this->put($this->own('refusals_'.$stage), 0, $userId);
            }
        }
        $this->audit->record('newsroom.resumed', 'Automated newsroom', $this->logs() + ['by' => $userId === null ? 'console' : 'user #'.$userId]);

        return true;
    }

    /**
     * One more server refusal at a stage (submit, verification or publish); pauses the desk when that stage has had
     * `refusals_to_pause` in a row (`refusals_to_pause_verification` for failed verifications). Only a success at the same stage (resetRefusals) breaks the run.
     */
    public function recordRefusal(string $stage, string $what): void
    {
        $refusals = $this->refusals($stage) + 1;
        $this->put($this->own('refusals_'.$stage), $refusals);
        $limit = $this->stage($stage) === 'verification'
            ? (int) config('newsroom_api.refusals_to_pause_verification', 25)
            : (int) config('newsroom_api.refusals_to_pause');
        if ($refusals >= max(1, $limit)) {
            $this->pause($limit.' server refusals in a row at the '.$stage.' stage (last: '.$what.')');
        }
    }

    /** A success at a stage: that stage's count goes back to 0 (the other stages keep theirs). */
    public function resetRefusals(string $stage): void
    {
        if ($this->refusals($stage) !== 0) {
            $this->put($this->own('refusals_'.$stage), 0);
        }
    }

    /** @return array{engine?: string} the engine in the audit log, once there are two */
    private function logs(): array
    {
        return NewsEngine::apart() ? ['engine' => $this->football ? NewsEngine::FOOTBALL : NewsEngine::NEWS] : [];
    }

    private function stage(string $stage): string
    {
        if (! in_array($stage, self::STAGES, true)) {
            throw new \InvalidArgumentException('Unknown newsroom stage "'.$stage.'".');
        }

        return $stage;
    }
}
