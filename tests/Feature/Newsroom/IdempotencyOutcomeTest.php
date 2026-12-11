<?php

namespace Tests\Feature\Newsroom;

use App\Models\Correction;
use App\Models\NewsroomIdempotencyKey;
use App\Services\ContentCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the Idempotency-Key store keeps (R2-1, R2-11, R2-28, R2-32): dry-run checks are never replayed, only package
 * gate refusals among the 422s are stored, and a 5xx after the handler may have written data keeps the key as
 * "outcome unknown" so a retry never runs the handler twice.
 *
 * SIMULATION: source pages come from Http::fake (one source "down" then "up" again); the server error is simulated by a
 * content cache whose bump() throws after the correction was written. No real site or cache outage is involved.
 */
class IdempotencyOutcomeTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
    }

    public function test_simulated_a_check_is_never_replayed_so_a_source_that_came_back_passes(): void
    {
        $down = true;
        $page = $this->sourcePage(...array_column($this->validPackage()['sources'], 'excerpt'));
        Http::fake(['*' => function () use (&$down, $page) {
            return $down ? Http::response('Service unavailable', 503, ['Content-Type' => 'text/html'])
                : Http::response($page, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }]);
        $package = $this->validPackage();

        $this->api('POST', '/packages/check', $package, $this->researchSecret, 'check-1')->assertOk()->assertJsonPath('ok', false);
        $down = false;
        $this->api('POST', '/packages/check', $package, $this->researchSecret, 'check-1')->assertOk()->assertJsonPath('ok', true)
            ->assertHeaderMissing('Idempotent-Replayed');
        $this->assertSame(0, NewsroomIdempotencyKey::query()->count(), 'a check claims and stores nothing');

        // The header is still required.
        $this->json('POST', '/api/newsroom/v1/packages/check', $package, ['Authorization' => 'Bearer '.$this->researchSecret, 'Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
    }

    public function test_simulated_a_422_that_is_not_a_package_gate_refusal_releases_the_key(): void
    {
        $this->fakeWeb();
        // A validation error (no package stored, nothing counted): the same key is free for a corrected retry.
        $this->api('POST', '/packages', ['headline' => 'Only a headline'], $this->researchSecret, 'bad-body')->assertStatus(422)->assertJsonValidationErrors('summary');
        $this->assertSame(0, NewsroomIdempotencyKey::query()->where('idempotency_key', 'bad-body')->count());
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret, 'bad-body')->assertCreated();

        // A gate refusal is still stored and replayed (a retry cannot count a second refusal).
        $refused = $this->validPackage(['headline' => 'Too short', 'sources' => $this->otherSources('r')]);
        $this->api('POST', '/packages', $refused, $this->researchSecret, 'gate-refusal')->assertStatus(422)->assertJsonPath('package.status', 'refused');
        $this->api('POST', '/packages', $refused, $this->researchSecret, 'gate-refusal')->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
    }

    public function test_simulated_a_server_error_after_a_write_keeps_the_key_and_never_runs_the_handler_twice(): void
    {
        $this->fakeWeb();
        $id = $this->verifiedPackage();
        $articleId = (int) $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id');

        // The correction is written, then the cache bump fails: the request ends in a 500 after its write.
        $cache = new class extends ContentCache
        {
            public bool $down = true;

            public function bump(): void
            {
                if ($this->down) {
                    throw new \RuntimeException('simulated cache outage');
                }
                parent::bump();
            }
        };
        $this->app->instance(ContentCache::class, $cache);
        $body = ['type' => 'correction', 'note' => 'The rate decision was announced on Tuesday, not Monday.'];
        $this->api('POST', '/stories/'.$articleId.'/corrections', $body, $this->publishSecret, 'fix-1')->assertStatus(500);
        $this->assertSame(1, Correction::query()->where('article_id', $articleId)->count());

        // Retries with the same key (the runner retries a 5xx) are told the outcome is unknown; no second correction.
        foreach ([1, 2, 3] as $retry) {
            $this->api('POST', '/stories/'.$articleId.'/corrections', $body, $this->publishSecret, 'fix-1')
                ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_outcome_unknown');
        }
        $this->assertSame(1, Correction::query()->where('article_id', $articleId)->count());
        // The same key with another body is still a reused key.
        $this->api('POST', '/stories/'.$articleId.'/corrections', ['note' => 'Something else entirely, ten characters.'] + $body, $this->publishSecret, 'fix-1')
            ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_key_reused');

        // After 24 hours the key is free again.
        $this->travel(25)->hours();
        $cache->down = false;
        $this->api('POST', '/stories/'.$articleId.'/corrections', $body, $this->publishSecret, 'fix-1')->assertCreated();
    }

    public function test_simulated_a_server_error_before_any_write_releases_the_key(): void
    {
        // Commons cannot be read: 502 commons_unavailable before anything is stored, so the key may be retried.
        Http::fake(['https://commons.wikimedia.org/*' => fn () => Http::response('Server error', 503, ['Content-Type' => 'text/html'])]);
        $this->api('POST', '/media', ['file_url' => 'https://commons.wikimedia.org/wiki/File:X.jpg', 'alt' => 'An image of something'], $this->researchSecret, 'media-1')
            ->assertStatus(502)->assertJsonPath('error.code', 'commons_unavailable');
        $this->assertSame(0, NewsroomIdempotencyKey::query()->where('idempotency_key', 'media-1')->count());
    }
}
