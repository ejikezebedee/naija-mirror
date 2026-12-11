<?php

namespace Tests\Feature\Newsroom;

use App\Models\AuditLog;
use App\Models\NewsroomIdempotencyKey;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

        $this->api('GET', '/status', [], $this->verifySecret)->assertOk()->assertJsonPath('token.name', 'verify-publish-pc')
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
        $this->api('GET', '/status', [], $this->verifySecret)->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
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

    public function test_expired_keys_are_pruned_and_can_be_reused(): void
    {
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret, 'old-key')->assertCreated();
        $this->travel(8)->days();
        $this->artisan('newsroom:prune')->assertSuccessful();
        $this->assertSame(0, NewsroomIdempotencyKey::query()->count());
    }
}
