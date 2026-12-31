<?php

namespace App\Services\Newsroom;

use App\Models\NewsroomPackage;
use App\Services\NewsEngine\NewsEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Rolling windows count new publications by submitting engine. Alerts never touch the switch or pause. */
final class NewsroomMonitor
{
    /** @param array{hour:int,burst:int} $counts */
    public static function alert(string $id, array $counts): ?string
    {
        [$ten, $hour] = $id === NewsEngine::FOOTBALL ? [4, 8] : [12, 30];
        if ($counts['burst'] < $ten && $counts['hour'] < $hour) {
            return null;
        }

        return "High publishing volume. Alert levels are $ten in 10 minutes or $hour in an hour.";
    }

    /** Called only after a successful publication has committed. */
    public static function afterPublication(NewsroomDesk $desk, NewsEngine $engine): void
    {
        try {
            $counts = $desk->publicationWindow();
            $alert = self::alert($engine->id, $counts);
            if ($alert !== null && Cache::add('newsroom:burst:'.$engine->id, true, 600)) {
                Log::warning('Newsroom volume alert', ['engine' => $engine->id, 'message' => $alert] + $counts);
            }
        } catch (Throwable $e) {
            // The article is already public. The caller must receive the real result even if the logger is down.
            error_log('Newsroom volume monitor unavailable: '.$e::class);
        }
    }

    /**
     * Both engines wait 60 seconds after completing a turn (engine/__main__.py).
     * This is a scheduled collection time, never a promise to publish a story.
     * @return array{lastRun:string,nextRun:string}
     */
    public static function schedule(NewsEngine $engine): array
    {
        $unknown = ['lastRun' => 'Unavailable', 'nextRun' => 'Unavailable'];
        if (! $engine->connected()) {
            return $unknown;
        }
        try {
            $state = Cache::remember('newsroom:clock:'.$engine->id, 15, static function () use ($engine): array {
                $s = $engine->state();

                return ['at' => $s['last_turn'], 'collect' => $s['settings']['collect'] ?? null];
            });
            if ($state['collect'] === false) {
                return ['lastRun' => 'Collection off', 'nextRun' => 'Collection off'];
            }
            if (! is_numeric($state['at']) || $state['at'] <= 0 || $state['at'] > now()->timestamp + 120) {
                return $unknown;
            }
            $at = Carbon::createFromTimestampUTC((int) $state['at']);
            $next = $at->copy()->addMinute();
            $note = match (true) {
                $next->lt(now()->subMinutes(5)) => ' (overdue)',
                $next->isPast() => ' (awaiting completion)',
                default => '',
            };

            return ['lastRun' => $at->toDateTimeString(), 'nextRun' => $next->toDateTimeString().$note];
        } catch (Throwable) {
            return $unknown;
        }
    }

    /** @return array<string,mixed> */
    public static function snapshot(NewsroomDesk $desk): array
    {
        $engines = [];
        foreach ($desk->all() as $key => $line) {
            $engine = new NewsEngine($key === 0 ? NewsEngine::NEWS : NewsEngine::FOOTBALL);
            $counts = $line->publicationWindow();
            $engines[] = ['name' => ucfirst($line->name()), 'alert' => self::alert($engine->id, $counts),
                'today' => $line->publishedToday(), 'status' => $line->publishBlock()['message'] ?? 'Ready']
                + $counts + self::schedule($engine);
        }

        $checks = [];
        $recent = null;
        foreach (NewsroomPackage::query()->latest('id')->limit(12)->get() as $p) {
            $checks[] = ['id' => $p->id, 'headline' => $p->headline(), 'status' => $p->status]
                + EditorialQuality::forPackage($p, $recent);
        }

        return ['engines' => $engines, 'checks' => $checks, 'asOf' => now()->utc()->toDateTimeString()];
    }
}
