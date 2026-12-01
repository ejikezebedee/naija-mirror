<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\ArticleApproval;
use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One-page publishing for a single-editor newsroom (owner request 2026-12-01): headline, section, summary, text and
 * an optional cover file, then "Publish now" (or "Save draft"), publishing on the first submit, with cover details
 * that never block, and plain-English errors that say what to fix. Everything still goes through ArticleWorkflow.
 */
class OnePagePublishingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        config(['media.allow_unscanned' => true, 'media.clamav.enabled' => false, 'newsroom.independent_approval' => false]);
    }

    private function photo(int $red = 40): UploadedFile
    {
        $img = imagecreatetruecolor(1000, 600);
        imagefill($img, 0, 0, imagecolorallocate($img, $red, 80, 120));
        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        imagejpeg($img, $path, 90);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
    }

    /** What the new-article form sends: status menu untouched (Draft), the button decides. */
    private function form(array $extra = []): array
    {
        return $extra + [
            'title' => 'Governors meet over fuel prices', 'excerpt' => 'Talks continue in Abuja.', 'body' => "Governors met on Monday.\n\nMore talks are planned.",
            'body_format' => 'markdown', 'sources' => '', 'category_id' => $this->category()->id, 'kind' => 'news', 'sponsor' => '',
            'status' => 'draft', 'publish_at' => '', 'embargo_until' => '', 'illustration' => '', 'tags' => '', 'indexable' => '1',
            'lead_media_id' => '', 'video_url' => '', 'seo_title' => '', 'seo_description' => '',
            // Prefilled in single-editor mode.
            'cover_alt' => '', 'cover_caption' => '', 'cover_credit' => 'The Naija Mirror', 'cover_license' => 'Own photo',
        ];
    }

    public function test_the_new_article_form_offers_publish_now_and_save_draft_to_the_owner(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->get('/admin/articles/create')->assertOk()
            ->assertSee('name="publish_action" value="publish"', false)
            ->assertSee('name="publish_action" value="draft"', false)
            ->assertSee('value="The Naija Mirror"', false)
            ->assertSee('value="Own photo"', false);
    }

    public function test_publish_now_is_not_offered_to_authors_or_with_independent_approval(): void
    {
        $this->signIn($this->staff(Role::Author))->get('/admin/articles/create')->assertOk()
            ->assertDontSee('value="publish"', false)->assertSee('value="draft"', false)->assertDontSee('value="The Naija Mirror"', false);

        config(['newsroom.independent_approval' => true]);
        $this->signIn($this->staff(Role::Owner))->get('/admin/articles/create')->assertOk()
            ->assertDontSee('value="publish"', false)->assertDontSee('value="The Naija Mirror"', false);
    }

    public function test_publish_now_publishes_a_brand_new_article_on_the_first_submit(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish']))
            ->assertSessionHasNoErrors()->assertSessionHas('message', 'Published. The article is live on the site now.');

        $article = Article::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertTrue($article->isVisible());
        $this->assertTrue(ArticleApproval::query()->where('article_id', $article->id)->where('user_id', $owner->id)->exists());
        $this->get($article->url())->assertOk()->assertSee('Governors meet over fuel prices');
    }

    public function test_publish_now_with_a_new_cover_and_empty_details_uses_the_defaults(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'cover_file' => $this->photo(), 'cover_credit' => '', 'cover_license' => '',
        ]))->assertSessionHasNoErrors();

        $article = Article::query()->firstOrFail();
        $media = Media::query()->firstOrFail();
        $this->assertSame('published', $article->status->value);
        $this->assertSame($media->id, (int) $article->lead_media_id);
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertSame('Governors meet over fuel prices', $media->alt);
        $this->assertSame('The Naija Mirror', $media->credit);
        $this->assertSame('Own photo', $media->license);
    }

    public function test_reuploading_a_staged_image_without_details_completes_and_approves_it(): void
    {
        $owner = $this->staff(Role::Owner);
        $first = $this->photo(200);
        $bytes = (string) file_get_contents((string) $first->getRealPath());
        $this->signIn($owner)->post('/admin/media', ['file' => $first]);
        $media = Media::query()->firstOrFail();
        $this->assertSame(Media::STAGING, $media->status);

        $path = tempnam(sys_get_temp_dir(), 'nm').'.jpg';
        file_put_contents($path, $bytes);
        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'cover_file' => new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true),
        ]))->assertSessionHasNoErrors();

        $media->refresh();
        $this->assertSame(1, Media::query()->count());
        $this->assertSame(Media::APPROVED, $media->status);
        $this->assertSame('Governors meet over fuel prices', $media->alt);
        $this->assertSame($media->id, (int) Article::query()->firstOrFail()->lead_media_id);
    }

    public function test_choosing_a_staged_image_without_details_from_the_library_publishes(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/media', ['file' => $this->photo()]);
        $media = Media::query()->firstOrFail();

        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish', 'lead_media_id' => (string) $media->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame(Media::APPROVED, $media->fresh()->status);
        $this->assertSame('published', Article::query()->firstOrFail()->status->value);
    }

    public function test_save_draft_keeps_the_article_private(): void
    {
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form(['publish_action' => 'draft', 'status' => 'published']))
            ->assertSessionHasNoErrors()->assertSessionHas('message', 'Saved as a draft. It is not public yet.');

        $this->assertSame('draft', Article::query()->firstOrFail()->status->value);
    }

    public function test_authors_still_cannot_publish_with_the_button(): void
    {
        $this->signIn($this->staff(Role::Author))->post('/admin/articles', $this->form(['publish_action' => 'publish']))
            ->assertSessionHasErrors('status');

        $this->assertSame(0, Article::query()->count());
    }

    public function test_independent_approval_keeps_cover_details_required_with_plain_messages(): void
    {
        config(['newsroom.independent_approval' => true]);

        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form([
            'cover_file' => $this->photo(), 'cover_credit' => '', 'cover_license' => '',
        ]))->assertSessionHasErrors([
            'cover_alt' => 'Describe the cover image in a few words (alt text).',
            'cover_credit' => 'Say who took or owns the cover image (credit).',
            'cover_license' => 'Say what rights you have to use the cover image (licence).',
        ]);
        $this->assertSame(0, Media::query()->count());
    }

    public function test_an_error_before_the_cover_is_stored_says_to_choose_the_file_again(): void
    {
        $this->signIn($this->staff(Role::Owner))->post('/admin/articles', $this->form(['publish_action' => 'publish', 'title' => '', 'cover_file' => $this->photo()]))
            ->assertSessionHasErrors(['title' => 'Write a headline.'])
            ->assertSessionHasErrors(['cover_file' => 'Your cover image was not saved because of the problem above. After fixing it, choose the image file again, then save.']);

        $this->assertSame(0, Media::query()->count());
        $this->assertSame(0, Article::query()->count());
    }

    public function test_an_error_after_the_cover_is_stored_keeps_it_selected(): void
    {
        $owner = $this->staff(Role::Owner);

        $this->signIn($owner)->post('/admin/articles', $this->form([
            'publish_action' => 'publish', 'embargo_until' => now()->addDay()->format('Y-m-d\TH:i'), 'cover_file' => $this->photo(),
        ]))->assertSessionHasErrors('embargo_until')->assertSessionHasErrors('cover_kept');

        $media = Media::query()->firstOrFail();
        $this->assertSame((string) $media->id, session()->getOldInput('lead_media_id'));
        $this->signIn($owner)->get('/admin/articles/create')->assertSee('<option value="'.$media->id.'" selected', false);

        // Second try without the embargo and without uploading again.
        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'publish', 'lead_media_id' => (string) $media->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($media->id, (int) Article::query()->firstOrFail()->lead_media_id);
    }

    public function test_the_edit_page_still_saves_published_articles_and_publishes_drafts(): void
    {
        $owner = $this->staff(Role::Owner);
        $this->signIn($owner)->post('/admin/articles', $this->form(['publish_action' => 'draft']));
        $article = Article::query()->firstOrFail();

        $this->signIn($owner)->get("/admin/articles/{$article->id}/edit")->assertOk()->assertSee('value="publish"', false);
        $this->signIn($owner)->put("/admin/articles/{$article->id}", $this->form(['publish_action' => 'publish', 'version' => (string) $article->revision]))
            ->assertSessionHasNoErrors();
        $article->refresh();
        $this->assertSame('published', $article->status->value);

        // A public article shows "Save changes" (status menu as it is) and stays published after an edit.
        $this->signIn($owner)->get("/admin/articles/{$article->id}/edit")->assertOk()->assertSee('Save changes')->assertDontSee('value="publish"', false);
        $this->signIn($owner)->put("/admin/articles/{$article->id}", $this->form(['status' => 'published', 'title' => 'Governors agree on fuel prices', 'version' => (string) $article->revision]))
            ->assertSessionHasNoErrors();
        $this->assertSame('published', $article->fresh()->status->value);
        $this->assertSame('Governors agree on fuel prices', $article->fresh()->title);
    }
}
