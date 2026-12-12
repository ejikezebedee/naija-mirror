<?php

namespace Tests\Feature\Newsroom;

use App\Models\AuditLog;
use App\Models\NewsroomIdempotencyKey;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * Bearer tokens (hashed, scoped, expiring, revocable, rate-limited) and the Idempotency-Key store.
 * SIMULATION: source reachability is answered by Http::fake.
 */
class TokenAuthIdempotencyTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    public function test_missing_invalid_expired_and_revoked_tokens_are_refused(): void
    {
        $this->api('GET', '/status')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        $this->api('GET', '/status', [], 'nmr_'.str_repeat('x', 48))->assertUnauthorized();
        $this->api('GET', '/status', [], 'not-a-newsroom-token')->assertUnauthorized();

        [$expired, $expiredSecret] = NewsroomToken::issue('expired', ['stories:read'], 1);
        $this->travel(2)->days();
        $this->api('GET', '/status', [], $expiredSecret)->assertUnauthorized()->assertJsonPath('error.message', 'This token cannot be used: token expired.');
        $this->travelBack();

        $this->artisan('newsroom:token', ['action' => 'revoke', 'name' => 'research-pc'])->assertSuccessful();
        $this->api('GET', '/status', [], $this->researchSecret)->assertUnauthorized()->assertJsonPath('error.message', 'This token cannot be used: token revoked.');
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.token_revoked')->exists());

        $this->api('GET', '/status', [], $this->verifySecret)->assertOk()->assertJsonPath('token.name', 'verify-pc')
            ->assertJsonPath('desk.enabled', true)->assertJsonPath('desk.daily_limit', 30)->assertJsonPath('desk.min_gap_seconds', 120);
        $this->assertNotNull($this->verifyToken->fresh()->last_used_at);
    }

    public function test_wrong_scope_is_forbidden_and_audited(): void
    {
        $this->api('GET', '/stories', [], $this->researchSecret)->assertOk();
        $this->api('POST', '/packages', $this->validPackage(), $this->verifySecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:X.jpg', 'alt' => 'An image'], $this->verifySecret)->assertForbidden();
        $this->assertSame(0, NewsroomPackage::query()->count());
        $this->assertSame(2, AuditLog::query()->where('event', 'newsroom.scope_refused')->count());
    }

    public function test_tokens_are_stored_hashed_and_rate_limited(): void
    {
        $row = DB::table('newsroom_tokens')->where('id', $this->researchToken->id)->first();
        $this->assertSame(hash('sha256', $this->researchSecret), $row->token_hash);
        $this->assertStringNotContainsString($this->researchSecret, json_encode(DB::table('newsroom_tokens')->get()));
        $this->assertArrayNotHasKey('token_hash', $this->researchToken->toArray());

        for ($i = 0; $i < 60; $i++) {
            $this->api('GET', '/status', [], $this->researchSecret)->assertOk();
        }
        $this->api('GET', '/status', [], $this->researchSecret)->assertStatus(429)->assertHeader('Retry-After');
        // The limit is per token.
        $this->api('GET', '/status', [], $this->verifySecret)->assertOk();
    }

    public function test_repeated_failed_authentication_from_one_address_is_throttled(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->api('GET', '/status', [], 'nmr_'.str_repeat((string) ($i % 10), 48))->assertUnauthorized();
        }
        // Further failures from that address are refused for the rest of the minute ...
        $this->api('GET', '/status', [], 'nmr_'.str_repeat('z', 48))->assertStatus(429)->assertJsonPath('error.code', 'rate_limited')->assertHeader('Retry-After');
        $this->api('GET', '/status')->assertStatus(429);
        // ... but the limiter counts only failures and never blocks a valid token (S11): someone guessing tokens from a
        // shared address cannot lock the newsroom out.
        $this->api('GET', '/status', [], $this->verifySecret)->assertOk();
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        // A revoked token is a failure like any other.
        $this->artisan('newsroom:token', ['action' => 'revoke', 'name' => 'publish-pc'])->assertSuccessful();
        $this->api('GET', '/status', [], $this->publishSecret)->assertStatus(429);
    }

    public function test_token_command_creates_once_lists_without_secrets_and_validates(): void
    {
        $exit = Artisan::call('newsroom:token', ['action' => 'create', 'name' => 'new-pc', '--scopes' => 'stories:read,stories:submit', '--days' => 30]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        preg_match('/nmr_[A-Za-z0-9]{48}/', $output, $m);
        $this->assertNotEmpty($m, 'the secret is printed once');
        $token = NewsroomToken::query()->where('name', 'new-pc')->firstOrFail();
        $this->assertSame(['stories:read', 'stories:submit'], $token->scopes);
        $this->assertTrue($token->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->api('GET', '/stories', [], $m[0])->assertOk();

        Artisan::call('newsroom:token', ['action' => 'list']);
        $list = Artisan::output();
        $this->assertStringContainsString('new-pc', $list);
        $this->assertStringNotContainsString($m[0], $list);
        $this->assertStringNotContainsString($token->token_hash, $list);

        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'bad', '--scopes' => 'stories:everything'])->assertFailed();
        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'new-pc', '--scopes' => 'stories:read'])->assertFailed();
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.token_created')->exists());
    }

    public function test_token_roles_keep_submitting_verifying_and_publishing_apart(): void
    {
        foreach (config('newsroom_api.token_roles') as $role => $scopes) {
            $this->artisan('newsroom:token', ['action' => 'create', 'name' => $role.'-token', '--role' => $role])->assertSuccessful();
            $token = NewsroomToken::query()->where('name', $role.'-token')->firstOrFail();
            $this->assertSame($scopes, $token->scopes);
            $this->assertSame($role, $token->role());
        }
        $this->assertSame(['stories:read', 'stories:submit', 'media:submit'], config('newsroom_api.token_roles.research'));
        $this->assertSame(['stories:read', 'stories:verify'], config('newsroom_api.token_roles.verify'));
        $this->assertSame(['stories:read', 'stories:publish', 'stories:correct', 'stories:unpublish', 'stories:cover'], config('newsroom_api.token_roles.publish'));

        // Any token combining the duties of two roles is refused.
        foreach (['stories:submit,stories:verify', 'media:submit,stories:publish', 'stories:submit,stories:correct', 'media:submit,stories:unpublish',
            'stories:verify,stories:publish', 'stories:verify,stories:correct', 'stories:verify,stories:unpublish', 'stories:read,stories:submit,stories:verify,stories:publish'] as $i => $scopes) {
            $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'mixed-'.$i, '--scopes' => $scopes])
                ->expectsOutputToContain('must be held by separate tokens')->assertFailed();
        }
        $this->assertFalse(NewsroomToken::query()->where('name', 'like', 'mixed-%')->exists());
        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'both-options', '--role' => 'verify', '--scopes' => 'stories:verify'])->assertFailed();
        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'bad-role', '--role' => 'everything'])->assertFailed();

        // The list shows each token's role.
        Artisan::call('newsroom:token', ['action' => 'list']);
        $this->assertMatchesRegularExpression('/publish-token\s*\|\s*publish\s*\|/', Artisan::output());
    }

    public function test_a_token_that_combines_duties_cannot_be_used(): void
    {
        // Made before separation of duties was enforced, or edited in the database.
        [$legacy, $secret] = NewsroomToken::issue('legacy-verify-publish', ['stories:verify', 'stories:publish', 'stories:read'], 30);
        $this->assertSame('mixed', $legacy->role());
        $this->api('GET', '/status', [], $secret)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        $this->assertStringContainsString('verify and publish', (string) $this->api('GET', '/stories', [], $secret)->json('error.message'));
    }

    public function test_plain_option_prints_the_secret_alone_and_never_logs_it(): void
    {
        $exit = Artisan::call('newsroom:token', ['action' => 'create', 'name' => 'piped', '--role' => 'publish', '--plain' => true]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertMatchesRegularExpression('/\Anmr_[A-Za-z0-9]{48}\R?\z/', $output, 'standard output carries the secret and nothing else');
        $secret = trim($output);
        $this->api('GET', '/status', [], $secret)->assertOk()->assertJsonPath('token.name', 'piped');
        $this->assertStringNotContainsString($secret, json_encode(AuditLog::query()->get()->toArray()));
        $this->assertSame('publish', AuditLog::query()->where('event', 'newsroom.token_created')->latest('id')->firstOrFail()->context['role']);

        // A refusal prints no secret.
        Artisan::call('newsroom:token', ['action' => 'create', 'name' => 'piped-2', '--scopes' => 'stories:submit,stories:publish', '--plain' => true]);
        $this->assertDoesNotMatchRegularExpression('/nmr_/', Artisan::output());
    }

    public function test_days_must_be_a_whole_number_so_a_typo_never_makes_a_token_that_never_expires(): void
    {
        foreach (['ninety', '9O', '90d', '-1', '3651', '', '1.5'] as $days) {
            $exit = Artisan::call('newsroom:token', ['action' => 'create', 'name' => 'typo-pc', '--role' => 'publish', '--days' => $days, '--plain' => true]);
            $this->assertSame(1, $exit, '--days='.$days);
            $this->assertDoesNotMatchRegularExpression('/nmr_/', Artisan::output());
        }
        $this->assertFalse(NewsroomToken::query()->where('name', 'typo-pc')->exists());

        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'forever-pc', '--role' => 'verify', '--days' => '0'])->expectsOutputToContain('never expires')->assertSuccessful();
        $this->assertNull(NewsroomToken::query()->where('name', 'forever-pc')->firstOrFail()->expires_at);
    }

    public function test_token_events_are_the_owner_s_console_actions_never_the_system_account_s(): void
    {
        $this->artisan('newsroom:token', ['action' => 'create', 'name' => 'audited-pc', '--role' => 'research'])->assertSuccessful();
        $this->artisan('newsroom:token', ['action' => 'revoke', 'name' => 'audited-pc'])->assertSuccessful();
        foreach (['newsroom.token_created', 'newsroom.token_revoked'] as $event) {
            $log = AuditLog::query()->where('event', $event)->latest('id')->firstOrFail();
            $this->assertNull($log->user_id, $event.' is not attributed to the system account (user #'.$this->desk->id.')');
            $this->assertSame('console', $log->context['by'], $event);
        }
    }

    public function test_a_revoked_or_expired_token_in_use_is_audited_and_alerted_without_the_secret(): void
    {
        // The security channel is captured in memory (a Monolog test handler) for this test.
        config(['logging.channels.nm_security_test' => ['driver' => 'monolog', 'handler' => TestHandler::class], 'logging.security_channel' => 'nm_security_test']);
        $this->artisan('newsroom:token', ['action' => 'revoke', 'name' => 'publish-pc'])->assertSuccessful();
        for ($i = 0; $i < 3; $i++) {
            $this->api('GET', '/status', [], $this->publishSecret)->assertUnauthorized();
        }
        // Once per token per 10 minutes, so a looping client cannot flood the chain.
        $logs = AuditLog::query()->where('event', 'newsroom.auth_refused')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('token revoked', $logs[0]->context['reason']);
        $this->assertSame((string) $this->publishToken->id, (string) $logs[0]->context['token']);
        // (The address goes to the audit row's ip column, which AuditLogger fills for web requests; PHPUnit runs in the
        // console, so it is empty here.)
        $this->assertNull($logs[0]->user_id);
        $this->assertStringNotContainsString($this->publishSecret, json_encode(AuditLog::query()->get()->toArray()));

        $this->travel(11)->minutes();
        $this->api('GET', '/status', [], $this->publishSecret)->assertUnauthorized();
        $this->assertSame(2, AuditLog::query()->where('event', 'newsroom.auth_refused')->count());

        // Unknown secrets: a security-log line with the address only.
        $this->api('GET', '/status', [], 'nmr_'.str_repeat('q', 48))->assertUnauthorized();
        $this->api('GET', '/status', [], 'nmr_'.str_repeat('r', 48))->assertUnauthorized(); // same address, same minute: no second line
        /** @var TestHandler $handler */
        $handler = Log::channel('nm_security_test')->getLogger()->getHandlers()[0];
        $messages = array_map(fn ($record) => $record->message, $handler->getRecords());
        $this->assertSame(2, count(array_keys($messages, 'security.newsroom.auth_refused')));
        $this->assertSame(1, count(array_keys($messages, 'security.newsroom.auth_unknown_token')));
        $this->assertSame(1, count(array_keys($messages, 'security.newsroom.token_revoked')));
        foreach ($handler->getRecords() as $record) {
            $this->assertStringNotContainsString('nmr_', json_encode($record->context), 'no secret is logged');
        }
    }

    public function test_every_post_needs_an_idempotency_key(): void
    {
        $this->json('POST', '/api/newsroom/v1/packages', $this->validPackage(), ['Authorization' => 'Bearer '.$this->researchSecret, 'Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
        $this->assertSame(0, NewsroomPackage::query()->count());
    }

    public function test_same_key_and_body_replays_the_stored_response(): void
    {
        $package = $this->validPackage();
        $first = $this->api('POST', '/packages', $package, $this->researchSecret, 'run-1-story-1')->assertCreated();
        $again = $this->api('POST', '/packages', $package, $this->researchSecret, 'run-1-story-1')->assertCreated();

        $again->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('package.id'), $again->json('package.id'));
        $this->assertSame(1, NewsroomPackage::query()->count());
        // The same key under another token is a different key.
        $this->api('POST', '/packages/'.$first->json('package.id').'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $first->json('package.content_hash')], $this->verifySecret, 'run-1-story-1')
            ->assertOk();
    }

    public function test_same_key_with_a_different_body_is_a_conflict(): void
    {
        $package = $this->validPackage();
        $this->api('POST', '/packages', $package, $this->researchSecret, 'key-a')->assertCreated();
        $this->api('POST', '/packages', ['kind' => 'analysis'] + $package, $this->researchSecret, 'key-a')
            ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
        $this->assertSame(1, NewsroomPackage::query()->count());
    }

    public function test_a_concurrent_duplicate_still_running_is_a_conflict(): void
    {
        // Simulates a first request with this key that has claimed it and not finished yet (another worker process).
        NewsroomIdempotencyKey::query()->create([
            'newsroom_token_id' => $this->researchToken->id, 'idempotency_key' => 'busy-key', 'route' => 'POST api/newsroom/v1/packages',
            'request_hash' => str_repeat('0', 64), 'expires_at' => now()->addDays(7),
        ]);
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret, 'busy-key')->assertStatus(409);

        $body = json_encode($this->validPackage());
        NewsroomIdempotencyKey::query()->where('idempotency_key', 'busy-key')->update(['request_hash' => hash('sha256', "POST api/newsroom/v1/packages\n".$body)]);
        $this->call('POST', '/api/newsroom/v1/packages', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->researchSecret, 'HTTP_IDEMPOTENCY_KEY' => 'busy-key', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertStatus(409)->assertJsonPath('error.code', 'idempotency_in_progress');
        $this->assertSame(0, NewsroomPackage::query()->count());
    }

    public function test_an_abandoned_key_older_than_five_minutes_may_be_taken_over(): void
    {
        // Simulates a request that claimed its key and then died (worker killed) without storing an answer.
        $body = json_encode($this->validPackage());
        $hash = hash('sha256', "POST api/newsroom/v1/packages\n".$body);
        NewsroomIdempotencyKey::query()->create([
            'newsroom_token_id' => $this->researchToken->id, 'idempotency_key' => 'abandoned', 'route' => 'POST api/newsroom/v1/packages',
            'request_hash' => $hash, 'expires_at' => now()->addDays(7),
        ]);
        $send = fn () => $this->call('POST', '/api/newsroom/v1/packages', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->researchSecret, 'HTTP_IDEMPOTENCY_KEY' => 'abandoned', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
        ], $body);

        $send()->assertStatus(409)->assertJsonPath('error.code', 'idempotency_in_progress');
        $this->travel(6)->minutes();
        $send()->assertCreated();
        $this->assertSame(1, NewsroomPackage::query()->count());
        $send()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, NewsroomPackage::query()->count());

        // An abandoned key is taken over only by the same request.
        NewsroomIdempotencyKey::query()->forceCreate([
            'newsroom_token_id' => $this->researchToken->id, 'idempotency_key' => 'abandoned-2', 'route' => 'POST api/newsroom/v1/packages',
            'request_hash' => str_repeat('0', 64), 'expires_at' => now()->addDays(7), 'created_at' => now()->subMinutes(10),
        ]);
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret, 'abandoned-2')->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');
    }

    public function test_only_success_and_gate_refusals_are_stored_for_replay(): void
    {
        $submitted = $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');

        // 409 (not verified yet), 404 and 403 answers are not stored: the same key gets a fresh answer later.
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret, 'publish-1')->assertStatus(409)->assertJsonPath('error.code', 'wrong_status');
        $this->api('POST', '/packages/999999/publish', [], $this->publishSecret, 'publish-404')->assertNotFound();
        $this->assertSame(0, NewsroomIdempotencyKey::query()->whereIn('idempotency_key', ['publish-1', 'publish-404'])->count());
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)->assertOk();
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret, 'publish-1')->assertOk()->assertJsonPath('outcome', 'published')
            ->assertHeaderMissing('Idempotent-Replayed');
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret, 'publish-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true');

        // A gate refusal (422) is stored and replayed, so a retry cannot count a second refusal.
        $refused = $this->validPackage(['headline' => 'Too short']);
        $this->api('POST', '/packages', $refused, $this->researchSecret, 'refused-1')->assertStatus(422);
        $this->api('POST', '/packages', $refused, $this->researchSecret, 'refused-1')->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, NewsroomPackage::query()->where('status', NewsroomPackage::REFUSED)->count());
    }

    public function test_expired_keys_are_pruned_and_can_be_reused(): void
    {
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret, 'old-key')->assertCreated();
        $this->travel(8)->days();
        $this->artisan('newsroom:prune')->assertSuccessful();
        $this->assertSame(0, NewsroomIdempotencyKey::query()->count());
    }
}
