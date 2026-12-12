<?php

namespace Tests\Feature\Newsroom;

use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleRevision;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Media;
use App\Models\Setting;
use App\Services\Editorial\ArticleWorkflow;
use App\Services\Media\MalwareScanner;
use App\Services\Newsroom\EditorialGates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /stories/{id}/cover and GET /stories/uncovered: a free-licence cover for a live AI story that went out without
 * one (owner, 2026-12-12: "a lot of already published news has no cover image").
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

    public function test_simulated_a_cover_is_added_to_a_live_ai_story_as_a_new_revision_that_keeps_its_publication_time(): void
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

        $key = 'cover-'.$article->id;
        $data = ['file_url' => self::FILE_PAGE, 'alt' => self::ALT, 'caption' => self::CAPTION, 'revision' => $article->revision];
        $response = $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret, $key)
            ->assertCreated()->assertJsonPath('media_created', true)->assertJsonPath('article.status', 'published');

        $fresh = $article->fresh();
        $media = Media::query()->findOrFail($response->json('media.id'));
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
        $this->assertSame((string) $media->id, (string) $log->context['media']);
        $this->assertTrue(AuditLog::query()->where('event', 'article.newsroom_cover_added')->exists());
        $this->get('/news/'.$fresh->slug)->assertOk()->assertSee(self::CAPTION)->assertSee('Photo: Jane Example', false);
        $this->assertSame([], $this->api('GET', '/stories/uncovered', [], $this->publishSecret)->json('stories'));

        // The same request again (same key) is replayed; with a new key the story already has a cover.
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret, $key)
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'has_cover');
        $this->assertSame($article->revision + 1, $fresh->fresh()->revision);
        $this->assertSame(1, Media::query()->count());
    }

    public function test_simulated_only_the_publish_token_may_add_a_cover_and_never_to_a_persons_story(): void
    {
        $article = $this->publishedStory();
        $data = ['file_url' => self::FILE_PAGE, 'alt' => self::ALT];
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->researchSecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->verifySecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');

        // A person's story (here an editor's, published without an image) is never touched.
        $editor = $this->staff(Role::Editor);
        $human = app(ArticleWorkflow::class)->create($editor, [
            'category_id' => Category::query()->where('slug', 'business')->value('id'), 'title' => 'A story written by a person on the desk',
            'excerpt' => 'A summary written by a person.', 'body' => str_repeat('Words written by a person. ', 40), 'body_format' => 'markdown',
            'kind' => 'news', 'status' => 'published', 'indexable' => true, 'comments_enabled' => true,
        ]);
        $this->api('POST', '/stories/'.$human->id.'/cover', $data, $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'forbidden');
        $this->assertNull($human->fresh()->lead_media_id);
        $this->api('POST', '/stories/999999/cover', $data, $this->publishSecret)->assertNotFound();

        // A story a person has edited since is no longer the desk's to change.
        $workflow = app(ArticleWorkflow::class);
        $input = $workflow->currentInput($article);
        $input['body'] = $input['body']."\n\nAn editor added this paragraph.";
        $workflow->update($editor, $article, $input, $article->revision);
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret)->assertForbidden()->assertJsonPath('error.code', 'staff_edited');
        $this->assertSame(0, Media::query()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'wikimedia.org'));
    }

    public function test_simulated_stories_with_an_image_that_are_not_live_or_changed_since_are_refused(): void
    {
        $article = $this->publishedStory();
        $data = ['file_url' => self::FILE_PAGE, 'alt' => self::ALT];

        // Read at another revision: refused before any network call.
        $this->api('POST', '/stories/'.$article->id.'/cover', $data + ['revision' => $article->revision - 1], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'conflict');

        // A branded illustration counts as an image: it is never replaced.
        Article::query()->whereKey($article->id)->update(['illustration' => 'city']);
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret)->assertStatus(409)->assertJsonPath('error.code', 'has_cover');
        Article::query()->whereKey($article->id)->update(['illustration' => null]);

        // Desk switched off: nothing happens.
        Setting::put('newsroom.ai_enabled', false);
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret)->assertStatus(423)->assertJsonPath('error.code', 'desk_off');
        Setting::put('newsroom.ai_enabled', true);

        // An unpublished (archived) story is not live.
        $this->api('POST', '/stories/'.$article->id.'/unpublish', ['reason' => 'Duplicate of an earlier story.'], $this->publishSecret)->assertOk();
        $this->api('POST', '/stories/'.$article->id.'/cover', $data, $this->publishSecret)->assertStatus(409)->assertJsonPath('error.code', 'not_published');
        $this->assertSame(0, Media::query()->count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'wikimedia.org'));
    }

    public function test_simulated_licence_scan_and_text_refusals_leave_the_story_unchanged_and_are_audited(): void
    {
        $article = $this->publishedStory();

        $this->licence = 'CC BY-NC 4.0';
        $this->api('POST', '/stories/'.$article->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT], $this->publishSecret)
            ->assertStatus(422)->assertJsonPath('error.code', 'licence');
        $this->licence = 'CC BY-SA 4.0';

        $this->api('POST', '/stories/'.$article->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT, 'caption' => 'Bank officials said 40 staff work here.'], $this->publishSecret)
            ->assertStatus(422)->assertJsonPath('error.code', 'text_refused');

        // The scanner did not come back clean: the photo waits in the library, the story keeps no cover.
        $this->scan = 'error';
        $this->api('POST', '/stories/'.$article->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'image_not_approved');
        $this->assertSame(Media::STAGING, Media::query()->sole()->status);

        $fresh = $article->fresh();
        $this->assertNull($fresh->lead_media_id);
        $this->assertSame($article->revision, $fresh->revision);
        $this->assertEqualsCanonicalizing(['licence', 'text_refused', 'image_not_approved'],
            AuditLog::query()->where('event', 'newsroom.cover_refused')->get()->map(fn ($log) => $log->context['reason'])->all());
    }

    public function test_simulated_a_photo_another_story_shows_with_other_text_is_not_retexted_under_it(): void
    {
        $first = $this->publishedStory();
        $this->api('POST', '/stories/'.$first->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT, 'caption' => self::CAPTION], $this->publishSecret)->assertCreated();
        $second = $this->publishedStory('b', 'Nigerian banks adjust lending rates after central bank decision');

        $this->api('POST', '/stories/'.$second->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => 'Another description of the same building'], $this->publishSecret)
            ->assertStatus(409)->assertJsonPath('error.code', 'image_in_use');
        // With the same text the photo may serve both stories (reuse, 200).
        $this->api('POST', '/stories/'.$second->id.'/cover', ['file_url' => self::FILE_PAGE, 'alt' => self::ALT, 'caption' => self::CAPTION], $this->publishSecret)
            ->assertOk()->assertJsonPath('media_created', false);
        $this->assertSame($first->fresh()->lead_media_id, $second->fresh()->lead_media_id);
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

    /** Publishes a story with no image through the API (submit, verify, publish) and returns it. */
    private function publishedStory(string $tag = '', ?string $headline = null): Article
    {
        $overrides = $tag === '' ? [] : ['sources' => $this->otherSources($tag), 'headline' => $headline];
        $id = $this->verifiedPackage($overrides);
        $this->travel(3)->minutes();

        return Article::query()->findOrFail($this->api('POST', '/packages/'.$id.'/publish', [], $this->publishSecret)->assertOk()->json('article.id'));
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(640, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 20, 120, 60));
        ob_start();
        imagejpeg($image, null, 80);

        return (string) ob_get_clean();
    }
}
