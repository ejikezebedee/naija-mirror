<?php

namespace Tests\Feature\Newsroom;

use App\Models\AuditLog;
use App\Models\NewsroomPackage;
use App\Models\NewsroomToken;
use App\Models\NewsroomVerification;
use App\Services\Newsroom\NewsroomDesk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * A package's life after submission: withdrawal by its submitter, a fail verdict that refuses it for good, a
 * verification race that can never turn a recorded fail into "verified" (R2-2, R2-18), the refusal count "in a row"
 * (R2-76), and the desk's pause read past a stale settings cache (R2-49).
 *
 * SIMULATION: source reachability is answered by Http::fake; the concurrent verification is simulated by changing the
 * row in the database right after the request has read it (as a second request committing first would).
 */
class PackageLifecycleTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        $this->fakeWeb();
    }

    public function test_the_submitter_withdraws_an_unpublished_package_and_the_story_is_no_longer_a_duplicate(): void
    {
        $submitted = $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        // While it is open, the same story is a duplicate.
        $this->api('POST', '/packages/check', $this->validPackage(), $this->researchSecret)->assertOk()->assertJsonPath('ok', false);

        // Only a research token (stories:submit) may call it, and only the one that submitted the package.
        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'Not published today'], $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        [, $otherResearch] = NewsroomToken::issue('research-2', ['stories:submit', 'media:submit', 'stories:read'], 30);
        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'Not published today'], $otherResearch)->assertForbidden()->assertJsonPath('error.code', 'not_submitter');
        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'no'], $this->researchSecret)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->api('POST', '/packages/999999/withdraw', ['reason' => 'Not published today'], $this->researchSecret)->assertNotFound();

        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'Not published today'], $this->researchSecret, 'withdraw-1')
            ->assertOk()->assertExactJson(['id' => $id, 'status' => 'withdrawn']);
        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'Not published today'], $this->researchSecret, 'withdraw-1')
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(NewsroomPackage::WITHDRAWN, NewsroomPackage::query()->findOrFail($id)->status);
        $log = AuditLog::query()->where('event', 'newsroom.withdrawn')->sole();
        $this->assertSame('Not published today', $log->context['reason']);

        // Final: not again, never verified or published.
        $this->api('POST', '/packages/'.$id.'/withdraw', ['reason' => 'Not published today'], $this->researchSecret)->assertStatus(409)->assertJsonPath('error.code', 'not_withdrawable');
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'wrong_status');
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(409)->assertJsonPath('error.code', 'wrong_status');

        // The story can be submitted again tomorrow: a withdrawn package is never a duplicate.
        $this->api('POST', '/packages/check', $this->validPackage(), $this->researchSecret)->assertOk()->assertJsonPath('ok', true);
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $this->assertSame(0, app(NewsroomDesk::class)->refusals());
    }

    public function test_a_verified_or_held_package_can_be_withdrawn_but_not_a_published_or_refused_one(): void
    {
        $verified = $this->verifiedPackage();
        $this->api('POST', '/packages/'.$verified.'/withdraw', ['reason' => 'Run ended'], $this->researchSecret)->assertOk();

        $held = $this->verifiedPackage(['headline' => 'Lagos port congestion eases as new clearance system starts work', 'sources' => $this->otherSources('held')]);
        app(NewsroomDesk::class)->pause('test pause');
        $this->api('POST', '/packages/'.$held.'/publish', [], $this->publishSecret)->assertStatus(423);
        $this->api('POST', '/packages/'.$held.'/withdraw', ['reason' => 'Run ended'], $this->researchSecret)->assertOk();
        app(NewsroomDesk::class)->resume();

        $published = $this->verifiedPackage(['headline' => 'Senate passes the revised budget bill after a long debate', 'sources' => $this->otherSources('pub')]);
        $this->api('POST', '/packages/'.$published.'/publish', [], $this->publishSecret)->assertOk();
        $this->api('POST', '/packages/'.$published.'/withdraw', ['reason' => 'Run ended'], $this->researchSecret)->assertStatus(409)->assertJsonPath('error.code', 'not_withdrawable');

        $refused = (int) $this->api('POST', '/packages', $this->validPackage(['headline' => 'Too short', 'sources' => $this->otherSources('ref')]), $this->researchSecret)
            ->assertStatus(422)->json('package.id');
        $this->api('POST', '/packages/'.$refused.'/withdraw', ['reason' => 'Run ended'], $this->researchSecret)->assertStatus(409)->assertJsonPath('error.code', 'not_withdrawable');
    }

    public function test_a_fail_verdict_refuses_the_package_with_code_verification_failed_and_frees_the_story(): void
    {
        $submitted = $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'fail', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret, 'verify-1')
            ->assertStatus(422)->assertJsonPath('error.code', 'verification_failed')->assertJsonPath('package.status', 'refused');
        // Stored: a retry with the same key is the same answer, not a second refusal.
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'fail', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret, 'verify-1')
            ->assertStatus(422)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame(1, app(NewsroomDesk::class)->refusals());
        // A refused package is not an open duplicate.
        $this->api('POST', '/packages/check', $this->validPackage(), $this->researchSecret)->assertOk()->assertJsonPath('ok', true);
    }

    public function test_simulated_a_concurrent_fail_verdict_is_never_overwritten_by_a_pass(): void
    {
        $submitted = $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $id = (int) $submitted->json('package.id');

        // Another verification request (verdict fail) commits right after this request has read the package.
        $done = false;
        NewsroomPackage::retrieved(function (NewsroomPackage $package) use (&$done, $id) {
            if (! $done && $package->id === $id && $package->status === NewsroomPackage::SUBMITTED) {
                $done = true;
                NewsroomPackage::query()->whereKey($id)->update(['status' => NewsroomPackage::REFUSED, 'reason' => 'G6: the verifier\'s verdict is fail']);
            }
        });
        $this->api('POST', '/packages/'.$id.'/verification', ['verdict' => 'pass', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'wrong_status');

        $this->assertTrue($done);
        $this->assertSame(NewsroomPackage::REFUSED, NewsroomPackage::query()->findOrFail($id)->status);
        $this->assertSame(0, NewsroomVerification::query()->where('newsroom_package_id', $id)->count(), 'the losing verdict is not recorded');
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(409);
    }

    public function test_refusals_count_only_in_a_row_a_success_at_the_same_stage_resets_the_count(): void
    {
        $desk = app(NewsroomDesk::class);
        for ($i = 0; $i < 4; $i++) {
            $this->api('POST', '/packages', $this->validPackage(['headline' => 'Too short '.$i, 'sources' => $this->otherSources('x'.$i)]), $this->researchSecret)->assertStatus(422);
        }
        $this->assertSame(4, $desk->refusals('submit'));
        $this->assertSame(4, $desk->refusals());

        // An accepted submission between refusals breaks the run.
        $this->api('POST', '/packages', $this->validPackage(), $this->researchSecret)->assertCreated();
        $this->assertSame(0, $desk->refusals());
        $this->api('POST', '/packages', $this->validPackage(['headline' => 'Too short again', 'sources' => $this->otherSources('y')]), $this->researchSecret)->assertStatus(422);
        $this->assertSame(1, $desk->refusals('submit'));
        $this->assertNull($desk->pausedReason());
    }

    /**
     * Fail verdicts are counted on their own: accepted submissions (such as the next run's research) do not clear them,
     * so five failed verifications in a row pause the desk even when submissions succeed in between. Only a passing
     * verification breaks that run, and it does not touch the other stages' counts.
     */
    public function test_accepted_submissions_do_not_clear_the_count_of_failed_verifications(): void
    {
        config(['newsroom_api.refusals_to_pause_verification' => 5]); // the counting rule, at a small limit
        $desk = app(NewsroomDesk::class);
        $headlines = [
            'Lagos port congestion eases as new clearance system starts work',
            'Senate passes the revised budget bill after a long debate',
            'Kano state opens new primary health centres this week',
            'Federal government announces new rail link between Ibadan and Ilorin',
            'Rivers state teachers resume classes after the strike is called off',
        ];
        foreach ($headlines as $i => $headline) {
            $this->assertNull($desk->pausedReason(), 'not paused before fail verdict '.($i + 1));
            $submitted = $this->api('POST', '/packages', $this->validPackage(['headline' => $headline, 'sources' => $this->otherSources('vf-'.$i)]), $this->researchSecret)->assertCreated();
            $this->api('POST', '/packages/'.$submitted->json('package.id').'/verification', ['verdict' => 'fail', 'unsupported_statements' => [], 'content_hash' => $submitted->json('package.content_hash')], $this->verifySecret)
                ->assertStatus(422)->assertJsonPath('error.code', 'verification_failed');
        }

        $this->assertSame(5, $desk->refusals('verification'));
        $this->assertSame(0, $desk->refusals('submit'));
        $this->assertStringContainsString('5 server refusals in a row at the verification stage', (string) $desk->pausedReason());

        // Resume clears every stage.
        $this->assertTrue($desk->resume());
        $this->assertSame(0, $desk->refusals());

        // A passing verification clears the verification count only.
        $desk->recordRefusal('verification', 'test');
        $desk->recordRefusal('publish', 'test');
        $this->verifiedPackage(['headline' => 'Abuja residents welcome repairs on the airport road', 'sources' => $this->otherSources('vf-pass')]);
        $this->assertSame(0, $desk->refusals('verification'));
        $this->assertSame(1, $desk->refusals('publish'));
    }

    /** Failed verifications pause only after refusals_to_pause_verification (default 25) in a row; the other stages still at 5. */
    public function test_failed_verifications_pause_at_their_own_higher_limit(): void
    {
        $desk = app(NewsroomDesk::class);
        $this->assertSame(25, (int) config('newsroom_api.refusals_to_pause_verification'));
        for ($i = 1; $i <= 24; $i++) {
            $desk->recordRefusal('verification', 'fail '.$i);
        }
        $this->assertNull($desk->pausedReason(), '24 failed verifications in a row do not pause');
        $desk->recordRefusal('verification', 'fail 25');
        $this->assertStringContainsString('25 server refusals in a row at the verification stage', (string) $desk->pausedReason());

        $this->assertTrue($desk->resume());
        for ($i = 1; $i <= 5; $i++) {
            $desk->recordRefusal('publish', 'refused '.$i);
        }
        $this->assertStringContainsString('5 server refusals in a row at the publish stage', (string) $desk->pausedReason());
    }

    public function test_a_stale_settings_cache_cannot_hide_a_pause(): void
    {
        $desk = app(NewsroomDesk::class);
        $id = $this->verifiedPackage();
        $desk->pause('five refusals');
        // A page request read the settings before the pause committed and wrote that snapshot back after it.
        $stale = Cache::get('settings:all', []);
        Cache::forever('settings:all', array_diff_key((array) $stale, ['newsroom.ai_paused_reason' => true]) + ['newsroom.ai_enabled' => true]);

        $this->assertSame('desk_paused', $desk->publishBlock()['code'] ?? null);
        $this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertStatus(423)->assertJsonPath('error.code', 'desk_paused');
        $this->api('GET', '/status', [], $this->publishSecret)->assertJsonPath('desk.paused', true);
    }
}
