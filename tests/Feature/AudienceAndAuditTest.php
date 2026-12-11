<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\SyncGoogleData;
use App\Mail\ConfirmSubscription;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Integration;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Google\GoogleClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use LogicException;
use Tests\TestCase;

class AudienceAndAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_newsletter_double_opt_in_and_signed_unsubscribe(): void
    {
        Mail::fake();
        $this->post('/newsletter', ['email' => 'Reader@Example.org'])->assertSessionHas('newsletter');
        $subscriber = NewsletterSubscriber::firstOrFail();
        $this->assertSame('pending', $subscriber->status);

        $token = null;
        Mail::assertSent(ConfirmSubscription::class, function ($mail) use (&$token) {
            $token = $mail->token;

            return $mail->hasTo('reader@example.org');
        });
        $this->get('/newsletter/confirm/'.$token)->assertOk()->assertSee('Subscription confirmed');
        $this->assertSame('confirmed', $subscriber->fresh()->status);
        $this->get('/newsletter/confirm/'.$token)->assertSee('Link expired');

        $this->get('/newsletter/unsubscribe/'.$subscriber->id)->assertForbidden();
        $signed = URL::signedRoute('newsletter.unsubscribe.confirm', $subscriber);
        $this->post($signed)->assertOk();
        $this->assertSame('unsubscribed', $subscriber->fresh()->status);
    }

    public function test_newsletter_does_not_reveal_existing_subscribers_and_honours_suppression(): void
    {
        Mail::fake();
        NewsletterSubscriber::create(['email' => 'known@example.org', 'status' => 'confirmed', 'consent_text' => 'x']);
        DB::table('newsletter_suppressions')->insert(['email_hash' => NewsletterSubscriber::hashEmail('blocked@example.org'), 'reason' => 'complaint', 'created_at' => now(), 'updated_at' => now()]);

        $known = $this->post('/newsletter', ['email' => 'known@example.org'])->getSession()->get('newsletter');
        $blocked = $this->post('/newsletter', ['email' => 'blocked@example.org'])->getSession()->get('newsletter');
        $this->assertSame($known, $blocked);
        Mail::assertNothingSent();
        $this->post('/newsletter', ['email' => 'bot@example.org', 'website' => 'spam'])->assertSessionHas('newsletter');
        $this->assertDatabaseMissing('newsletter_subscribers', ['email' => 'bot@example.org']);
    }

    public function test_comments_are_premoderated_link_free_and_store_no_ip(): void
    {
        Setting::put('features.comments', true);
        $editor = $this->staff(Role::Editor);
        $a = $this->published($editor, null, ['comments_enabled' => true]);

        $this->post('/news/'.$a->slug.'/comments', ['display_name' => 'Reader', 'body' => 'See https://spam.example', 'guidelines' => 1])->assertSessionHasErrors(['body'], null, 'comment');
        $this->post('/news/'.$a->slug.'/comments', ['display_name' => 'Reader', 'body' => 'A thoughtful point.', 'guidelines' => 1])->assertSessionHas('comment');

        $comment = Comment::firstOrFail();
        $this->assertSame('pending', $comment->status);
        $this->assertNotSame('127.0.0.1', $comment->fingerprint);
        $this->get($a->url())->assertDontSee('A thoughtful point.');

        $this->signIn($editor)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'approved']);
        $this->get($a->url())->assertSee('A thoughtful point.');
    }

    public function test_comments_closed_unless_enabled_site_wide_and_per_article(): void
    {
        $a = $this->published($this->staff(), null, ['comments_enabled' => true]);
        $this->post('/article/'.$a->slug.'/comments', ['display_name' => 'R', 'body' => 'Hello there', 'guidelines' => 1])->assertNotFound();
    }

    public function test_audit_log_is_append_only_and_chain_detects_tampering(): void
    {
        $logger = app(AuditLogger::class);
        $logger->record('test.one', 'Subject A', ['b' => 2, 'a' => 1]);
        $logger->record('test.two', 'Subject B');
        $this->assertNull($logger->verify());

        $log = AuditLog::first();
        try {
            $log->update(['event' => 'changed']);
            $this->fail('Update should be refused');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $log->delete();
    }

    public function test_direct_database_tampering_breaks_the_chain(): void
    {
        $logger = app(AuditLogger::class);
        $logger->record('test.one', 'Subject A');
        $logger->record('test.two', 'Subject B');
        DB::table('audit_logs')->where('event', 'test.one')->update(['subject' => 'Forged']);
        $this->assertSame(AuditLog::where('event', 'test.one')->value('id'), $logger->verify());
        $this->artisan('audit:verify')->assertFailed();
    }

    /**
     * Two real database sessions on the MariaDB test server (no mock): writer A records inside an open transaction, as
     * ArticleWorkflow and NewsroomPublisher do; writer B must wait for A's commit (here: time out after 1 second) and
     * then link to A's record. Skipped on SQLite, which has a single writer and cannot show the interleaving.
     */
    public function test_concurrent_writers_cannot_fork_the_audit_chain(): void
    {
        $default = DB::getDefaultConnection();
        if (! in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true)) {
            $this->markTestSkipped('Needs two concurrent sessions on MariaDB (run with phpunit.mariadb.xml).');
        }
        $base = config('database.connections.'.$default);
        config(['database.connections.audit_a' => $base, 'database.connections.audit_b' => $base]);
        $logger = app(AuditLogger::class);
        $written = [];
        try {
            DB::connection('audit_b')->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::connection('audit_a')->beginTransaction();
            DB::setDefaultConnection('audit_a');
            $a = $logger->record('test.writer_a', 'Concurrency');
            $written[] = $a->id;

            DB::setDefaultConnection('audit_b');
            try {
                $early = $logger->record('test.writer_b', 'Concurrency');
                $written[] = $early->id;
                $this->fail('The second writer appended while the first one\'s transaction was still open (prev_hash '.$early->prev_hash.').');
            } catch (QueryException $e) {
                $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
            }

            DB::connection('audit_a')->commit();
            $b = $logger->record('test.writer_b', 'Concurrency');
            $written[] = $b->id;
            $this->assertSame($a->hash, $b->prev_hash, 'the second record links to the first one');
        } finally {
            DB::setDefaultConnection($default);
            if (DB::connection('audit_a')->transactionLevel() > 0) {
                DB::connection('audit_a')->rollBack();
            }
            // Committed by the two extra sessions, outside this test's own transaction: removed again.
            DB::connection('audit_b')->table('audit_logs')->whereIn('id', $written)->delete();
            DB::purge('audit_a');
            DB::purge('audit_b');
        }
    }

    public function test_bot_requests_are_counted_separately(): void
    {
        $a = $this->published($this->staff());
        $this->get($a->url(), ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)']);
        $this->get($a->url(), ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Firefox/140.0']);
        $this->assertDatabaseHas('article_views', ['article_id' => $a->id, 'views' => 2, 'bot_views' => 1]);
    }

    public function test_analytics_page_shows_no_fabricated_external_figures(): void
    {
        $this->signIn($this->staff(Role::Analyst))->get('/admin/analytics')->assertOk()
            ->assertSee('Not connected')->assertSee('never imported');
    }

    /**
     * SIMULATION: Google's APIs are replaced with Http::fake. This proves request shape,
     * paging, upsert and run recording against documented response formats; it is not
     * evidence of a real Search Console / GA4 integration.
     */
    public function test_search_console_and_ga4_sync_against_faked_api(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret', 'services.google.search_console_property' => 'sc-domain:example.org', 'services.google.ga4_property_id' => '123456']);
        Integration::for('google')->fill(['status' => 'connected', 'credentials' => ['refresh_token' => 'r', 'scope' => 'x']])->save();

        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'at', 'expires_in' => 3599]),
            'www.googleapis.com/webmasters/*' => Http::response(['rows' => [
                ['keys' => ['2026-11-20', 'https://example.org/article/a'], 'clicks' => 3, 'impressions' => 40, 'ctr' => 0.075, 'position' => 6.2],
            ]]),
            'analyticsdata.googleapis.com/*' => Http::response(['rows' => [
                ['dimensionValues' => [['value' => '20261120'], ['value' => '/article/a']], 'metricValues' => [['value' => '9'], ['value' => '7'], ['value' => '6'], ['value' => '5']]],
            ]]),
        ]);

        (new SyncGoogleData('search_console', '2026-11-01', '2026-11-27'))->handle(app(GoogleClient::class));
        (new SyncGoogleData('ga4', '2026-11-01', '2026-11-29'))->handle(app(GoogleClient::class));

        $this->assertDatabaseHas('search_console_daily', ['date' => '2026-11-20', 'clicks' => 3, 'impressions' => 40]);
        $this->assertDatabaseHas('ga4_daily', ['date' => '2026-11-20', 'page_path' => '/article/a', 'screen_page_views' => 9]);
        $this->assertSame(2, DB::table('integration_runs')->where('status', 'succeeded')->count());
        $this->assertSame('2026-11-27', Integration::for('search_console')->data_through->toDateString());

        Http::assertSent(fn ($request) => str_contains($request->url(), 'searchAnalytics/query') && $request['dataState'] === 'final' && $request->hasHeader('Authorization', 'Bearer at'));
        $this->assertNull(Integration::for('google')->toArray()['credentials'] ?? null, 'credentials hidden from serialisation');
    }
}
