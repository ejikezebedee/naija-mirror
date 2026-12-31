<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Media;
use App\Models\NewsroomCoverProposal;
use App\Models\Setting;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Media\MalwareScanner;
use App\Services\Newsroom\EditorialGates;
use App\Services\Newsroom\NewsroomCovers;
use App\Services\Newsroom\NewsroomDesk;
use App\Services\Newsroom\NewsroomRefusal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /stories/uncovered, POST /stories/{id}/cover-proposals (research), POST /cover-proposals/{id}/verification
 * (verify) and POST /stories/{id}/cover (publish): a free-licence cover for a live AI story that went out without one
 * (owner, 2026-12-12: "a lot of already published news has no cover image"), with three tokens for three duties.
 *
 * SIMULATION: source pages, the Commons API and the image download are Http::fake answers; the malware scanner is a test
 * double. These tests show the server's rules, not the live Commons API.
 */
class StoryCoverTest extends TestCase
{
    use NewsroomApiHelpers;
    use RefreshDatabase;

    private const FILE_PAGE = 'https://commons.wikimedia.org/wiki/File:CBN_Headquarters_Abuja.jpg';

    private const FILE_URL = 'https://upload.wikimedia.org/wikipedia/commons/a/ab/CBN_Headquarters_Abuja.jpg';

    private const ALT = 'The Central Bank of Nigeria headquarters building in Abuja';

    private const CAPTION = 'The Central Bank of Nigeria headquarters in Abuja. File photo, 2019.';

    private string $licence = 'CC BY-SA 4.0';

    private string $scan = 'clean';

