<?php

namespace App\Services\Newsroom;

use App\Models\AuditLog;
use App\Models\Correction;
use App\Models\NewsroomCoverProposal;
use App\Models\NewsroomPackage;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\NewsroomNotifier;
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
 * - these settings are read from the database on every call (Setting::uncached), never from the settings cache, so a
 *   stale cached copy can never hide a pause or a switched-off desk.
 */
class NewsroomDesk
{
    public const KEYS = ['enabled', 'daily_limit', 'gap_seconds', 'paused_reason', 'refusals_submit', 'refusals_verification', 'refusals_publish',
        'refusals_cover', 'movements_desk', 'movement_daily_limit'];

    /** The stages whose server refusals are counted, each on its own (cover: covers for live stories, NewsroomCovers). */
    public const STAGES = ['submit', 'verification', 'publish', 'cover'];

    public function __construct(private readonly AuditLogger $audit, private readonly NewsroomNotifier $notifier) {}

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
        return NewsroomPackage::query()->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])
            ->whereNull('changes_article_id')->where('published_at', '>=', now()->startOfDay())->get(['id', 'payload'])
            ->filter(fn (NewsroomPackage $package) => (($package->payload ?? [])['movement'] ?? null) === true)->count();
    }

    public function pausedReason(): ?string
    {
        $reason = Setting::uncached('newsroom.ai_paused_reason');

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /** Refusals in a row at one stage; without a stage, the highest of the stages (the one closest to a pause). */
    public function refusals(?string $stage = null): int
    {
        if ($stage === null) {
            return max(array_map(fn (string $s) => $this->refusals($s), self::STAGES));
        }

        return (int) Setting::uncached('newsroom.ai_refusals_'.$this->stage($stage), 0);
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
        return NewsroomPackage::query()->where('status', NewsroomPackage::PUBLISHED)->whereNotNull('changes_article_id')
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
        return NewsroomPackage::query()->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])
            ->whereNull('changes_article_id')->where('published_at', '>=', now()->startOfDay())->count();
    }

    /** At most this many covers attached to live stories a day (config newsroom_api.cover_daily_limit; 0 = none). */
    public function coverDailyLimit(): int
    {
        return max(0, (int) config('newsroom_api.cover_daily_limit', 12));
    }

    /** Covers attached to live stories since midnight, app time. */
    public function coversAttachedToday(): int
    {
        return NewsroomCoverProposal::query()->where('status', NewsroomCoverProposal::ATTACHED)->where('attached_at', '>=', now()->startOfDay())->count();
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
            return ['code' => 'desk_paused', 'message' => 'The automated newsroom is paused: '.$reason, 'retry_after' => null];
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
        $done = AuditLog::query()->where('event', 'newsroom.restored')->where('user_id', $deskUserId)
            ->where('created_at', '>=', now()->startOfDay()->utc()->format('Y-m-d H:i:s'))->count();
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
        $value = NewsroomPackage::query()->whereNull('changes_article_id')->whereNotNull('published_at')->max('published_at');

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
            return ['code' => 'desk_paused', 'message' => 'The automated newsroom is paused: '.$reason, 'retry_after' => null];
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
        $this->put('paused_reason', $reason);
        $this->audit->record('newsroom.paused', 'Automated newsroom', ['reason' => $reason]);
        try {
            $this->notifier->toAbility('newsroom.ai_manage', 'newsroom_ai', 'The automated newsroom paused itself: '.$reason, route('admin.newsroom-desk.index'));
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
        $this->put('paused_reason', null, $userId);
        foreach (self::STAGES as $stage) {
            if ($this->refusals($stage) !== 0) {
                $this->put('refusals_'.$stage, 0, $userId);
            }
        }
        $this->audit->record('newsroom.resumed', 'Automated newsroom', ['by' => $userId === null ? 'console' : 'user #'.$userId]);

        return true;
    }

    /**
     * One more server refusal at a stage (submit, verification or publish); pauses the desk when that stage has had
     * `refusals_to_pause` in a row (`refusals_to_pause_verification` for failed verifications). Only a success at the same stage (resetRefusals) breaks the run.
     */
    public function recordRefusal(string $stage, string $what): void
    {
        $refusals = $this->refusals($stage) + 1;
        $this->put('refusals_'.$stage, $refusals);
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
            $this->put('refusals_'.$stage, 0);
        }
    }

    private function stage(string $stage): string
    {
        if (! in_array($stage, self::STAGES, true)) {
            throw new \InvalidArgumentException('Unknown newsroom stage "'.$stage.'".');
        }

        return $stage;
    }
}
