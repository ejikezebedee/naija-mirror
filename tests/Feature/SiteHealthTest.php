<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\SiteTrouble;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Health\Faults;
use App\Services\Health\SiteHealth;
use App\Support\Tables;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\ChecksAccess;
use Tests\TestCase;

/** COM-38-026, COM-29-029, COM-38-021: the office hears of failed and waiting jobs, wrong sign-ins and repeated faults, in numbers only. */
class SiteHealthTest extends TestCase
{
    use ChecksAccess, RefreshDatabase;

    private const SECRET = 'sk_test_example_secret';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Setting::put('shop.notify_email', 'office@example.com');
    }

    private function watch(): void
    {
        $this->artisan('site:watch')->assertSuccessful();
    }

    /** What the emails of this kind said. */
    private function told(string $kind): int
    {
        return Mail::sent(SiteTrouble::class, fn (SiteTrouble $mail) => $mail->kind === $kind && $mail->hasTo('office@example.com'))->count();
    }

    private function jobFailed(string $job = 'App\\Jobs\\SendRecallNotice'): void
    {
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default', 'payload' => json_encode(['displayName' => $job, 'data' => ['command' => 'buyer@example.com '.self::SECRET]]),
            'exception' => 'RuntimeException: No answer for buyer@example.com with '.self::SECRET.' in /app/x.php:1', 'failed_at' => now()]);
    }

    private function fault(string $message = 'Example'): void
    {
        report(new \RuntimeException($message));
    }

    public function test_nothing_is_said_when_all_is_well(): void
    {
        $this->watch();
        Mail::assertNothingSent();
        $page = $this->signIn($this->staff(Role::Administrator))->get(route('admin.health'))->assertOk()->assertSee('Everything looks fine');
        $this->assertSame([], $this->barriers((string) $page->getContent()));
    }

    public function test_failed_jobs_are_told_once_an_hour_without_what_was_in_them(): void
    {
        $this->jobFailed();
        $this->jobFailed();
        $this->watch();
        $this->watch();
        $this->assertSame(1, $this->told('failed'));
        $this->travel(59)->minutes();
        $this->jobFailed();
        $this->watch();
        $this->assertSame(1, $this->told('failed'), 'not twice in an hour');
        $this->travel(2)->minutes();
        $this->watch();
        $this->assertSame(2, $this->told('failed'));
        $this->travel(61)->minutes();
        $this->watch();
        $this->assertSame(2, $this->told('failed'), 'nothing new failed');
        $this->clean($text = Mail::sent(SiteTrouble::class)->first()->render());
        $this->assertStringContainsString('2 jobs failed', $text);
        $page = (string) $this->signIn($this->staff(Role::TechnicalAdmin))->get(route('admin.health'))->assertOk()->assertSee('Send recall notice')->assertSee('RuntimeException')->getContent();
        $this->clean($page);
    }

    private function clean(string $text): void
    {
        foreach ([self::SECRET, 'buyer@example.com', '203.0.113.9'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
    }

    public function test_many_jobs_that_wait_long_are_told(): void
    {
        config(['queue.default' => 'database']);
        $wait = fn (int $many, int $minutes) => DB::table('jobs')->insert(array_fill(0, $many, ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->subMinutes($minutes)->timestamp, 'created_at' => now()->subMinutes($minutes)->timestamp]));
        $wait(SiteHealth::MANY_JOBS - 1, 30);
        $this->watch();
        $this->assertSame(0, $this->told('waiting'), 'a few');
        DB::table('jobs')->delete();
        $wait(SiteHealth::MANY_JOBS + 5, 3);
        $this->watch();
        $this->assertSame(0, $this->told('waiting'), 'many, for a short time');
        $wait(1, SiteHealth::LONG_MINUTES + 1);
        $this->watch();
        $this->assertSame(1, $this->told('waiting'));
        $this->signIn($this->staff(Role::Owner))->get(route('admin.health'))->assertSeeInOrder(['Ordinary jobs', (string) (SiteHealth::MANY_JOBS + 6)]);
    }

    public function test_many_failed_sign_ins_are_told_without_who_or_from_where(): void
    {
        $user = $this->staff(Role::Editor, ['email' => 'buyer@example.com']);
        for ($n = 0; $n < SiteHealth::MANY_SIGN_INS - 1; $n++) {
            $this->post('/login', ['email' => 'buyer@example.com', 'password' => 'wrong']);
        }
        // The audit log keeps no network address in tests (they run on the command line), so it is written in here.
        foreach (DB::table('audit_logs')->where('event', 'like', 'auth.%')->pluck('id') as $n => $id) {
            DB::table('audit_logs')->where('id', $id)->update(['ip' => '203.0.113.'.(9 + $n % 3)]);
        }
        $this->watch();
        $this->assertSame(0, $this->told('signins'));
        app(AuditLogger::class)->record('auth.mfa_failed', $user);
        $this->watch();
        $this->assertSame(1, $this->told('signins'));
        $this->clean(Mail::sent(SiteTrouble::class)->first()->render());
        $this->clean((string) $this->signIn($this->staff(Role::Owner))->get(route('admin.health'))->assertSee('3 different network addresses')->getContent());
        // Old ones do not count.
        $this->travel(2)->hours();
        $this->watch();
        $this->assertSame(1, $this->told('signins'));
    }

    public function test_the_same_fault_again_and_again_is_told_with_its_place_and_never_its_words(): void
    {
        for ($n = 1; $n < Faults::OFTEN; $n++) {
            $this->fault('Example '.$n.' for buyer@example.com '.self::SECRET);
        }
        report(new \LogicException('Another one'));
        $this->watch();
        $this->assertSame(0, $this->told('faults'));
        $this->fault();
        $this->watch();
        $this->assertSame(1, $this->told('faults'));
        $text = Mail::sent(SiteTrouble::class)->first()->render();
        $this->clean($text);
        $this->assertStringContainsString('RuntimeException', $text);
        $this->assertStringNotContainsString('LogicException', $text);
        $page = (string) $this->signIn($this->staff(Role::Owner))->get(route('admin.health'))->assertSeeInOrder(['RuntimeException', '<td>'.Faults::OFTEN.'</td>', 'LogicException'], false)->getContent();
        $this->clean($page);
        $this->assertStringNotContainsString('Another one', $page);
        $this->travel(61)->minutes();
        $this->watch();
        $this->assertSame(1, $this->told('faults'), 'it stopped');
        $this->travel(24)->hours();
        $this->assertSame([], app(Faults::class)->since(1440));
    }

    public function test_errors_written_to_the_log_count_and_only_plain_names_of_them_are_shown(): void
    {
        Log::error('shop.example_failed', ['email' => 'buyer@example.com']);
        Log::error('Nobody answered buyer@example.com 17');
        Log::error('Nobody answered buyer@example.com 18');
        Log::warning('shop.only_a_warning');
        $seen = app(Faults::class)->since(60);
        $this->assertSame([['A sentence in the log', 2], ['shop.example_failed', 1]], array_map(fn (array $one) => [$one['what'], $one['times']], $seen));
    }

    public function test_a_broken_cache_never_makes_a_fault_worse(): void
    {
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('The cache is away.'));
        $this->fault();
        $this->assertTrue(true);
    }

    public function test_the_switch_stops_the_emails_and_an_email_that_did_not_leave_is_tried_again(): void
    {
        $this->jobFailed();
        Setting::put('shop.switch.health', false);
        $this->watch();
        Mail::assertNothingSent();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.health'))->assertOk()->assertSee('Send recall notice')->assertSee('switched off');
        Setting::put('shop.switch.health', true);
        Setting::put('shop.notify_email', null);
        Setting::put('notifications.enquiries_email', null);
        $this->watch();
        Mail::assertNothingSent();
        $this->get(route('admin.health'))->assertSee('no email address');
        Setting::put('shop.notify_email', 'office@example.com');
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        config(['mail.default' => 'array']);
        $tries = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function () use (&$tries): void {
            $tries++ === 0 && throw new \RuntimeException('Example: the mail server is away.');
        });
        $this->watch();
        $this->watch();
        $this->watch();
        $this->assertSame(2, $tries);
    }

    public function test_only_administrators_see_it(): void
    {
        foreach (Role::cases() as $role) {
            if (in_array($role, [Role::Reader, Role::AiDesk], true)) {
                continue;
            }
            $may = in_array($role, [Role::Owner, Role::Administrator, Role::TechnicalAdmin], true);
            $answer = $this->signIn($this->staff($role))->get(route('admin.health'));
            $may ? $answer->assertOk()->assertSee('How the site runs') : $this->assertContains($answer->getStatusCode(), [302, 403], $role->value);
        }
    }

    public function test_it_is_quiet_before_the_database_change_and_runs_every_five_minutes(): void
    {
        Schema::drop('office_alerts');
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
        $this->jobFailed();
        $this->watch();
        Mail::assertNothingSent();
        $this->signIn($this->staff(Role::Owner))->get(route('admin.health'))->assertOk();
        $event = collect(app(Schedule::class)->events())->first(fn (Event $event) => str_contains((string) $event->command, 'site:watch'));
        $this->assertSame(['*/5 * * * *', true], [$event->expression, $event->withoutOverlapping]);
        (new \ReflectionProperty(Tables::class, 'ready'))->setValue(null, []);
    }
}
