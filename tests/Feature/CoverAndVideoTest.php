<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Media;
use App\Services\Content\ContentRenderer;
use App\Support\YouTube;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CoverAndVideoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false]);
    }

    private function jpeg(int $w = 1400, int $h = 800): UploadedFile
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 120, 40, 40));
        ob_start();
        imagejpeg($img, null, 85);
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        file_put_contents($path, ob_get_clean());

        return new UploadedFile($path, 'cover.jpg', 'image/jpeg', null, true);
    }

    private function form(Article $a, array $overrides = []): array
    {
        return array_merge([
            'category_id' => $a->category_id, 'title' => $a->title, 'excerpt' => $a->excerpt, 'body' => $a->body,
            'body_format' => $a->body_format, 'kind' => $a->kind->value, 'status' => $a->status->value,
            'indexable' => 1, 'version' => $a->revision,
        ], $overrides);
    }

    public function test_youtube_url_parsing_accepts_only_genuine_youtube_links(): void
    {
        $id = 'dQw4w9WgXcQ';
        foreach ([
            "https://www.youtube.com/watch?v=$id", "https://youtube.com/watch?v=$id&t=42s", "http://m.youtube.com/watch?v=$id",
            "https://youtu.be/$id", "https://youtu.be/$id?si=abc", "https://www.youtube.com/shorts/$id", "https://www.youtube.com/embed/$id",
            "https://www.youtube-nocookie.com/embed/$id", "www.youtube.com/watch?v=$id", "https://www.youtube.com/live/$id",
        ] as $url) {
            $this->assertSame($id, YouTube::id($url), $url);
        }
        foreach ([
            'https://vimeo.com/123456', "https://youtube.com.evil.example/watch?v=$id", "https://evil.example/youtube.com/watch?v=$id",
            'https://www.youtube.com/watch?v=short', "javascript:alert('https://youtu.be/$id')", "https://www.youtube.com/watch?v=$id\"><script>", '',
            "ftp://youtu.be/$id",
        ] as $url) {
            $this->assertNull(YouTube::id($url), $url);
        }
        $this->assertSame("https://www.youtube.com/watch?v=$id", YouTube::canonical($id));
    }

    public function test_editor_uploads_a_cover_from_the_article_form_and_it_is_approved(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor);

        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, [
            'cover_file' => $this->jpeg(), 'cover_alt' => 'Market traders in Lagos', 'cover_credit' => 'Staff photo', 'cover_license' => 'Staff',
        ]))->assertSessionHasNoErrors();

        $media = Media::firstOrFail();
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertSame($media->id, $a->fresh()->lead_media_id);
        $this->assertNotEmpty(Storage::disk('public')->allFiles());
    }

    public function test_cover_upload_requires_alt_credit_and_licence(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor);
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, ['cover_file' => $this->jpeg()]))
            ->assertSessionHasErrors(['cover_alt', 'cover_credit', 'cover_license']);
        $this->assertDatabaseCount('media', 0);
    }

    public function test_authors_cover_waits_for_approval_and_blocks_publication(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author);

        $this->signIn($author)->put('/admin/articles/'.$a->id, $this->form($a, [
            'status' => 'review', 'cover_file' => $this->jpeg(), 'cover_alt' => 'A', 'cover_credit' => 'B', 'cover_license' => 'C',
        ]))->assertSessionHasNoErrors();
        $media = Media::firstOrFail();
        $this->assertSame(Media::STAGING, $media->status);
        $a = $a->fresh();
        $this->assertSame($media->id, $a->lead_media_id);

        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision]);
        $a = $a->fresh();
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published', 'lead_media_id' => $media->id]))
            ->assertSessionHasErrors('lead_media_id');

        $this->post('/admin/media/'.$media->id.'/approve')->assertSessionHasNoErrors();
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published', 'lead_media_id' => $media->id]))->assertSessionHasNoErrors();
        $this->get($a->fresh()->url())->assertOk()->assertSee('<picture>', false);
    }

    public function test_video_url_is_validated_and_normalised(): void
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->article($editor);
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, ['video_url' => 'https://vimeo.com/1']))->assertSessionHasErrors('video_url');
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['video_url' => 'https://youtu.be/dQw4w9WgXcQ?si=x']))->assertSessionHasNoErrors();
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $a->fresh()->video_url);
    }

    public function test_article_video_is_click_to_load_with_no_youtube_request_in_the_page(): void
    {
        $a = $this->published($this->staff(), null, ['video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'Budget <b>debate</b>']);
        $response = $this->get($a->url())->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('data-youtube="dQw4w9WgXcQ"', $html);
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=dQw4w9WgXcQ"', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('i.ytimg.com', $html);
        $this->assertStringNotContainsString('<b>debate</b>', $html);
        $this->assertStringContainsString('frame-src https://www.youtube-nocookie.com', $response->headers->get('Content-Security-Policy'));
    }

    public function test_youtube_link_on_its_own_line_in_the_body_becomes_a_video(): void
    {
        $html = app(ContentRenderer::class)->render(
            "Intro.\n\nhttps://youtu.be/dQw4w9WgXcQ\n\n[https://www.youtube.com/watch?v=aqz-KE-bpKQ](https://www.youtube.com/watch?v=aqz-KE-bpKQ)\n\nSee https://youtu.be/dQw4w9WgXcQ for more.\n\nhttps://vimeo.com/1"
        );
        $this->assertSame(2, substr_count($html, 'class="video-embed"'));
        $this->assertStringContainsString('data-youtube="aqz-KE-bpKQ"', $html);
        $this->assertStringContainsString('<p>See https://youtu.be/dQw4w9WgXcQ for more.</p>', $html);
        $this->assertStringContainsString('<p>https://vimeo.com/1</p>', $html);
        $this->assertStringNotContainsString('<iframe', $html);
    }

    public function test_changing_the_video_after_approval_needs_a_new_approval(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision]);
        $a = $a->fresh();
        $this->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published', 'video_url' => 'https://youtu.be/dQw4w9WgXcQ']))
            ->assertSessionHasErrors('status');
    }

    public function test_authors_cannot_attach_someone_elses_unapproved_image(): void
    {
        $other = $this->staff(Role::Author);
        $author = $this->staff(Role::Author);
        $staged = Media::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'status' => Media::STAGING, 'original_name' => 'x.jpg', 'mime' => 'image/jpeg',
            'size' => 1, 'width' => 800, 'height' => 600, 'sha256' => str_repeat('d', 64), 'scan_status' => 'pending',
            'uploaded_by' => $other->id, 'variants' => [],
        ]);
        $a = $this->article($author);
        $this->signIn($author)->put('/admin/articles/'.$a->id, $this->form($a, ['lead_media_id' => $staged->id]))->assertSessionHasErrors('lead_media_id');
        $this->assertNull($a->fresh()->lead_media_id);

        $editor = $this->staff(Role::Editor);
        $b = $this->article($editor);
        $this->signIn($editor)->put('/admin/articles/'.$b->id, $this->form($b, ['lead_media_id' => $staged->id]))->assertSessionHasNoErrors();
    }
}
