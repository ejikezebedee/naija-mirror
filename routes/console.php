<?php

use App\Enums\Role;
use App\Jobs\SyncGoogleData;
use App\Models\Integration;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/*
| First account bootstrap. Further staff join by invitation from the newsroom.
*/
Artisan::command('mirror:staff {email} {--role=owner}', function (AuditLogger $audit) {
    $email = mb_strtolower(trim($this->argument('email')));
    $role = (string) $this->option('role');
    $name = $this->ask('Display name');
    $password = $this->secret('Password (at least 14 characters)');

    $validator = Validator::make(compact('name', 'email', 'password', 'role'), [
        'name' => ['required', 'string', 'max:120'],
        'email' => ['required', 'email', 'max:255', 'unique:users,email'],
        'password' => ['required', 'string', 'max:200', Password::min(14)],
        'role' => ['required', Rule::in(array_diff(Role::values(), [Role::Reader->value, Role::AiDesk->value]))],
    ]);
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    $user = User::create(compact('name', 'email', 'password', 'role'));
    $audit->record('staff.created_cli', $user, ['role' => $role], $user);
    $this->info('Staff account created. Sign in at /login and enrol two-step verification.');

    return 0;
})->purpose('Create a staff account from the command line (no default credentials exist)');

Artisan::command('articles:publish-due', function (ArticleWorkflow $workflow) {
    $count = $workflow->publishDue();
    $this->info($count.' scheduled article(s) normalised to published.');
})->purpose('Mark scheduled articles whose time has arrived as published (visibility itself is request-time)');

Artisan::command('audit:verify', function (AuditLogger $audit) {
    $broken = $audit->verify();
    if ($broken === null) {
        $this->info('Audit hash chain intact.');

        return 0;
    }
    $this->error('Audit hash chain broken at record #'.$broken.'.');
    \Illuminate\Support\Facades\Log::channel(config('logging.security_channel'))->critical('security.audit_chain_broken', ['record' => $broken]);

    return 1;
})->purpose('Verify the integrity of the audit log hash chain');

