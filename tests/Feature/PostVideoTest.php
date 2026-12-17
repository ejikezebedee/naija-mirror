<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Media;
use App\Services\Media\VideoLinks;
use App\Services\Newsroom\Fetch\SafeFetcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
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
        $page = $this->signIn($editor)->get('/admin/post-video')->assertOk()->assertSee('Post a video')->assertSee('Publish now')->getContent();
        // A text field (the browser would refuse a link without https:// or with share text) and a live region that is
        // always in the page, so screen readers announce the lookup message.
        $this->assertMatchesRegularExpression('#<input type="text" inputmode="url" name="video_url"#', $page);
        $this->assertMatchesRegularExpression('#<div role="status" aria-live="polite" data-video-link-status></div>#', $page);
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
        // Only a video and a credit line: kept out of search engines until someone adds words, and the person is told.
        $this->assertFalse($article->indexable);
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
        $this->assertTrue($article->indexable);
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
        // Refused before anything was copied: no picture left behind in the library, nothing downloaded.
        $this->assertDatabaseCount('media', 0);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'i.ytimg.com'));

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
            'scan_status' => 'clean', 'uploaded_by' => $user->id, 'source_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT,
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
        $this->assertArrayNotHasKey('url', $video);
        $this->assertSame($tiktok->url().'#video', $nodes->first(fn ($n) => isset($n['video']))['video']['@id'] ?? null);

        // Any other photo (here: a different picture as the cover of a TikTok story) is not the video's thumbnail.
        $other = $photo->replicate(['uuid', 'sha256']);
        $other->fill(['uuid' => (string) Str::uuid(), 'sha256' => str_repeat('d', 64), 'source_url' => null])->save();
        $plain = $this->published($user, null, ['video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'lead_media_id' => $other->id, 'slug' => 'tt-other-photo']);
        $this->assertStringNotContainsString('VideoObject', $this->get($plain->url())->assertOk()->getContent());

        // YouTube gives no upload date: no VideoObject rather than an invented one.
        $youtube = $this->published($user, null, ['video_url' => 'https://www.youtube.com/watch?v='.self::YT, 'lead_media_id' => $photo->id, 'slug' => 'yt-video']);
        $this->assertStringNotContainsString('VideoObject', $this->get($youtube->url())->assertOk()->getContent());
    }

    public function test_a_refused_save_copies_no_picture_into_the_library(): void
    {
        // With independent approval on, a new story cannot be published alone: the workflow refuses it, and it does so
        // before the video's picture is downloaded or stored.
        config(['newsroom.independent_approval' => true]);
        $this->fakeYouTube();
        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', [
            'video_url' => 'https://youtu.be/'.self::YT, 'title' => 'Budget', 'category_id' => $this->category()->id, 'publish_action' => 'publish',
        ])->assertSessionHasErrors('status');

        $this->assertDatabaseCount('articles', 0);
        $this->assertDatabaseCount('media', 0);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'i.ytimg.com'));
    }

    public function test_pressing_the_button_twice_posts_the_video_once(): void
    {
        $this->fakeYouTube();
        $editor = $this->staff(Role::Editor);
        $form = ['video_url' => 'https://youtu.be/'.self::YT, 'title' => '', 'category_id' => $this->category()->id, 'publish_action' => 'publish'];

        $this->signIn($editor)->post('/admin/post-video', $form)->assertSessionHasNoErrors();
        $first = Article::query()->sole();
        // The same video again a moment later (the same link in another form): the story already posted is opened.
        $this->post('/admin/post-video', ['video_url' => 'https://www.youtube.com/watch?v='.self::YT] + $form)
            ->assertRedirect(route('admin.edit', $first))->assertSessionHas('message', fn ($m) => str_contains($m, 'already posted'));
        $this->assertDatabaseCount('articles', 1);

        // Later on, or by someone else, the same video can be posted again (a follow-up story).
        $this->travel(11)->minutes();
        $this->post('/admin/post-video', $form + ['text' => 'A follow-up.'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('articles', 2);
        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', $form)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('articles', 3);
    }

    public function test_links_without_https_or_inside_share_text_are_accepted(): void
    {
        $this->fakeTikTok();
        $editor = $this->staff(Role::Editor);
        $section = $this->category()->id;

        // What TikTok's Share button copies: words, the short link without https://, hashtags.
        $this->signIn($editor)->post('/admin/post-video', [
            'video_url' => "Check out this video! vm.tiktok.com/ZMabc123/ #lagos", 'title' => '', 'category_id' => $section, 'publish_action' => 'draft',
        ])->assertSessionHasNoErrors();
        $this->assertSame('https://www.tiktok.com/@naijamirror/video/'.self::TT, Article::query()->sole()->video_url);

        // Share text with no video link in it is still refused, without any request.
        Http::fake();
        $this->post('/admin/post-video', ['video_url' => 'Look at https://evil.example/video and tiktok.com.evil.com/@a/video/'.self::TT, 'title' => 'T', 'category_id' => $section, 'publish_action' => 'draft'])
            ->assertSessionHasErrors('video_url');
        Http::assertNothingSent();
        $this->assertDatabaseCount('articles', 1);
    }

    public function test_long_youtube_links_are_accepted(): void
    {
        $this->fakeYouTube();
        $long = 'https://www.youtube.com/watch?v='.self::YT.'&list=PL'.str_repeat('x', 120).'&pp='.str_repeat('y', 150);
        $this->assertGreaterThan(255, strlen($long));
        $this->assertLessThanOrEqual(500, strlen($long));

        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', [
            'video_url' => $long, 'title' => 'Budget', 'category_id' => $this->category()->id, 'publish_action' => 'draft',
        ])->assertSessionHasNoErrors();
        $this->assertSame('https://www.youtube.com/watch?v='.self::YT, Article::query()->sole()->video_url);
    }

    public function test_a_picture_already_in_the_library_is_reused_only_when_the_editor_would_allow_it_as_a_cover(): void
    {
        $this->fakeYouTube();
        $sha = hash('sha256', $this->jpeg());
        $author = $this->staff(Role::Author);
        $colleague = $this->staff(Role::Author);
        $image = function (string $status, int $by, string $hash): Media {
            $uuid = (string) Str::uuid();
            $variant = 'media-staging/'.$uuid.'/1280.jpg';
            Storage::disk('local')->put($variant, 'still');

            return Media::create([
                'uuid' => $uuid, 'status' => $status, 'original_name' => 'still.jpg', 'mime' => 'image/jpeg', 'size' => 1,
                'width' => 1280, 'height' => 720, 'sha256' => $hash, 'alt' => 'Still', 'credit' => 'Video', 'license' => 'Thumbnail',
                'scan_status' => 'clean', 'uploaded_by' => $by,
                'variants' => $status === Media::REJECTED ? [] : [['format' => 'jpeg', 'width' => 1280, 'height' => 720, 'path' => $variant]],
            ]);
        };
        $form = ['video_url' => 'https://youtu.be/'.self::YT, 'title' => 'Budget', 'category_id' => $this->category()->id, 'publish_action' => 'review'];

        // An editor rejected this author's earlier copy: the story never gets the rejected image.
        $rejected = $image(Media::REJECTED, $author->id, $sha);
        $this->signIn($author)->post('/admin/post-video', $form)->assertSessionHasNoErrors();
        $story = Article::query()->latest('id')->first();
        $this->assertNotSame($rejected->id, $story->lead_media_id);
        $this->assertSame(Media::STAGING, $story->leadMedia?->status);
        $story->delete();
        Media::query()->whereKeyNot($rejected->id)->delete();

        // A colleague's staged copy: an author may not use it, so the story has no photo.
        $staged = $image(Media::STAGING, $colleague->id, $sha);
        $this->signIn($author)->post('/admin/post-video', $form)->assertSessionHasNoErrors();
        $this->assertNull(Article::query()->latest('id')->first()->lead_media_id);
        Article::query()->delete();

        // An editor who may approve media may use (and so approves) it, as in the editor.
        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', ['publish_action' => 'publish'] + $form)->assertSessionHasNoErrors();
        $story = Article::query()->latest('id')->first();
        $this->assertSame($staged->id, $story->lead_media_id);
        $this->assertSame(Media::APPROVED, $staged->fresh()->status);
    }
    /** What TikTok's oEmbed endpoint answers since December 2026: no title, account name or thumbnail. */
    private const BARE_OEMBED = [
        'version' => '1.0', 'type' => 'video', 'width' => '340', 'height' => '700', 'html' => '<blockquote class="tiktok-embed"></blockquote>',
        'provider_url' => 'https://www.tiktok.com', 'provider_name' => 'TikTok', 'embed_product_id' => self::TT, 'embed_type' => 'video',
    ];

    private const CAPTION = "🚀 Lagos traders open before dawn. Prices are up 📈 for @mama_iyabo.\nGet the guide: https://shop.example/l/guide #lagos #naija #fyp";

    /** @return array<string, mixed> the video item TikTok puts in its page */
    private function tikTokItem(array $overrides = []): array
    {
        return array_replace([
            'id' => self::TT, 'createTime' => '1765000000', 'desc' => self::CAPTION,
            'author' => ['uniqueId' => 'naijamirror', 'nickname' => 'Naija Mirror'],
            'video' => [
                'cover' => 'https://p16-common-sign.tiktokcdn-eu.com/tos/cover.jpeg?x-expires=1&x-signature=abc',
                'originCover' => 'https://p19-common-sign.tiktokcdn-eu.com/tos/origin.jpeg?x-expires=1&x-signature=def',
            ],
        ], $overrides);
    }

    /** A TikTok video page with the rehydration block, as www.tiktok.com serves it. */
    private function tikTokPageHtml(mixed $item): string
    {
        $data = ['__DEFAULT_SCOPE__' => [
            'webapp.app-context' => ['language' => 'en'],
            'webapp.video-detail' => ['itemInfo' => ['itemStruct' => $item], 'statusCode' => 0, 'statusMsg' => ''],
        ]];

        return '<!DOCTYPE html><html><head><title>TikTok</title><script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">'
            .json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'</script></head><body><div id="app"></div></body></html>';
    }

    /**
     * TikTok as it answers today: a bare oEmbed answer, the video page from $page, pictures from its image hosts
     * ($cover answers for the full-size "cover" host, p16; by default a picture).
     */
    private function fakeBareTikTok(\Closure $page, ?\Closure $cover = null): void
    {
        // A fresh fake each time: stubs added to an existing fake come after the earlier ones, which would still answer.
        Http::swap(new HttpFactory($this->app->make('events')));
        Http::fake([
            'www.tiktok.com/oembed*' => fn () => Http::response(self::BARE_OEMBED, 200, ['Content-Type' => 'application/json']),
            'www.tiktok.com/@naijamirror/video/'.self::TT => $page,
            'p19-common-sign.tiktokcdn-eu.com/*' => fn () => Http::response($this->jpeg(720, 1280), 200, ['Content-Type' => 'image/jpeg']),
            'p16-common-sign.tiktokcdn-eu.com/*' => $cover ?? fn () => Http::response($this->jpeg(720, 1280), 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('unexpected', 500),
        ]);
    }

    private function html(string $body): \Closure
    {
        return fn () => Http::response($body, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function test_tiktok_without_oembed_title_reads_the_headline_caption_account_and_picture_from_the_video_page(): void
    {
        $this->fakeBareTikTok($this->html($this->tikTokPageHtml($this->tikTokItem())));
        $editor = $this->staff(Role::Editor);
        $link = 'https://www.tiktok.com/@naijamirror/video/'.self::TT.'?is_from_webapp=1';

        $this->signIn($editor)->postJson('/admin/post-video/lookup', ['video_url' => $link])->assertOk()->assertExactJson([
            'ok' => true, 'platform' => 'TikTok', 'url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT,
            // The first sentence, without emoji, links, hashtags, @mentions or the full stop.
            'title' => 'Lagos traders open before dawn',
            'author' => 'Naija Mirror',
            // The caption as the owner wrote it, for the short text.
            'text' => self::CAPTION,
        ]);
        // Only the canonical page on www.tiktok.com was read, asking for HTML.
        Http::assertSent(fn (Request $r) => $r->url() === 'https://www.tiktok.com/@naijamirror/video/'.self::TT
            && str_contains($r->header('Accept')[0] ?? '', 'text/html'));

        // Without JavaScript: "Fill in from the link" fills in the headline and the short text.
        $section = $this->category()->id;
        $this->post('/admin/post-video', ['video_url' => $link, 'title' => '', 'text' => '', 'category_id' => $section, 'publish_action' => 'lookup'])
            ->assertRedirect(route('admin.post-video'))
            ->assertSessionHasInput('title', 'Lagos traders open before dawn')->assertSessionHasInput('text', self::CAPTION);
        // Words the person typed are kept.
        $this->post('/admin/post-video', ['video_url' => $link, 'title' => 'Mine', 'text' => 'My words', 'category_id' => $section, 'publish_action' => 'lookup'])
            ->assertSessionHasInput('title', 'Mine')->assertSessionHasInput('text', 'My words');

        // Saved with an empty headline: the page's headline, account name and picture (the full-size cover) are used.
        $this->post('/admin/post-video', ['video_url' => $link, 'title' => '', 'category_id' => $section, 'publish_action' => 'publish'])
            ->assertSessionHasNoErrors();
        $article = Article::query()->sole();
        $this->assertSame('Lagos traders open before dawn', $article->title);
        $this->assertSame('Video: Naija Mirror', $article->body);
        $this->assertNotNull($article->lead_media_id);
        $this->assertSame(Media::APPROVED, $article->leadMedia?->status);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://p16-common-sign.tiktokcdn-eu.com/tos/cover.jpeg'));
        // The smaller picture is not fetched when the full-size one works.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'origin.jpeg'));
        foreach (Http::recorded() as [$request]) {
            $this->assertContains(parse_url($request->url(), PHP_URL_HOST), ['www.tiktok.com', 'p16-common-sign.tiktokcdn-eu.com']);
        }
    }

    public function test_tiktok_cover_that_cannot_be_fetched_falls_back_to_the_other_picture(): void
    {
        // The full-size cover's signed address has expired (403): the smaller "originCover" is used instead.
        $this->fakeBareTikTok($this->html($this->tikTokPageHtml($this->tikTokItem())), fn () => Http::response('expired', 403, ['Content-Type' => 'text/plain']));

        $this->signIn($this->staff(Role::Editor))->post('/admin/post-video', [
            'video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'title' => '', 'category_id' => $this->category()->id, 'publish_action' => 'publish',
        ])->assertSessionHasNoErrors();
        $article = Article::query()->sole();
        $this->assertNotNull($article->lead_media_id);
        $this->assertSame(Media::APPROVED, $article->leadMedia?->status);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://p16-common-sign.tiktokcdn-eu.com/tos/cover.jpeg'));
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://p19-common-sign.tiktokcdn-eu.com/tos/origin.jpeg'));
    }

    public function test_tiktok_link_without_the_account_name_gives_empty_values_and_reads_no_page(): void
    {
        $this->fakeBareTikTok($this->html($this->tikTokPageHtml($this->tikTokItem())));
        $editor = $this->staff(Role::Editor);
        $embed = 'https://www.tiktok.com/embed/v2/'.self::TT;

        foreach ([$embed, 'https://www.tiktok.com/embed/'.self::TT, 'https://www.tiktok.com/player/v1/'.self::TT] as $link) {
            $this->signIn($editor)->postJson('/admin/post-video/lookup', ['video_url' => $link])->assertOk()->assertExactJson([
                'ok' => true, 'platform' => 'TikTok', 'url' => $embed, 'title' => '', 'author' => '', 'text' => '',
            ]);
        }
        // The headline is typed; the story has no picture. Only the oEmbed endpoint was asked, never a page or picture.
        $this->post('/admin/post-video', ['video_url' => $embed, 'title' => 'Our headline', 'category_id' => $this->category()->id, 'publish_action' => 'publish'])
            ->assertSessionHasNoErrors();
        $this->assertNull(Article::query()->sole()->lead_media_id);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith('https://www.tiktok.com/oembed?', $request->url());
        }
        // The form says so.
        $this->get('/admin/post-video')->assertOk()->assertSee('A TikTok link without the account name', false);
    }

    public function test_tiktok_page_about_another_video_is_ignored(): void
    {
        $this->fakeBareTikTok($this->html($this->tikTokPageHtml($this->tikTokItem(['id' => '7309999999999999999']))));
        $editor = $this->staff(Role::Editor);
        $form = ['video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'category_id' => $this->category()->id, 'publish_action' => 'publish'];

        $this->signIn($editor)->postJson('/admin/post-video/lookup', ['video_url' => $form['video_url']])
            ->assertOk()->assertExactJson(['ok' => true, 'platform' => 'TikTok', 'url' => $form['video_url'], 'title' => '', 'author' => '', 'text' => '']);
        $this->post('/admin/post-video', $form + ['title' => ''])->assertSessionHasErrors('title');
        $this->assertDatabaseCount('articles', 0);

        $this->post('/admin/post-video', $form + ['title' => 'Our headline'])->assertSessionHasNoErrors();
        $this->assertNull(Article::query()->sole()->lead_media_id);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'tiktokcdn'));
    }

    public function test_tiktok_page_picture_on_another_host_is_not_used(): void
    {
        $this->fakeBareTikTok($this->html($this->tikTokPageHtml($this->tikTokItem(['video' => [
            'originCover' => 'https://evil.example/cover.jpeg',
            'cover' => 'https://p16.tiktokcdn.com.evil.example/cover.jpeg',
        ]]))));
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post('/admin/post-video', [
            'video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT, 'title' => '', 'category_id' => $this->category()->id, 'publish_action' => 'publish',
        ])->assertSessionHasNoErrors();
        $article = Article::query()->sole();
        // The words are still used; the picture is not.
        $this->assertSame('Lagos traders open before dawn', $article->title);
        $this->assertNull($article->lead_media_id);
        $this->assertDatabaseCount('media', 0);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.example'));
    }

    public function test_unusable_tiktok_pages_give_empty_values_without_an_error(): void
    {
        $deep = str_repeat('[', 300).str_repeat(']', 300);
        $pages = [
            'broken JSON' => $this->html('<html><script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">{"__DEFAULT_SCOPE__": {</script></html>'),
            'no data block' => $this->html('<html><body>Please wait…</body></html>'),
            'block never closed' => $this->html('<script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">{"a":1}'),
            'nested too deep' => $this->html('<script id="__UNIVERSAL_DATA_FOR_REHYDRATION__" type="application/json">{"__DEFAULT_SCOPE__":'.$deep.'}</script>'),
            'item not an object' => $this->html($this->tikTokPageHtml('a string')),
            'wrong field types' => $this->html($this->tikTokPageHtml(['id' => self::TT, 'desc' => ['x'], 'author' => 'Naija Mirror', 'video' => ['cover' => 42], 'createTime' => 'soon'])),
            'too large' => $this->html(str_repeat('a', VideoLinks::PAGE_BYTES + 1)),
            'not HTML' => fn () => Http::response(json_encode(['id' => self::TT]), 200, ['Content-Type' => 'application/json']),
            'error page' => fn () => Http::response('blocked', 403, ['Content-Type' => 'text/html']),
            'empty caption' => $this->html($this->tikTokPageHtml($this->tikTokItem(['desc' => '']))),
        ];
        $editor = $this->staff(Role::Editor);

        foreach ($pages as $case => $page) {
            $this->fakeBareTikTok($page);
            $this->signIn($editor)->postJson('/admin/post-video/lookup', ['video_url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT])
                ->assertOk()->assertExactJson([
                    'ok' => true, 'platform' => 'TikTok', 'url' => 'https://www.tiktok.com/@naijamirror/video/'.self::TT,
                    'title' => '', 'author' => $case === 'empty caption' ? 'Naija Mirror' : '', 'text' => '',
                ]);
        }

        // A caption that is not valid UTF-8 gives no headline and no text.
        $this->assertSame('', VideoLinks::headline("Lagos \xC3\x28 market"));
        $this->assertSame('', VideoLinks::caption("Lagos \xC3\x28 market"));
    }

    public function test_headline_rules_for_captions(): void
    {
        $this->assertSame('Lagos market at dawn', VideoLinks::headline('Lagos market at dawn #lagos #naija #fyp'));
        $this->assertSame('', VideoLinks::headline('🔥🔥 #fyp @someone https://x.example/a'));
        // A short first sentence ("Wow!", "Mr.") is not a headline on its own.
        $this->assertSame('Wow! Look at this market in Lagos today', VideoLinks::headline('Wow! Look at this market in Lagos today. More soon.'));
        $this->assertSame('Mr. Obi speaks in Onitsha', VideoLinks::headline('Mr. Obi speaks in Onitsha. Watch.'));
        $this->assertSame('Is this the best suya in Abuja?', VideoLinks::headline("\n\n#food\nIs this the best suya in Abuja? 🤤\nTell me below"));
        // Links without https:// and @mentions go; e-mail addresses and accented letters stay whole.
        $this->assertSame('Ça va, see now', VideoLinks::headline('Ça va @ada.obi, see shop.example/l/x now'));
        // Cut on a word boundary to the headline limit.
        $long = VideoLinks::headline(str_repeat('market ', 60));
        $this->assertLessThanOrEqual(VideoLinks::HEADLINE_MAX, mb_strlen($long));
        $this->assertMatchesRegularExpression('/^(market )+market…$/', $long);
        // The short text keeps the owner's words, emoji, hashtags and links; control and direction-override characters go.
        $this->assertSame("Hi 🚀 #fyp https://x.example\n\nBye", VideoLinks::caption("  Hi 🚀 #fyp https://x.example\r\n\r\n\r\n\x07Bye\u{202E}  "));

        // Prices, ratings, fractions and episode numbers are words, not links; real addresses without https:// still go.
        $this->assertSame('Petrol now ₦1.2k/litre in Lagos', VideoLinks::headline('Petrol now ₦1.2k/litre in Lagos #fuel'));
        $this->assertSame('Rating 4.5/5 for this jollof spot', VideoLinks::headline('Rating 4.5/5 for this jollof spot'));
        $this->assertSame('Price: $4.99/month for Netflix Naija', VideoLinks::headline('Price: $4.99/month for Netflix Naija'));
        $this->assertSame('Watch Ep.1/2 of our Abuja series', VideoLinks::headline('Watch Ep.1/2 of our Abuja series'));
        $this->assertSame('Order at now', VideoLinks::headline('Order at shop.co.uk/naija-mirror now'));
        // ©, ® and ™ are signs, not emoji; a keycap emoji goes whole (no bare "1" is left).
        $this->assertSame('Hello ™ brand © 2026', VideoLinks::headline('Hello ™ brand © 2026'));
        $this->assertSame('Top pick in Lagos', VideoLinks::headline('Top 1️⃣ pick in Lagos'));
        // The cut never parts a letter from its accent (o + combining dot below): the letter goes whole.
        $marked = VideoLinks::headline(str_repeat('a', 198)."o\u{0323}bc");
        $this->assertSame(str_repeat('a', 198).'…', $marked);
        $this->assertLessThanOrEqual(VideoLinks::HEADLINE_MAX, mb_strlen($marked));
    }

    public function test_long_or_hostile_captions_are_handled_quickly(): void
    {
        // A page may hold up to PAGE_BYTES of caption. Runs of "a-" with a dotted word at the end once took seconds per
        // 100,000 characters in the link pattern; the caption is now cut first and the pattern does not backtrack.
        $hostile = str_repeat('a-', 750_000).' x.yz/'.str_repeat('. a', 100_000);
        $started = microtime(true);
        $this->assertNotSame('', VideoLinks::headline($hostile));
        $this->assertLessThanOrEqual(VideoLinks::TEXT_MAX, mb_strlen(VideoLinks::caption($hostile)));
        // The link pattern on its own also stays fast on the whole text (no backtracking limit error: null).
        $this->assertNotNull(preg_replace(VideoLinks::BARE_LINK, ' ', $hostile));
        $this->assertNotNull(preg_replace(VideoLinks::BARE_LINK, ' ', str_repeat('ab.', 500_000).'/'));
        $this->assertLessThan(2.0, microtime(true) - $started);
        // A long caption still gives its first sentence.
        $this->assertSame('Lagos traders open before dawn', VideoLinks::headline('Lagos traders open before dawn. '.str_repeat('Prices are up 4.5/5 ', 20_000)));
    }

    public function test_a_link_is_not_accepted_as_the_headline(): void
    {
        $this->fakeTikTok();
        $editor = $this->staff(Role::Editor);
        $section = $this->category()->id;
        $link = 'https://www.tiktok.com/@naijamirror/video/'.self::TT;

        foreach ([$link, 'www.tiktok.com/@naijamirror/video/'.self::TT, 'tiktok.com/@naijamirror/video/'.self::TT, 'https://youtu.be/'.self::YT, 'vm.tiktok.com/ZMabc123/'] as $title) {
            $this->signIn($editor)->post('/admin/post-video', ['video_url' => $link, 'title' => $title, 'category_id' => $section, 'publish_action' => 'publish'])
                ->assertSessionHasErrors(['title' => 'Type a headline in words; the link goes in the Video link box']);
        }
        $this->assertDatabaseCount('articles', 0);

        // "Fill in from the link" replaces a pasted link with the video's title.
        $this->post('/admin/post-video', ['video_url' => $link, 'title' => $link, 'category_id' => $section, 'publish_action' => 'lookup'])
            ->assertSessionHasNoErrors()->assertSessionHasInput('title', 'Lagos market at dawn');

        // Headlines that merely contain a link or a dotted word are fine, and so is a one-word rating or price.
        $this->post('/admin/post-video', ['video_url' => $link, 'title' => 'Naija.com turns 3.5', 'category_id' => $section, 'publish_action' => 'draft'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Naija.com turns 3.5', Article::query()->sole()->title);
        foreach (['4.5/5', '₦1.2k/litre'] as $title) {
            $this->post('/admin/post-video', ['video_url' => 'https://youtu.be/'.self::YT, 'title' => $title, 'category_id' => $section, 'publish_action' => 'lookup'])
                ->assertSessionHasNoErrors()->assertSessionHasInput('title', $title);
        }
    }

    public function test_youtube_details_never_read_a_page(): void
    {
        $this->fakeYouTube();
        $this->signIn($this->staff(Role::Editor))->postJson('/admin/post-video/lookup', ['video_url' => 'https://youtu.be/'.self::YT])
            ->assertOk()->assertExactJson([
                'ok' => true, 'platform' => 'YouTube', 'url' => 'https://www.youtube.com/watch?v='.self::YT,
                'title' => 'Senate debates the budget', 'author' => 'Naija Mirror TV', 'text' => '',
            ]);
        Http::assertSentCount(1);

        // YouTube not answering: still only its oEmbed endpoint was asked.
        Http::swap(new HttpFactory($this->app->make('events')));
        $this->fakeYouTube(false);
        $this->postJson('/admin/post-video/lookup', ['video_url' => 'https://youtu.be/'.self::YT])
            ->assertOk()->assertJson(['title' => '', 'author' => '', 'text' => '']);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringStartsWith('https://www.youtube.com/oembed?', $request->url());
        }
    }
}