    /** The green of the fake Commons photo: another value is another file (another sha256). */
    private int $shade = 120;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNewsroom();
        Storage::fake('local');
        Storage::fake('public');
        $this->app->instance(MalwareScanner::class, new class($this) implements MalwareScanner
        {
            public function __construct(private StoryCoverTest $test) {}

            public function scan(string $absolutePath): array
            {
                return ['status' => $this->test->scanResult(), 'detail' => 'test double'];
            }
        });
        $this->fakeWeb([
            'https://commons.wikimedia.org/*' => fn () => Http::response(['query' => ['pages' => [[
                'title' => 'File:CBN Headquarters Abuja.jpg',
                'imageinfo' => [[
                    'url' => self::FILE_URL, 'size' => 40000, 'mime' => 'image/jpeg', 'width' => 640, 'height' => 400,
                    'extmetadata' => ['LicenseShortName' => ['value' => $this->licence], 'Artist' => ['value' => 'Jane Example'], 'ImageDescription' => ['value' => 'Building']],
                ]],
            ]]]], 200, ['Content-Type' => 'application/json; charset=utf-8']),
            'https://upload.wikimedia.org/*' => fn () => Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
    }

    public function scanResult(): string
    {
        return $this->scan;
    }

    public function test_simulated_a_cover_is_proposed_checked_and_attached_by_three_tokens_as_a_new_revision_that_keeps_its_publication_time(): void
    {
        $article = $this->publishedStory();
        $publishedAt = $article->publish_at?->toIso8601String();
        $firstPublished = $article->first_published_at?->toIso8601String();
        $this->travel(2)->hours();

        $listed = $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->assertOk()->json('stories');
        $this->assertSame([$article->id], array_column($listed, 'id'));
        $this->assertSame($article->revision, $listed[0]['revision']);
        $this->assertSame('business', $listed[0]['section']);
        $this->assertSame('Premium Times', $listed[0]['sources'][0]['outlet']);
        $this->assertNotNull($listed[0]['sources'][0]['url']);
        // Final review of f0f844a: a source readers see unlinked (here its publisher names a movement) has no address here.
        $article->sourceRecords()->create(['title' => 'Bulletin', 'url' => 'https://biafra-voice.net/a', 'publisher' => 'Radio Biafra', 'source_type' => 'media', 'position' => 99]);
        $sources = $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->assertOk()->json('stories.0.sources');
        $this->assertSame(['Radio Biafra', null], [end($sources)['outlet'], end($sources)['url']]);
        $article->sourceRecords()->where('position', 99)->delete();
        // Round 8 of PR 62, item 5: titles and publishers as readers see them, also after the known list grows.
        $article->sourceRecords()->create(['title' => 'Report from newly-listed.org', 'url' => 'https://www.vanguardngr.com/z', 'publisher' => 'newly-listed.org', 'source_type' => 'media', 'position' => 99]);
        $sources = $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->json('stories.0.sources');
        $this->assertSame('Report from newly-listed.org', end($sources)['title']);
        config(['autonomist_movements.movement_domains' => [...config('autonomist_movements.movement_domains'), 'newly-listed.org']]);
        $sources = $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->assertOk()->json('stories.0.sources');
        $this->assertSame(['Title withheld', null, 'https://www.vanguardngr.com/z'], [end($sources)['title'], end($sources)['outlet'], end($sources)['url']]);
        $article->sourceRecords()->where('position', 99)->delete();

        // Step 1, research token: the photo is imported and gated; readers see nothing yet.
        $proposal = $this->propose($article, ['caption' => self::CAPTION, 'revision' => $article->revision])
            ->assertCreated()->assertJsonPath('media_created', true)->assertJsonPath('proposal.status', 'submitted')->json('proposal');
        $this->assertSame(self::FILE_PAGE, $proposal['media']['source_url']);
        $this->assertSame(self::ALT, $proposal['media']['alt']);
        $this->assertNull($article->fresh()->lead_media_id);
        $this->assertSame($article->revision, $article->fresh()->revision);

        // Step 2, verify token: the independent check, bound to the content hash.
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', ['verdict' => 'pass', 'problems' => [], 'content_hash' => $proposal['content_hash']], $this->verifySecret)
            ->assertOk()->assertJsonPath('proposal.status', 'verified');
        $this->assertNull($article->fresh()->lead_media_id);

        // Step 3, publish token: attached.
        $key = 'cover-'.$article->id;
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret, $key)
            ->assertOk()->assertJsonPath('article.status', 'published')->assertJsonPath('proposal.status', 'attached');

        $fresh = $article->fresh();
        $media = Media::query()->findOrFail($proposal['media']['id']);
        $this->assertSame($media->id, $fresh->lead_media_id);
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertSame($this->desk->id, $media->uploaded_by);
        $this->assertSame('Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons', $media->credit);
        $this->assertSame($article->revision + 1, $fresh->revision);
        $this->assertSame($publishedAt, $fresh->publish_at?->toIso8601String());
        $this->assertSame($firstPublished, $fresh->first_published_at?->toIso8601String());
        $this->assertTrue(ArticleRevision::query()->where('article_id', $article->id)->where('event', 'newsroom_cover_added')->where('user_id', $this->desk->id)->exists());
        $this->assertFalse($fresh->editedByStaff());
        $log = AuditLog::query()->where('event', 'newsroom.cover_added')->firstOrFail();
        $this->assertSame((string) $this->publishToken->id, (string) $log->context['token']);
        $this->assertSame((string) $this->researchToken->id, (string) $log->context['proposed_by']);
        $this->assertSame((string) $this->verifyToken->id, (string) $log->context['checked_by']);
        $this->assertSame((string) $media->id, (string) $log->context['media']);
        $this->assertTrue(AuditLog::query()->where('event', 'article.newsroom_cover_added')->exists());
        $this->get('/news/'.$fresh->slug)->assertOk()->assertSee(self::CAPTION)->assertSee('Photo: Jane Example', false);
        $this->assertSame([], $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->json('stories'));

        // The same request again (same key) is replayed; the used proposal cannot be attached again; a new proposal for
        // the story is refused because it now has a cover.
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret, $key)
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        $this->propose($fresh)->assertStatus(409)->assertJsonPath('error.code', 'has_cover');
        $this->assertSame($article->revision + 1, $fresh->fresh()->revision);
        $this->assertSame(1, Media::query()->count());
    }

    /**
     * Review finding (separation of duties): the publish token alone can put no photo in front of readers. It may not
     * import or propose one, and it may attach only a proposal another token checked against its content hash.
     */
    public function test_simulated_the_publish_token_alone_cannot_put_a_photo_on_a_story(): void
    {
        $article = $this->publishedStory();
        $this->propose($article, [], $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT], $this->publishSecret)->assertForbidden();

        // A proposal nobody checked cannot be attached.
        $proposal = $this->propose($article)->assertCreated()->json('proposal');
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        // The proposer and the publisher cannot check it; the checker must have seen this version.
        $check = ['verdict' => 'pass', 'problems' => [], 'content_hash' => $proposal['content_hash']];
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', $check, $this->researchSecret)->assertForbidden();
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', $check, $this->publishSecret)->assertForbidden();
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', ['content_hash' => str_repeat('0', 64)] + $check, $this->verifySecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'hash_mismatch');
        // A failed check refuses the proposal for good.
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', ['verdict' => 'fail', 'problems' => ['The photo shows another building.']] + $check, $this->verifySecret)
            ->assertOk()->assertJsonPath('proposal.status', 'refused');
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', $check, $this->verifySecret)->assertStatus(409)->assertJsonPath('error.code', 'wrong_status');
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'not_verified');
        $this->assertNull($article->fresh()->lead_media_id);

        // A checked proposal for one story cannot be attached to another.
        $other = $this->publishedStory('b', 'Nigerian banks adjust lending rates after central bank decision');
        $checked = $this->checkedProposal($article);
        $this->api('POST', '/stories/'.$other->id.'/cover', ['proposal_id' => $checked['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'wrong_story');

        // Defence in depth (a misconfigured token cannot pass authentication with two duties, so tested on the service):
        // the token that checked or proposed the cover may not attach it.
        $covers = app(NewsroomCovers::class);
        $row = NewsroomCoverProposal::query()->findOrFail($checked['id']);
        foreach ([$this->verifyToken, $this->researchToken] as $token) {
            try {
                $covers->attach($article->fresh(), $row, $this->desk, $token);
                $this->fail('attached with a token that already had a duty for this cover');
            } catch (NewsroomRefusal $e) {
                $this->assertSame('same_token', $e->reason);
            }
        }
        $this->assertNull($article->fresh()->lead_media_id);
        $this->assertNull($other->fresh()->lead_media_id);
    }

    public function test_simulated_only_the_desks_own_untouched_stories_get_a_cover(): void
    {
        $article = $this->publishedStory();

        // A person's story (here an editor's, published without an image) is never touched.
        $editor = $this->staff(Role::Editor);
        $human = app(ArticleWorkflow::class)->create($editor, [
            'category_id' => Category::query()->where('slug', 'business')->value('id'), 'title' => 'A story written by a person on the desk',
            'excerpt' => 'A summary written by a person.', 'body' => str_repeat('Words written by a person. ', 40), 'body_format' => 'markdown',
            'kind' => 'news', 'status' => 'published', 'indexable' => true, 'comments_enabled' => true,
        ]);
        $this->propose($human)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->assertNull($human->fresh()->lead_media_id);
        $this->api('POST', '/stories/999999/cover-proposals', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT], $this->researchSecret)->assertNotFound();

        // A story a person has edited since is no longer the desk's to change.
        $workflow = app(ArticleWorkflow::class);
        $input = $workflow->currentInput($article);
        $input['body'] = $input['body']."\n\nAn editor added this paragraph.";
        $workflow->update($editor, $article, $input, $article->revision);
        $this->propose($article)->assertForbidden()->assertJsonPath('error.code', 'staff_edited');
        $this->assertSame(0, Media::query()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'wikimedia.org'));
    }

    public function test_simulated_stories_with_an_image_that_are_not_live_or_changed_since_are_refused(): void
    {
        $article = $this->publishedStory();

        // Read at another revision: refused before any network call.
        $this->propose($article, ['revision' => $article->revision - 1])->assertStatus(409)->assertJsonPath('error.code', 'conflict');

        // A branded illustration counts as an image: it is never replaced.
        Article::query()->whereKey($article->id)->update(['illustration' => 'city']);
        $this->propose($article)->assertStatus(409)->assertJsonPath('error.code', 'has_cover');
        Article::query()->whereKey($article->id)->update(['illustration' => null]);

        // Desk switched off: nothing happens.
        Setting::put('newsroom.ai_enabled', false);
        $this->propose($article)->assertStatus(423)->assertJsonPath('error.code', 'desk_off');
        Setting::put('newsroom.ai_enabled', true);

        // An unpublished (archived) story is not live.
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Duplicate of an earlier story.'], $this->publishSecret)->assertOk();
        $this->propose($article)->assertStatus(409)->assertJsonPath('error.code', 'not_published');
        $this->assertSame(0, Media::query()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'wikimedia.org'));
    }

    public function test_simulated_a_story_changed_after_the_check_or_a_paused_desk_gets_no_cover(): void
    {
        $article = $this->publishedStory();
        $proposal = $this->checkedProposal($article);

        Setting::put('newsroom.ai_paused_reason', 'test pause');
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(423)->assertJsonPath('error.code', 'desk_off');
        Setting::put('newsroom.ai_paused_reason', null);

        // The desk changed the story after the check (a new revision): the checked cover belongs to the old one.
        $workflow = app(ArticleWorkflow::class);
        $input = $workflow->currentInput($article->fresh());
        $input['excerpt'] = $input['excerpt'].' The committee meets again in March.';
        $workflow->update($this->desk, $article->fresh(), $input, $article->revision);
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        $this->assertNull($article->fresh()->lead_media_id);
    }

    public function test_simulated_licence_scan_and_text_refusals_leave_the_story_unchanged_and_are_audited(): void
    {
        $article = $this->publishedStory();

        $this->licence = 'CC BY-NC 4.0';
        $this->propose($article)->assertStatus(422)->assertJsonPath('error.code', 'licence');
        $this->licence = 'CC BY-SA 4.0';

        $this->propose($article, ['caption' => 'Bank officials said 40 staff work here.'])->assertStatus(422)->assertJsonPath('error.code', 'text_refused');

        // The scanner did not come back clean: the photo waits in the library, the story keeps no cover.
        $this->scan = 'error';
        $this->propose($article)->assertStatus(409)->assertJsonPath('error.code', 'image_not_approved');
        $this->assertSame(Media::STAGING, Media::query()->sole()->status);

        $fresh = $article->fresh();
        $this->assertNull($fresh->lead_media_id);
        $this->assertSame($article->revision, $fresh->revision);
        $this->assertSame(0, NewsroomCoverProposal::query()->count());
        $this->assertEqualsCanonicalizing(['licence', 'text_refused', 'image_not_approved'],
            AuditLog::query()->where('event', 'newsroom.cover_refused')->get()->map(fn ($log) => $log->context['reason'])->all());
    }

    /** Review finding: gate refusals of covers count toward the desk's automatic pause, at their own stage. */
    public function test_simulated_cover_gate_refusals_in_a_row_pause_the_desk_and_an_attached_cover_resets_the_count(): void
    {
        $article = $this->publishedStory();
        // A caption that copies ten words of a source excerpt; G5 refuses it at a copy limit of eight words (set only
        // around the cover requests, so the stories themselves are published under the normal limit).
        $copied = ['caption' => 'The Central Bank of Nigeria raised its benchmark interest rate, file photo'];
        $strict = fn () => config(['newsroom_api.gates.copy_run_words' => 8]);
        $normal = fn () => config(['newsroom_api.gates.copy_run_words' => 12]);
        $desk = app(NewsroomDesk::class);

        $strict();
        $this->propose($article, $copied)->assertStatus(422)->assertJsonPath('error.code', 'cover_refused');
        $normal();
        $this->assertSame(1, $desk->refusals('cover'));
        $this->assertSame(0, $desk->refusals('submit'));
        // The refused photo stays in the library with its text for a day (CommonsImporter::retext); then it may be retexted.
        $this->travel(25)->hours();
        $proposal = $this->checkedProposal($article, ['caption' => self::CAPTION]);
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)->assertOk();
        $this->assertSame(0, $desk->refusals('cover'));

        $limit = (int) config('newsroom_api.refusals_to_pause');
        $story = $this->publishedStory('b', 'Nigerian banks adjust lending rates after central bank decision');
        $this->shade = 40; // another photo, so its text is not held by the first story's cover
        for ($i = 0; $i < $limit; $i++) {
            $this->assertNull($desk->pausedReason());
            $strict();
            $this->propose($story, $copied)->assertStatus(422)->assertJsonPath('error.code', 'cover_refused');
            $normal();
        }
        $this->assertNotNull($desk->pausedReason());
        $this->assertStringContainsString('cover stage', (string) $desk->pausedReason());
    }

    /** Review finding: the daily cap holds on the server, whatever the runner does. */
    public function test_simulated_the_server_enforces_the_daily_cover_limit(): void
    {
        config(['newsroom_api.cover_daily_limit' => 1]);
        $first = $this->publishedStory();
        $second = $this->publishedStory('b', 'Nigerian banks adjust lending rates after central bank decision');
        $a = $this->checkedProposal($first, ['caption' => self::CAPTION]);
        $b = $this->checkedProposal($second, ['caption' => self::CAPTION]);
        $this->api('POST', '/stories/'.$first->id.'/cover', ['proposal_id' => $a['id']], $this->publishSecret)->assertOk();
        $this->api('POST', '/stories/'.$second->id.'/cover', ['proposal_id' => $b['id']], $this->publishSecret)
            ->assertStatus(429)->assertJsonPath('error.code', 'cover_daily_limit')->assertHeader('Retry-After');
        $this->assertNull($second->fresh()->lead_media_id);

        // The next day the checked proposal can go on; after 48 hours it has expired and must be proposed again.
        $this->travelTo(now()->addDay()->startOfDay()->addHour());
        $c = $this->checkedProposal($second, ['caption' => self::CAPTION]);
        $this->travel(49)->hours();
        $this->api('POST', '/stories/'.$second->id.'/cover', ['proposal_id' => $c['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'expired');
        $this->travel(-49)->hours();
        $this->api('POST', '/stories/'.$second->id.'/cover', ['proposal_id' => $b['id']], $this->publishSecret)->assertOk();
    }

    /**
     * Review finding (check-then-act): the image's text cannot change between the check and the attachment. An open
     * proposal holds it against a retext from POST /media, and attachment computes the checked hash again.
     */
    public function test_simulated_the_text_shown_with_a_checked_cover_cannot_change_before_it_is_attached(): void
    {
        $article = $this->publishedStory();
        $proposal = $this->checkedProposal($article, ['caption' => self::CAPTION]);

        // More than a day later, another package wants the same photo with other text: it gets the photo with the checked words while the proposal is open.
        $this->travel(25)->hours();
        $this->api('POST', '/media', ['file_url' => self::FILE_PAGE, 'alt' => 'Another description of the same building'], $this->researchSecret)
            ->assertOk()->assertJsonPath('texts_kept', true)->assertJsonPath('media.alt', self::ALT);
        $this->assertSame(self::ALT, Media::query()->sole()->alt);

        // Whatever changes the text (here directly), the cover is refused, the story keeps no photo, and it counts.
        Media::query()->whereKey($proposal['media']['id'])->update(['caption' => 'Protesters outside the bank in Abuja. File photo, 2019.']);
        $this->api('POST', '/stories/'.$article->id.'/cover', ['proposal_id' => $proposal['id']], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'cover_changed');
        $this->assertNull($article->fresh()->lead_media_id);
        $this->assertSame(NewsroomCoverProposal::VERIFIED, NewsroomCoverProposal::query()->findOrFail($proposal['id'])->status);
        $this->assertSame(1, app(NewsroomDesk::class)->refusals('cover'));
        $this->assertTrue(AuditLog::query()->where('event', 'newsroom.cover_refused')->get()->contains(fn ($log) => $log->context['reason'] === 'cover_changed'));
    }

    public function test_simulated_a_photo_another_story_shows_with_other_text_is_not_retexted_under_it(): void
    {
        $first = $this->publishedStory();
        $a = $this->checkedProposal($first, ['caption' => self::CAPTION]);
        $this->api('POST', '/stories/'.$first->id.'/cover', ['proposal_id' => $a['id']], $this->publishSecret)->assertOk();
        $second = $this->publishedStory('b', 'Nigerian banks adjust lending rates after central bank decision');

        // The photo may serve both stories, with the words the first one shows: these are what the second check reads.
        $b = $this->propose($second, ['alt' => 'Another description of the same building'])->assertCreated()->assertJsonPath('media_created', false)->json('proposal');
        $this->assertSame([self::ALT, self::CAPTION], [$b['media']['alt'], $b['media']['caption']]);
        $this->assertSame($a['media']['id'], $b['media']['id']);
    }

    /** The cover gates on their own: a caption that copies a run of words from a source excerpt is refused (G5). */
    public function test_cover_gates_refuse_copied_caption_text_and_a_photo_from_elsewhere(): void
    {
        $media = Media::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'original_name' => 'x.jpg', 'mime' => 'image/jpeg', 'size' => 10, 'width' => 800, 'height' => 500,
            'sha256' => str_repeat('a', 64), 'alt' => 'A government building', 'caption' => 'Officials gathered outside the old federal secretariat building in the capital city on a quiet morning',
            'credit' => 'Photo: Jane Example, CC BY 4.0, via Wikimedia Commons', 'license' => 'CC BY 4.0', 'uploaded_by' => $this->desk->id,
            'status' => Media::APPROVED, 'scan_status' => 'clean',
        ]);
        $gates = app(EditorialGates::class);
        $package = ['section' => 'business', 'kind' => 'news', 'headline' => 'x', 'summary' => 'x', 'body' => 'x', 'sources' => [
            ['id' => 'S1', 'excerpt' => 'Officials gathered outside the old federal secretariat building in the capital city on a quiet morning, witnesses said.'],
        ]];
        $report = $gates->coverReport($gates->withCover($package + ['image_media_id' => $media->id]));
        $this->assertFalse($report['passed']);
        $this->assertStringContainsString('consecutive words copied from a source', $report['gates']['G5']['reasons'][0]);

        $media->forceFill(['caption' => 'The federal secretariat in Abuja. File photo, 2019.', 'uploaded_by' => $this->staff(Role::Editor)->id])->save();
        $report = $gates->coverReport($gates->withCover($package + ['image_media_id' => $media->id]));
        $this->assertSame(['the image is not one this desk submitted through POST /media'], $report['gates']['G5']['reasons']);

        $media->forceFill(['uploaded_by' => $this->desk->id])->save();
        $this->assertTrue($gates->coverReport($gates->withCover($package + ['image_media_id' => $media->id]))['passed']);
    }

    /** POST /stories/{id}/cover-proposals with the research token (or $secret). */
    private function propose(Article $article, array $data = [], ?string $secret = null): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', '/stories/'.$article->id.'/cover-proposals', $data + ['file_url' => self::FILE_PAGE, 'alt' => self::ALT], $secret ?? $this->researchSecret);
    }

    /**
     * A proposal that passed its independent check (research proposes, verify checks).
     *
     * @return array<string, mixed>
     */
    private function checkedProposal(Article $article, array $data = []): array
    {
        $proposal = $this->propose($article, $data)->assertCreated()->json('proposal');
        $this->api('POST', '/cover-proposals/'.$proposal['id'].'/verification', ['verdict' => 'pass', 'problems' => [], 'content_hash' => $proposal['content_hash']], $this->verifySecret)
            ->assertOk()->assertJsonPath('proposal.status', 'verified');

        return $proposal;
    }

    /** Publishes a story with no image through the API (submit, verify, publish) and returns it. */
    private function publishedStory(string $tag = '', ?string $headline = null): Article
    {
        $overrides = $tag === '' ? [] : ['sources' => $this->otherSources($tag), 'headline' => $headline,
            'body' => $headline.".\n\n".self::BODY];
        $id = $this->verifiedPackage($overrides);
        $this->travel(3)->minutes();

        return Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(640, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, $this->shade, 60));
        ob_start();
        imagejpeg($image, null, 80);

        return (string) ob_get_clean();
    }
}