Artisan::command('audit:export {--disk=audit_exports}', function () {
    $disk = (string) $this->option('disk');
    $name = 'audit-'.now()->format('Ymd-His').'.jsonl';
    $handle = fopen('php://temp', 'w+');
    foreach (\App\Models\AuditLog::query()->orderBy('id')->cursor() as $log) {
        fwrite($handle, json_encode($log->only(['id', 'created_at', 'user_id', 'event', 'subject', 'ip', 'context', 'prev_hash', 'hash']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }
    rewind($handle);
    Storage::disk($disk)->writeStream($name, $handle);
    fclose($handle);
    $this->info('Exported to '.$disk.':'.$name);
})->purpose('Write the audit log (with hashes) to the offsite export disk');

/*
| Data minimisation: IP addresses are not part of the audit hash chain, so they can be removed
| after the retention period without breaking verification. This is the only permitted change
| to audit rows and is done here deliberately (the model itself refuses updates).
*/
Artisan::command('audit:redact-ips {--days=}', function () {
    $days = (int) ($this->option('days') ?? config('site.audit_ip_retention_days'));
    if ($days <= 0) {
        $this->line('IP retention disabled; nothing to do.');

        return 0;
    }
    $count = \Illuminate\Support\Facades\DB::table('audit_logs')->whereNotNull('ip')->where('created_at', '<', now()->subDays($days))->update(['ip' => null]);
    $this->info($count.' audit record(s) had their IP address removed (older than '.$days.' days).');

    return 0;
})->purpose('Remove IP addresses from audit records older than the retention period');

/*
| Contact-form retention, as stated in the privacy notice: closed enquiries are deleted 12 months
| after closing, spam after 30 days. Open enquiries are never deleted automatically.
*/
Artisan::command('enquiries:prune', function () {
    $closed = \App\Models\Enquiry::query()->where('status', 'closed')
        ->where('closed_at', '<', now()->subDays((int) config('site.enquiry_retention_days')))->delete();
    $spam = \App\Models\Enquiry::query()->where('status', 'spam')
        ->where('closed_at', '<', now()->subDays((int) config('site.enquiry_spam_retention_days')))->delete();
    $this->info("Deleted {$closed} closed and {$spam} spam enquiry(ies).");

    return 0;
})->purpose('Delete contact-form enquiries that have passed their retention period');

/* Stories readers sent that were refused, never answered or taken off the site, and the senders' email addresses (privacy notice). */
Artisan::command('storytellers:prune', function () {
    if (! \App\Support\Tables::ready('storyteller_stories')) {
        return 0;
    }
    $done = app(\App\Services\Storytellers\StoryDesk::class)->prune();
    $this->info("Deleted {$done['stories']} story(ies), {$done['people']} person(s) without a story and {$done['emails']} email address(es). Files still to delete: {$done['files_left']}.");

    return 0;
})->purpose('Delete readers\' stories and email addresses that have passed their retention period');

/* One notice an hour at most about stories that wait (the first goes out with the story itself). */
Artisan::command('storytellers:tell-office', function () {
    if (\App\Support\Tables::ready('storyteller_stories')) {
        app(\App\Services\Storytellers\StoryDesk::class)->tellOffice();
    }

    return 0;
})->purpose('Tell the office about readers\' stories that wait, at most once an hour');

/* Newsletter sign-ups that were never confirmed are deleted after 30 days (privacy notice). */
Artisan::command('newsletter:prune-pending', function () {
    $count = \App\Models\NewsletterSubscriber::query()->where('status', 'pending')
        ->where('updated_at', '<', now()->subDays((int) config('site.newsletter_pending_retention_days')))->delete();
    $this->info("Deleted {$count} unconfirmed newsletter sign-up(s).");

    return 0;
})->purpose('Delete newsletter sign-ups that were never confirmed');

Artisan::command('analytics:sync', function () {
    if (! Integration::for('google')->isConnected()) {
        $this->line('Google not connected; nothing to do.');

        return 0;
    }
    // Search Console data is final after about three days; GA4 after one. The sitemap status is read whole each time.
    foreach (['search_console' => 3, 'search_console_queries' => 3, 'search_console_sitemaps' => 0, 'ga4' => 1] as $provider => $lag) {
        $through = Integration::for($provider)->data_through;
        $start = $through ? $through->copy()->subDays(3)->toDateString() : now()->subDays(config('services.google.backfill_days'))->toDateString();
        SyncGoogleData::dispatch($provider, $start, now()->subDays($lag)->toDateString());
    }
    $this->info('Sync jobs queued.');

    return 0;
})->purpose('Queue incremental Search Console (pages, queries, sitemap status) and GA4 imports');

Artisan::command('seo:pagespeed {--url=* : pages to measure (this site only); default: home, newest story, busiest section} {--strategy=mobile : mobile or desktop}', function (\App\Services\Google\PageSpeedClient $pagespeed) {
    if (! $pagespeed->isConfigured()) {
        $this->line('No PageSpeed API key saved (Integrations page); nothing to do.');

        return 0;
    }
    $urls = array_values(array_filter((array) $this->option('url')));
    if ($urls === []) {
        $story = \App\Models\Article::query()->indexable()->latest('publish_at')->first();
        $section = \App\Models\Category::query()->whereNull('parent_id')
            ->withCount(['articles' => fn ($q) => $q->indexable()])->orderByDesc('articles_count')->first();
        $urls = array_values(array_filter([url('/'), $story?->url(), $section?->articles_count ? $section->url() : null]));
    }
    $failed = 0;
    // At most as many pages as the per-minute limit allows, so a run never trips its own limit.
    foreach (array_slice(array_unique($urls), 0, \App\Services\Google\PageSpeedClient::PER_MINUTE) as $url) {
        try {
            $row = $pagespeed->measure($url, (string) $this->option('strategy'));
            $this->line(sprintf('%s (%s): field %s LCP %s ms, INP %s ms, CLS %s; lab score %s, LCP %s ms.', $url, $row['strategy'], $row['field_scope'],
                $row['field_lcp_ms'] ?? '-', $row['field_inp_ms'] ?? '-', $row['field_cls'] ?? '-', $row['lab_score'] ?? '-', $row['lab_lcp_ms'] ?? '-'));
        } catch (\Throwable $e) {
            $failed++;
            $this->error($url.': '.$e->getMessage());
        }
    }

    return $failed > 0 ? 1 : 0;
})->purpose('Measure pages of this site with Google PageSpeed Insights (needs the owner\'s API key; off without it)');

Artisan::command('analytics:prune', function () {
    \App\Services\Analytics\Tracker::prune();
    $this->info('Deleted expired visitor salts, daily marks and old "on the site now" rows.');

    // Imported Search Console figures are kept as long as Search Console keeps its own (16 months by default).
    $months = (int) config('services.google.retention_months', 16);
    if ($months > 0) {
        $before = now()->subMonthsNoOverflow($months)->toDateString();
        $deleted = 0;
        foreach (['search_console_daily', 'search_console_queries'] as $table) {
            $deleted += \Illuminate\Support\Facades\DB::table($table)->where('date', '<', $before)->delete();
        }
        $deleted > 0 && $this->info("Deleted {$deleted} Search Console rows from before {$before}.");
    }

    return 0;
})->purpose('Delete the short-lived data reader analytics needs for one day, and Search Console rows past their retention');

Artisan::command('analytics:geoip-update', function () {
    try {
        $url = \App\Services\Analytics\GeoIp::update();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info('Country database updated from '.$url);

    return 0;
})->purpose('Download the free DB-IP country database used for visitor country totals');

Artisan::command('accountability:prune-reports', function () {
    $result = \App\Models\CommunityReport::prune();
    $this->info("Removed contact details from {$result['contacts']} report(s); deleted {$result['deleted']} closed report(s).");

    return 0;
})->purpose('Apply the retention rules to readers\' community reports');

Artisan::command('comments:prune', function () {
    $result = \App\Services\Comments\CommentRetention::prune();
    $this->info("Removed network-address codes from {$result['comments']} comment(s) and {$result['reports']} report(s); deleted {$result['bans']} expired ban(s).");

    return 0;
})->purpose('Apply the retention rules to reader comments, reports and bans');

Artisan::command('complaints:prune', function () {
    $count = \App\Models\Complaint::prune();
    $this->info("Removed name and email from {$count} closed complaint(s) past the retention period.");

    return 0;
})->purpose('Remove complainants\' contact details two years after closure');

Artisan::command('newsletter:recover', function () {
    $result = \App\Jobs\SendNewsletterDelivery::recover();
    $this->info("Stuck deliveries marked failed: {$result['stuck']}; queued deliveries re-dispatched: {$result['requeued']}.");

    return 0;
})->purpose('Recover newsletter sends interrupted by a crashed worker');

Artisan::command('search:rebuild', function (\App\Services\Search\SearchIndex $index) {
    if (! $index->configured()) {
        $this->info('No search service is configured (MEILISEARCH_KEY is empty); nothing to rebuild.');

        return 0;
    }
    $count = $index->rebuild();
    $this->info('Search index rebuilt: '.$count.' stories.');

    return 0;
})->purpose('Rebuild the Meilisearch story index from the database (no gap: built aside, then swapped in)');

Artisan::command('newsroom:resume {engine=news : news or football}', function (\App\Services\Newsroom\NewsroomDesk $desk, string $engine) {
    if (! in_array($engine, ['news', 'football'], true)) {
        $this->error('Say news or football.');

        return 1;
    }
    $mine = $desk->for(new \App\Services\NewsEngine\NewsEngine($engine));
    $this->info('The '.$mine->name().($mine->resume() ? ' is resumed (refusal count reset).' : ' was not paused.'));
    foreach ($desk->all() as $i => $other) {
        if ($other->pausedReason() !== null) {
            $this->warn('The '.$other->name().' is still paused: php artisan newsroom:resume '.['news', 'football'][$i]);
        }
    }

    return 0;
})->purpose('Resume the automated newsroom after it paused itself');

Artisan::command('newsroom:prune', function () {
    $count = \App\Models\NewsroomIdempotencyKey::query()->where('expires_at', '<', now())->delete();
    $this->info("Deleted {$count} expired newsroom Idempotency-Key record(s).");

    return 0;
})->purpose('Delete automated newsroom Idempotency-Key records older than their retention (7 days)');

/*
| SEO checks (SEO programme, phase 13). Each runs one part of seo:audit (App\Console\Commands\SeoAuditCommand); all are
| read only, render pages inside the application and fetch nothing from outside.
*/
foreach ([
    'seo:validate-sitemaps' => ['sitemaps', 'Check the sitemap index, its shards and the news sitemap'],
    'seo:check-canonicals' => ['pages', 'Check canonical addresses, robots, titles, descriptions and headings of sitemap pages'],
    'seo:check-metadata' => ['pages', 'Same checks as seo:check-canonicals (titles, descriptions, canonicals, robots, headings)'],
    'seo:validate-schema' => ['schema', 'Check the structured data (JSON-LD) on sitemap pages'],
    'seo:check-links' => ['links', 'Check internal links on sitemap pages; outside links are counted, never fetched'],
    'seo:check-images' => ['images', 'Check images on sitemap pages for alt text and size attributes'],
    'seo:content-health' => ['content', 'Check stories for titles, descriptions, sources, photos and links (same rules as the SEO page)'],
] as $name => [$check, $purpose]) {
    Artisan::command($name.' {--limit=200} {--fail-on=} {--no-save}', function () use ($check) {
        return $this->call('seo:audit', array_filter([
            '--only' => [$check], '--limit' => $this->option('limit'), '--fail-on' => $this->option('fail-on'), '--no-save' => $this->option('no-save'),
        ], fn ($v) => $v !== null && $v !== false));
    })->purpose($purpose.' (read only)');
}
Artisan::command('seo:generate-report {--limit=200}', function () {
    return $this->call('seo:audit', ['--limit' => $this->option('limit')]);
})->purpose('Run every SEO check and write the JSON and Markdown report (same as seo:audit)');

Artisan::command('newsroom:breaking-priority', function (\App\Services\BreakingPriority $priority) {
    $result = $priority->run();
    $this->info($result['promoted'].' breaking alert(s), '.$result['delayed'].' delayed-story notice(s).');
})->purpose('Promote verified breaking news and notify editors of delayed breaking stories');

Artisan::command('newsroom:warm-unlinked-pages', function () {
    $site = \App\Services\Newsroom\SiteUnlinkedPages::get();
    $this->info(count($site['pages']).' unlinked page form(s) on the site list; '.\App\Services\Newsroom\SiteUnlinkedPages::$storiesWorkedOut.' story(ies) worked out again.');

    return 0;
})->purpose('Keep the site-wide list of pages shown unlinked (staff profile links) worked out, so a reader never waits for it');

// Minutes until a lock ends by itself. A job that is killed cannot take its lock away, and Laravel's own time is a whole day.
// Longer than any run should take, because after it the same job can start a second time.
$often = 15;
$long = 120;
Schedule::command('articles:publish-due')->everyMinute()->withoutOverlapping($often);
// After a release with new rules (SiteUnlinkedPages::RULES_VERSION) the list is worked out here within a minute, not by the
// first reader of an author page (final gate of PR 64, G64-3). When nothing changed this only reads the stored list.
Schedule::command('newsroom:warm-unlinked-pages')->everyMinute()->withoutOverlapping($often);
Schedule::command('newsroom:breaking-priority')->everyFiveMinutes()->withoutOverlapping($often);
// Repairs anything a failed sync missed (renamed sections and topics, a search outage).
Schedule::command('search:rebuild')->dailyAt('04:10')->withoutOverlapping($long)->when(fn () => filled(config('search.meilisearch.key')));
Schedule::command('membership:reconcile')->hourlyAt(20)->withoutOverlapping($long);
Schedule::command('membership:reconcile --all')->dailyAt('03:50')->withoutOverlapping($long);
Schedule::command('shop:publish-due')->everyMinute()->withoutOverlapping($often);
Schedule::command('shop:reconcile')->hourlyAt(25)->withoutOverlapping($long);
Schedule::command('shop:reconcile --all')->dailyAt('03:55')->withoutOverlapping($long);
Schedule::command('shop:supply-late')->dailyAt('07:10')->withoutOverlapping($long);
Schedule::command('shop:marketing')->dailyAt('04:05')->withoutOverlapping($long);
Schedule::command('shop:books')->hourlyAt(50)->withoutOverlapping($long);
Schedule::command('shop:books --all')->dailyAt('04:25')->withoutOverlapping($long);
Schedule::command('shop:papers')->hourlyAt(55)->withoutOverlapping($long);
Schedule::command('shop:rules')->everyFiveMinutes()->withoutOverlapping($often);
Schedule::command('shop:files')->hourlyAt(35)->withoutOverlapping($long);
Schedule::command('site:watch')->everyFiveMinutes()->withoutOverlapping($often);
Schedule::command('shop:back-in-stock')->everyTenMinutes()->withoutOverlapping($often);
Schedule::command('shop:remind')->hourlyAt(40)->withoutOverlapping($long);
Schedule::command('audit:verify')->dailyAt('02:30');
Schedule::command('audit:redact-ips')->dailyAt('03:00');
Schedule::command('enquiries:prune')->dailyAt('03:15');
Schedule::command('newsletter:prune-pending')->dailyAt('03:20');
Schedule::command('storytellers:prune')->dailyAt('03:35');
Schedule::command('storytellers:tell-office')->everyTenMinutes()->withoutOverlapping($often);
Schedule::command('analytics:sync')->dailyAt('06:15');
// Read-only SEO report, saved to storage/app/private/seo/reports and shown on Admin → SEO reports;
// renders pages inside the app at a quiet hour.
Schedule::command('seo:audit --limit=300')->dailyAt('05:10')->withoutOverlapping($long);

// Weekly Core Web Vitals reading; runs only once the owner has saved a PageSpeed API key.
Schedule::command('seo:pagespeed')->weeklyOn(1, '05:40')->when(fn () => app(\App\Services\Google\PageSpeedClient::class)->isConfigured());
Schedule::command('analytics:prune')->everyTenMinutes();
Schedule::command('newsletter:recover')->everyTenMinutes()->withoutOverlapping($often);
Schedule::command('accountability:prune-reports')->dailyAt('03:25');
Schedule::command('complaints:prune')->dailyAt('03:30');
Schedule::command('newsroom:prune')->dailyAt('03:35');
Schedule::command('comments:prune')->dailyAt('03:35');
// DB-IP publishes a new free country database each month; also fetch it at once if it is missing.
Schedule::command('analytics:geoip-update')->monthlyOn(3, '04:40');
Schedule::command('analytics:geoip-update')->dailyAt('04:45')->when(fn () => ! is_file(\App\Services\Analytics\GeoIp::path()));
Schedule::command('queue:prune-failed --hours=720')->daily();
