<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleApproval;
use App\Models\AuditLog;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Single-editor mode (NEWSROOM_INDEPENDENT_APPROVAL=false, chosen by the owner on 2026-11-30): an editor's
 * own publication or image upload counts as its approval, recorded in the trail, with no separate step.
 * With independent approval on (the default) nothing changes.
 */
class SingleEditorModeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false]);
    }

    private function jpeg(): UploadedFile
    {
        $img = imagecreatetruecolor(800, 500);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 90, 60));
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        imagejpeg($img, $path, 90);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
    }

    private function articleInput(array $extra = []): array
    {
        return ['category_id' => $this->category()->id, 'title' => 'Budget passes second reading', 'excerpt' => 'Short summary text',
            'body' => 'Body text of the story.', 'body_format' => 'markdown', 'kind' => 'news'] + $extra;
    }

    public function test_owner_publishes_a_new_article_directly_and_the_approval_is_recorded(): void
    {
        config(['newsroom.independent_approval' => false]);
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->articleInput(['status' => 'published']))->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertTrue($article->isVisible());
        $approval = ArticleApproval::query()->where('article_id', $article->id)->firstOrFail();
        $this->assertSame($owner->id, (int) $approval->user_id);
        $this->assertSame($article->currentContentHash(), $approval->content_hash);
        $this->assertTrue(AuditLog::query()->where('event', 'article.approved')->exists());
    }

    public function test_owner_publishes_an_edited_draft_directly(): void
    {
        config(['newsroom.independent_approval' => false]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/articles', $this->articleInput(['status' => 'draft']));
        $article = Article::query()->firstOrFail();

        $this->signIn($owner)->put("/admin/articles/{$article->id}", $this->articleInput(['status' => 'published', 'title' => 'Budget passes', 'version' => $article->revision]))
            ->assertSessionHasNoErrors();

        $this->assertSame('published', $article->fresh()->status->value);
    }

    public function test_independent_approval_still_blocks_direct_publication(): void
    {
        config(['newsroom.independent_approval' => true]);
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->articleInput(['status' => 'published']))->assertSessionHasErrors('status');
        $this->assertSame(0, Article::query()->count());
    }

    public function test_authors_still_cannot_publish_in_single_editor_mode(): void
    {
        config(['newsroom.independent_approval' => false]);
        $author = $this->staff(Role::Author);

        $this->signIn($author)->post('/admin/articles', $this->articleInput(['status' => 'published']))->assertSessionHasErrors('status');
        $this->assertSame(0, Article::query()->count());
    }

    public function test_editor_upload_with_details_is_approved_at_once(): void
    {
        config(['newsroom.independent_approval' => false]);
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/media', ['file' => $this->jpeg(), 'alt' => 'Green field', 'credit' => 'Own photo', 'license' => 'All rights reserved'])->assertRedirect();

        $this->assertSame(Media::APPROVED, Media::query()->firstOrFail()->status);
    }

    public function test_completing_details_approves_a_staged_image_and_choosing_it_as_cover_publishes(): void
    {
        config(['newsroom.independent_approval' => false]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/media', ['file' => $this->jpeg()]);
        $media = Media::query()->firstOrFail();
        $this->assertSame(Media::STAGING, $media->status);

        // Cover chosen while still staged, with details completed: approved on publication.
        $media->update(['alt' => 'Green field', 'credit' => 'Own photo', 'license' => 'All rights reserved']);
        $this->signIn($owner)->post('/admin/articles', $this->articleInput(['status' => 'published', 'lead_media_id' => $media->id]))->assertSessionHasNoErrors();
        $this->assertSame(Media::APPROVED, $media->fresh()->status);
        $this->assertSame('published', Article::query()->firstOrFail()->status->value);
    }

    public function test_saving_details_approves_a_staged_image(): void
    {
        config(['newsroom.independent_approval' => false]);
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/media', ['file' => $this->jpeg()]);
        $media = Media::query()->firstOrFail();

        $this->signIn($owner)->put("/admin/media/{$media->id}", ['alt' => 'Green field', 'credit' => 'Own photo', 'license' => 'All rights reserved'])->assertRedirect();

        $this->assertSame(Media::APPROVED, $media->fresh()->status);
    }

    public function test_uploads_stay_staged_when_independent_approval_is_on(): void
    {
        config(['newsroom.independent_approval' => true]);
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/media', ['file' => $this->jpeg(), 'alt' => 'Green field', 'credit' => 'Own photo', 'license' => 'All rights reserved']);

        $this->assertSame(Media::STAGING, Media::query()->firstOrFail()->status);
    }
}
