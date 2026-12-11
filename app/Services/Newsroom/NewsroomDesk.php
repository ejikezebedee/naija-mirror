<?php

namespace App\Services\Newsroom;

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
 * - automatic pause after `refusals_to_pause` server refusals in a row (default 5), or any retraction of an AI story;
 *   only the owner (screen or `php artisan newsroom:resume`) lifts it.
 */
class NewsroomDesk
{
    public const KEYS = ['enabled', 'daily_limit', 'gap_seconds', 'paused_reason', 'refusals'];

    public function __construct(private readonly AuditLogger $audit, private readonly NewsroomNotifier $notifier) {}

    public function enabled(): bool
    {
        return (bool) Setting::get('newsroom.ai_enabled', (bool) config('newsroom_api.enabled'));
    }

    public function dailyLimit(): int
    {
        return (int) Setting::get('newsroom.ai_daily_limit', (int) config('newsroom_api.daily_limit'));
    }

    public function gapSeconds(): int
    {
        return (int) Setting::get('newsroom.ai_gap_seconds', (int) config('newsroom_api.min_gap_seconds'));
    }

    public function pausedReason(): ?string
    {
        $reason = Setting::get('newsroom.ai_paused_reason');

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    public function refusals(): int
    {
        return (int) Setting::get('newsroom.ai_refusals', 0);
    }

    public function put(string $name, mixed $value, ?int $userId = null): void
    {
        if (! in_array($name, self::KEYS, true)) {
            throw new \InvalidArgumentException('Unknown newsroom setting "'.$name.'".');
        }
        Setting::put('newsroom.ai_'.$name, $value, $userId);
    }

    /** Stories published (or sent to review) by the API since midnight, app time. */
    public function publishedToday(): int
    {
        return NewsroomPackage::query()->whereIn('status', [NewsroomPackage::PUBLISHED, NewsroomPackage::REVIEW])
            ->where('published_at', '>=', now()->startOfDay())->count();
    }

    public function lastPublishedAt(): ?Carbon
    {
        $value = NewsroomPackage::query()->whereNotNull('published_at')->max('published_at');

        return $value === null ? null : Carbon::parse($value);
    }

    /**
     * Null when the desk may publish now; otherwise why not: ['code' => ..., 'message' => ..., 'retry_after' => seconds|null].
     *
     * @return array{code: string, message: string, retry_after: int|null}|null
     */
    public function publishBlock(): ?array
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
        $this->put('refusals', 0, $userId);
        $this->audit->record('newsroom.resumed', 'Automated newsroom', ['by' => $userId === null ? 'console' : 'user #'.$userId]);

        return true;
    }

    /** One more server refusal; pauses the desk when there have been `refusals_to_pause` in a row. */
    public function recordRefusal(string $what): void
    {
        $refusals = $this->refusals() + 1;
        $this->put('refusals', $refusals);
        $limit = (int) config('newsroom_api.refusals_to_pause');
        if ($refusals >= $limit) {
            $this->pause($limit.' server refusals in a row (last: '.$what.')');
        }
    }

    public function resetRefusals(): void
    {
        if ($this->refusals() !== 0) {
            $this->put('refusals', 0);
        }
    }
}
