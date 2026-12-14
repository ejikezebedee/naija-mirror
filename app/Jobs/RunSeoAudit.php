<?php

namespace App\Jobs;

use App\Console\Commands\SeoAuditCommand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The "Run checks now" button on Admin → SEO reports: one seo:audit run on the queue.
 *
 * The production worker runs without --timeout (60 s by default) and with --tries=3, which suits short jobs but not a
 * run that renders a few hundred pages. This job sets its own limits: one try, at most TIMEOUT seconds (below the
 * queue's retry_after of 300 s, so the queue never starts a second copy while the first still runs), and it fails
 * rather than being retried when the time runs out. A failed or killed run releases the audit lock in failed(), so the
 * daily 05:10 run is never skipped because of it.
 */
class RunSeoAudit implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Pages, link targets and stories checked by a run started from the admin (the daily run checks 300). */
    public const LIMIT = 200;

    public const TIMEOUT = 280;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT;

    public bool $failOnTimeout = true;

    public function handle(): void
    {
        Artisan::call('seo:audit', ['--limit' => self::LIMIT]);
    }

    public function failed(?Throwable $e): void
    {
        // Only this job's own run can have held the lock when it timed out: a run that found the lock taken ends at once.
        Cache::lock(SeoAuditCommand::LOCK)->forceRelease();
    }
}
