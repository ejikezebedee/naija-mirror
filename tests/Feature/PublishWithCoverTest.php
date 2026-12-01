<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Production incident 2026-11-30: the owner could not publish. Their cover image (media #1) was already in the
 * library, staged with complete details, but the editor's cover list only offered approved images, so they attached
 * the same file again and got "This image is already in the library (media #1)". Nothing was saved.
 * These tests replay that sequence through the real forms.
 */
class PublishWithCoverTest extends TestCase
{
    use RefreshDatabase;

    private string $imageBytes;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false]);

        $img = imagecreatetruecolor(900, 1100);
        imagefill($img, 0, 0, imagecolorallocate($img, 120, 90, 30));
        ob_start();
        imagepng($img);
        $this->imageBytes = (string) ob_get_clean();
    }

    /** A fresh upload of the same file each time, as a browser sends it. */
    private function samePng(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'nm').'.png';
        file_put_contents($path, $this->imageBytes);

        return new UploadedFile($path, 'Elegant Studio Portrait with Gold Accents.png', 'image/png', null, true);
    }

    /** Media #1 as it is in production: uploaded and described before single-editor mode, so still staged. */
    private function stagedLibraryImage(User $owner): Media
    {
        config(['newsroom.independent_approval' => true]);
        $this->signIn($owner)->post('/admin/media', ['file' => $this->samePng()])->assertSessionHasNoErrors();
        $media = Media::query()->firstOrFail();
        $this->signIn($owner)->put("/admin/media/{$media->id}", ['alt' => 'Studio portrait', 'credit' => 'Own photo', 'license' => 'All rights reserved'])
            ->assertSessionHasNoErrors();
        $this->assertSame(Media::STAGING, $media->fresh()->status);
        config(['newsroom.independent_approval' => false]);

        return $media->fresh();
    }

    private function articleForm(array $extra = []): array
    {
        return $extra + [
            'title' => 'Senate passes the 2027 budget', 'excerpt' => 'The upper chamber approved the bill on Monday.',
            'body' => "The Senate passed the budget.\n\n## What changes\n\nMore money for roads.", 'body_format' => 'markdown',
            'sources' => '', 'category_id' => $this->category()->id, 'kind' => 'news', 'sponsor' => '', 'status' => 'published',
            'publish_at' => '', 'embargo_until' => '', 'illustration' => '', 'tags' => 'Budget, Senate', 'featured' => '1',
            'indexable' => '1', 'lead_media_id' => '', 'video_url' => '', 'seo_title' => '', 'seo_description' => '',
        ];
    }

    public function test_the_editor_offers_a_staged_library_image_as_cover(): void
    {
        $owner = $this->staff(Role::Owner);
        $media = $this->stagedLibraryImage($owner);

        $this->signIn($owner)->get('/admin/articles/create')->assertOk()
            ->assertSee('<option value="'.$media->id.'"', false);
    }

    public function test_choosing_the_staged_image_publishes_and_approves_it(): void
    {
        $owner = $this->staff(Role::Owner);
        $media = $this->stagedLibraryImage($owner);

        $this->signIn($owner)->post('/admin/articles', $this->articleForm(['lead_media_id' => (string) $media->id]))->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertSame($media->id, (int) $article->lead_media_id);
        $this->assertSame(Media::APPROVED, $media->fresh()->status);
    }

    public function test_attaching_the_same_file_again_reuses_the_staged_library_image(): void
    {
        $owner = $this->staff(Role::Owner);
        $media = $this->stagedLibraryImage($owner);

        // The owner's real request: the same file in "upload a new cover image", with its details.
        $this->signIn($owner)->post('/admin/articles', $this->articleForm([
            'cover_file' => $this->samePng(), 'cover_alt' => 'Studio portrait', 'cover_caption' => '',
            'cover_credit' => 'Own photo', 'cover_license' => 'All rights reserved',
        ]))->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertTrue($article->isVisible());
        $this->assertSame($media->id, (int) $article->lead_media_id);
        $this->assertSame(1, Media::query()->count());
        $this->assertSame(Media::APPROVED, $media->fresh()->status);
    }

    public function test_attaching_the_same_file_again_reuses_an_approved_library_image(): void
    {
        $owner = $this->staff(Role::Owner);
        $media = $this->stagedLibraryImage($owner);
        $this->signIn($owner)->post("/admin/media/{$media->id}/approve")->assertSessionHasNoErrors();

        $this->signIn($owner)->post('/admin/articles', $this->articleForm([
            'cover_file' => $this->samePng(), 'cover_alt' => 'Another description', 'cover_credit' => 'Someone else', 'cover_license' => 'CC BY',
        ]))->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertSame($media->id, (int) $article->lead_media_id);
        // Public text of an approved image is not overwritten by a re-upload.
        $this->assertSame('Studio portrait', $media->fresh()->alt);
    }

    public function test_staged_details_are_completed_from_the_cover_fields(): void
    {
        $owner = $this->staff(Role::Owner);
        config(['newsroom.independent_approval' => true]);
        $this->signIn($owner)->post('/admin/media', ['file' => $this->samePng()]);
        $media = Media::query()->firstOrFail();
        config(['newsroom.independent_approval' => false]);

        $this->signIn($owner)->post('/admin/articles', $this->articleForm([
            'cover_file' => $this->samePng(), 'cover_alt' => 'Studio portrait', 'cover_credit' => 'Own photo', 'cover_license' => 'All rights reserved',
        ]))->assertSessionHasNoErrors();

        $media->refresh();
        $this->assertSame('Studio portrait', $media->alt);
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertSame('published', Article::query()->firstOrFail()->status->value);
    }

    public function test_an_author_cannot_take_over_someone_elses_staged_image_by_reuploading_it(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->stagedLibraryImage($owner);
        $author = $this->staff(Role::Author);

        $this->signIn($author)->post('/admin/articles', $this->articleForm([
            'status' => 'draft', 'cover_file' => $this->samePng(), 'cover_alt' => 'x', 'cover_credit' => 'x', 'cover_license' => 'x',
        ]))->assertSessionHasErrors('file');
        $this->assertSame(0, Article::query()->count());

        // Nor is it offered to them in the editor.
        $this->signIn($author)->get('/admin/articles/create')->assertOk()->assertDontSee('Studio portrait');
    }
}
