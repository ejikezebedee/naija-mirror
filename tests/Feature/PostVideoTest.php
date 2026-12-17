<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Media;
use App\Services\Newsroom\Fetch\SafeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * "Post a video" (Admin\VideoLinkController) and featured TikTok videos on the story page. Every platform answer is an
 * Http::fake and every DNS answer comes from a fake resolver given to SafeFetcher: no test touches the internet.
 */
class PostVideoTest extends TestCase
{
    use RefreshDatabase;

    private const YT = 'dQw4w9WgXcQ';

    private const TT = '7301234567890123456';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false]);
        // Single-editor mode (the site's setting): an editor who may approve publishes directly. ArticleWorkflow decides.
        config(['newsroom.independent_approval' => false]);
        $this->app->instance(SafeFetcher::class, new SafeFetcher(fn (string $host) => ['93.184.216.34']));
    }

    private function jpeg(int $w = 1280, int $h = 720): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 160));
        ob_start();
        imagejpeg($img, null, 85);

        return (string) ob_get_clean();
    }

    private function fakeYouTube(bool $works = true): void
    {
        Http::fake([
            // Closures: every request gets a fresh response (SafeFetcher reads and closes the body stream).
            'www.youtube.com/oembed*' => fn () => $works
                ? Http::response(['title' => 'Senate debates the budget', 'author_name' => 'Naija Mirror TV', 'thumbnail_url' => 'https://i.ytimg.com/vi/'.self::YT.'/hqdefault.jpg'], 200, ['Content-Type' => 'application/json'])
                : Http::response('down', 503, ['Content-Type' => 'text/plain']),
            'i.ytimg.com/vi/'.self::YT.'/maxresdefault.jpg' => fn () => $works ? Http::response($this->jpeg(), 200, ['Content-Type' => 'image/jpeg']) : Http::response('', 404),
            'i.ytimg.com/*' => Http::response('', 404),
        ]);
    }

    private function fakeTikTok(string $shortTarget = 'https://www.tiktok.com/@naijamirror/video/'.self::TT.'?_t=abc&_r=1'): void
    {
        Http::fake([
            'vm.tiktok.com/*' => Http::response('', 301, ['Location' => $shortTarget]),
            'www.tiktok.com/oembed*' => fn () => Http::response([
                'title' => 'Lagos market at dawn #lagos #naija #fyp', 'author_name' => 'Naija Mirror',
                'thumbnail_url' => 'https://p16-sign-va.tiktokcdn.com/obj/cover.jpeg?x-expires=1&x-signature=abc',
            ], 200, ['Content-Type' => 'application/json']),
            'p16-sign-va.tiktokcdn.com/*' => fn () => Http::response($this->jpeg(720, 1280), 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('unexpected', 500),
        ]);
    }

    public function test_only_people_who_may_write_stories_can_use_the_screen(): void
    {
        $this->get('/admin/post-video')->assertRedirect();
        $this->post('/admin/post-video', ['video_url' => 'https://youtu.be/'.self::YT])->assertRedirect();

        $analyst = $this->staff(Role::Analyst);
        $this->signIn($analyst)->get('/admin/post-video')->assertForbidden();
        $this->post('/admin/post-video', ['video_url' => 'https://youtu.be/'.self::YT, 'category_id' => $this->category()->id])->assertForbidden();
        $this->post('/admin/post-video/lookup', ['video_url' => 'https://youtu.be/'.self::YT])->assertForbidden();
        $this->assertDatabaseCount('articles', 0);

        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->get('/admin/post-video')->assertOk()->assertSee('Post a video')->assertSee('Publish now');
        $this->signIn($this->staff(Role::Author))->get('/admin/post-video')->assertOk()->assertSee('Send for review')->assertDontSee('Publish now');
        $this->signIn($editor)->get('/admin')->assertSee(route('admin.post-video'), false);
        // With independent approval on, nobody publishes a new story alone: the screen offers review instead.
        config(['newsroom.independent_approval' => true]);
        $this->signIn($editor)->get('/admin/post-video')->assertOk()->assertSee('Send for review')->assertDontSee('Publish now');
    }

    public function test_editor_publishes_a_youtube_video_from_its_link_alone(): void
    {
        $this->fakeYouTube();
        $editor = $this->staff(Role::Editor);
        $section = $this->category('nigeria');

        $this->signIn($editor)->post('/admin/post-video', [
            'video_url' => 'https://youtu.be/'.self::YT.'?si=share', 'title' => '', 'category_id' => $section->id, 'publish_action' => 'publish',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $article = Article::query()->sole();
        $this->assertSame('Senate debates the budget', $article->title);
        $this->assertSame('https://www.youtube.com/watch?v='.self::YT, $article->video_url);
        $this->assertSame('published', $article->status->value);
        $this->assertSame('news', $article->kind->value);
        $this->assertSame($section->id, $article->category_id);
        $this->assertSame('text', $article->body_format);
        $this->assertSame('Video: Naija Mirror TV', $article->body);
        $this->assertSame('Watch the video by Naija Mirror TV.', $article->excerpt);
        // Written through ArticleWorkflow: revision, audit trail and the recorded single-editor approval.
        $this->assertSame(1, $article->revision);
        $this->assertTrue(AuditLog::query()->where('event', 'article.created')->exists());
        $this->assertDatabaseHas('article_approvals', ['article_id' => $article->id]);

        // The thumbnail went through the image pipeline and is the story's approved lead photo.
        $photo = Media::query()->sole();
        $this->assertSame($photo->id, $article->lead_media_id);
        $this->assertSame(Media::APPROVED, $photo->status);
        $this->assertSame('Video: Naija Mirror TV', $photo->credit);
        $this->assertSame('https://www.youtube.com/watch?v='.self::YT, $photo->source_url);

        // Only the oEmbed endpoint and i.ytimg.com were asked, with the canonical address.
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.youtube.com/oembed?')
            && $r['url'] === 'https://www.youtube.com/watch?v='.self::YT && $r['format'] === 'json');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://i.ytimg.com/vi/'.self::YT.'/maxresdefault.jpg');
        foreach (Http::recorded() as [$request]) {
            $this->assertContains(parse_url($request->url(), PHP_URL_HOST), ['www.youtube.com', 'i.ytimg.com']);
        }

        $page = $this->get($article->url())->assertOk()->getContent();
        $this->assertStringContainsString('data-youtube="'.self::YT.'"', $page);
        $this->assertStringContainsString('Video: Naija Mirror TV', $page);
    }

    public function test_tiktok_short_link_is_opened_safely_and_the_headline_and_text_are_kept(): void
    {
        $this->fakeTikTok();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post('/admin/post-video', [
            'video_url' => 'https://vm.tiktok.com/ZMabc123/', 'title' => '', 'text' => "Traders open early.\n\nPrices are up.",
            'category_id' => $this->category()->id, 'publish_action' => 'draft',
        ])->assertSessionHasNoErrors();

        $article = Article::query()->sole();
        $this->assertSame('https://www.tiktok.com/@naijamirror/video/'.self::TT, $article->video_url);
        $this->assertSame('Lagos market at dawn', $article->title);
        $this->assertSame('draft', $article->status->value);
        $this->assertSame("Traders open early.\n\nPrices are up.\n\nVideo: Naija Mirror", $article->body);
        $this->assertSame('Traders open early. Prices are up.', $article->excerpt);
        $this->assertTrue($article->featuredVideo()?->isTikTok());
        $this->assertNotNull($article->lead_media_id);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://www.tiktok.com/oembed?') && $r['url'] === 'https://www.tiktok.com/@naijamirror/video/'.self::TT);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'player/v1'));
    }

    public function test_short_link_that_leaves_tiktok_is_refused_without_following_it(): void
    {
        $this->fakeTikTok('https://evil.example/@a/video/'.self::TT);
        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', [
            'video_url' => 'https://vm.tiktok.com/ZMabc123/', 'title' => 'T', 'category_id' => $this->category()->id, 'publish_action' => 'draft',
        ])->assertSessionHasErrors('video_url');

        $this->assertDatabaseCount('articles', 0);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_links_that_are_not_youtube_or_tiktok_videos_are_refused(): void
    {
        Http::fake();
        $editor = $this->staff(Role::Editor);
        $section = $this->category()->id;
        foreach (['', 'https://vimeo.com/123456', 'https://www.tiktok.com.evil.com/@a/video/'.self::TT, 'https://www.tiktok.com/@a/video/notdigits1234', 'https://youtube.com.evil.example/watch?v='.self::YT] as $url) {
            $this->signIn($editor)->post('/admin/post-video', ['video_url' => $url, 'title' => 'T', 'category_id' => $section, 'publish_action' => 'draft'])
                ->assertSessionHasErrors('video_url');
        }
        $this->post('/admin/post-video', ['video_url' => 'https://youtu.be/'.self::YT, 'title' => 'T', 'publish_action' => 'draft'])->assertSessionHasErrors('category_id');
        $this->assertDatabaseCount('articles', 0);
        Http::assertNothingSent();
    }

    public function test_when_the_platform_does_not_answer_the_headline_is_typed_and_there_is_no_photo(): void
    {
        $this->fakeYouTube(false);
        $editor = $this->staff(Role::Editor);
        $form = ['video_url' => 'https://www.youtube.com/watch?v='.self::YT, 'category_id' => $this->category()->id, 'publish_action' => 'publish'];

        $this->signIn($editor)->post('/admin/post-video', $form + ['title' => ''])->assertSessionHasErrors('title');
        $this->assertDatabaseCount('articles', 0);

        $this->post('/admin/post-video', $form + ['title' => 'Our own headline'])->assertSessionHasNoErrors();
        $article = Article::query()->sole();
        $this->assertSame('Our own headline', $article->title);
        $this->assertSame('Video: YouTube', $article->body);
        $this->assertNull($article->lead_media_id);
        $this->assertDatabaseCount('media', 0);
    }

    public function test_an_author_sends_the_video_for_review_and_cannot_publish_it(): void
    {
        $this->fakeYouTube();
        $author = $this->staff(Role::Author);
        $form = ['video_url' => 'https://youtu.be/'.self::YT, 'title' => 'Budget video', 'category_id' => $this->category()->id];

        $this->signIn($author)->post('/admin/post-video', $form + ['publish_action' => 'publish'])->assertSessionHasErrors('status');
        $this->assertDatabaseCount('articles', 0);

        $this->post('/admin/post-video', $form + ['publish_action' => 'review'])->assertSessionHasNoErrors();
        $article = Article::query()->sole();
        $this->assertSame('review', $article->status->value);
        // An author's photo waits for an editor in the media library, like an uploaded cover.
        $this->assertSame(Media::STAGING, Media::query()->sole()->status);
    }

    public function test_lookup_fills_in_the_headline(): void
    {
        $this->fakeYouTube();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->postJson('/admin/post-video/lookup', ['video_url' => 'https://youtube.com/shorts/'.self::YT])
            ->assertOk()->assertJson(['ok' => true, 'platform' => 'YouTube', 'title' => 'Senate debates the budget', 'author' => 'Naija Mirror TV', 'url' => 'https://www.youtube.com/watch?v='.self::YT]);
        $this->postJson('/admin/post-video/lookup', ['video_url' => 'https://vimeo.com/1'])->assertStatus(422)->assertJson(['ok' => false]);

        // Without JavaScript: the "Fill in from the link" button shows the form again with the headline filled in.
        $this->post('/admin/post-video', ['video_url' => 'https://youtu.be/'.self::YT, 'title' => '', 'category_id' => $this->category()->id, 'publish_action' => 'lookup'])
            ->assertRedirect(route('admin.post-video'))->assertSessionHasInput('title', 'Senate debates the budget');
        $this->assertDatabaseCount('articles', 0);
        $this->assertDatabaseCount('media', 0);
    }

    public function test_article_editor_accepts_a_tiktok_link(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor);
        $form = fn (array $o) => array_merge([
            'category_id' => $a->category_id, 'title' => $a->title, 'excerpt' => $a->excerpt, 'body' => $a->body, 'body_format' => 'text',
            'kind' => 'news', 'status' => 'draft', 'indexable' => 1, 'version' => $a->fresh()->revision,
        ], $o);

        $this->signIn($editor)->put('/admin/articles/'.$a->id, $form(['video_url' => 'https://m.tiktok.com/@naijamirror/video/'.self::TT.'?lang=en']))->assertSessionHasNoErrors();
        $this->assertSame('https://www.tiktok.com/@naijamirror/video/'.self::TT, $a->fresh()->video_url);
        $this->put('/admin/articles/'.$a->id, $form(['video_url' => 'https://www.tiktok.com.evil.com/@a/video/'.self::TT]))->assertSessionHasErrors('video_url');
    }

    public function test_story_page_shows_a_click_to_load_tiktok_player_without_contacting_tiktok(): void
    {
        Http::fake();
        $a = $this->published($this->staff(), null, ['video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'title' => 'Market <b>video</b>']);
        $response = $this->get($a->url())->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-tiktok="'.self::TT.'"', $html);
        $this->assertStringContainsString('href="https://www.tiktok.com/@naijamirror/video/'.self::TT.'"', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('tiktokcdn', $html);
        $this->assertStringNotContainsString('player/v1', $html);
        $this->assertDoesNotMatchRegularExpression('#<(script|img|link)[^>]+(tiktok|youtube|ytimg)#i', $html);
        $this->assertStringNotContainsString('<b>video</b>', $html);
        // No lead photo, so no VideoObject (a thumbnail is required and none is real).
        $this->assertStringNotContainsString('VideoObject', $html);
        $this->assertStringContainsString('frame-src https://www.youtube-nocookie.com https://www.tiktok.com', (string) $response->headers->get('Content-Security-Policy'));
        Http::assertNothingSent();
    }

    public function test_video_object_only_with_a_real_thumbnail_and_upload_date(): void
    {
        $user = $this->staff();
        $photo = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'still.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 720, 'height' => 1280, 'sha256' => str_repeat('c', 64), 'alt' => 'Market', 'credit' => 'Video: Naija Mirror', 'license' => 'Thumbnail',
            'scan_status' => 'clean', 'uploaded_by' => $user->id,
            'variants' => [['format' => 'jpeg', 'width' => 720, 'height' => 1280, 'path' => 'media/v/720.jpg']],
        ]);
        $tiktok = $this->published($user, null, ['video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'lead_media_id' => $photo->id, 'title' => 'Market at dawn']);
        $html = $this->get($tiktok->url())->assertOk()->getContent();

        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $nodes = collect($m[1])->flatMap(fn ($json) => json_decode($json, true)['@graph'] ?? [])->keyBy('@type');
        $video = $nodes->get('VideoObject');
        $this->assertNotNull($video, 'VideoObject expected');
        $this->assertSame('Market at dawn', $video['name']);
        $this->assertSame((new \DateTimeImmutable('@'.(((int) self::TT) >> 32)))->format(DATE_ATOM), $video['uploadDate']);
        $this->assertSame('https://www.tiktok.com/player/v1/'.self::TT, $video['embedUrl']);
        $this->assertStringContainsString('/media/v/720.jpg', $video['thumbnailUrl'][0]);
        $this->assertSame($tiktok->url().'#video', $nodes->first(fn ($n) => isset($n['video']))['video']['@id'] ?? null);

        // YouTube gives no upload date: no VideoObject rather than an invented one.
        $youtube = $this->published($user, null, ['video_url' => 'https://www.youtube.com/watch?v='.self::YT, 'lead_media_id' => $photo->id, 'slug' => 'yt-video']);
        $this->assertStringNotContainsString('VideoObject', $this->get($youtube->url())->assertOk()->getContent());
    }
}
