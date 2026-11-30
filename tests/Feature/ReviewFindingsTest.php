<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\Media;
use App\Models\Tag;
use App\Services\AuditLogger;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Regression tests for the independent review (NM-REV-1) findings 1–4, 7–9. */
class ReviewFindingsTest extends TestCase
{
    use RefreshDatabase;

    private function form(Article $a, array $overrides = []): array
    {
        return array_merge([
            'category_id' => $a->category_id, 'title' => $a->title, 'excerpt' => $a->excerpt, 'body' => $a->body,
            'body_format' => $a->body_format, 'kind' => $a->kind->value, 'status' => $a->status->value,
            'seo_title' => $a->seo_title, 'seo_description' => $a->seo_description, 'indexable' => 1, 'version' => $a->revision,
        ], $overrides);
    }

    private function approved(Role $authorRole = Role::Author): array
    {
        $author = $this->staff($authorRole);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision])->assertSessionHasNoErrors();

        return [$author, $editor, $a->fresh()];
    }

    public function test_finding1_seo_fields_after_approval_invalidate_it(): void
    {
        [$author, $editor, $a] = $this->approved();
        $this->signIn($author)->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'review', 'seo_title' => 'Unreviewed meta']))->assertSessionHasNoErrors();
        $a = $a->fresh();
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasErrors('status');
    }

    public function test_finding1_sources_and_tags_after_approval_invalidate_it(): void
    {
        [$author, $editor, $a] = $this->approved();
        $this->signIn($author)->post('/admin/articles/'.$a->id.'/sources', ['title' => 'Planted', 'url' => 'https://evil.example', 'source_type' => 'other'])->assertRedirect();
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a->fresh(), ['status' => 'published']))->assertSessionHasErrors('status');

        [$author2, $editor2, $b] = $this->approved();
        Tag::create(['name' => 'Smear', 'slug' => 'smear']);
        $this->signIn($editor2)->put('/admin/articles/'.$b->id, $this->form($b, ['status' => 'published', 'tags' => 'Smear']))->assertSessionHasErrors('status');
        $this->assertCount(0, $b->fresh()->tags);
    }

    public function test_finding1_authors_cannot_set_distribution_flags(): void
    {
        $author = $this->staff(Role::Author);
        $a = $this->article($author);
        $this->signIn($author)->put('/admin/articles/'.$a->id, $this->form($a, ['featured' => 1, 'comments_enabled' => 1, 'indexable' => 0]))->assertSessionHasNoErrors();
        $fresh = $a->fresh();
        $this->assertFalse($fresh->featured);
        $this->assertFalse($fresh->comments_enabled);
        $this->assertTrue($fresh->indexable);
    }

    public function test_finding2_authors_cannot_edit_approved_media(): void
    {
        $editor = $this->staff(Role::Editor);
        $media = Media::create([
            'uuid' => (string) Str::uuid(), 'status' => 'approved', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1,
            'width' => 800, 'height' => 600, 'sha256' => str_repeat('c', 64), 'alt' => 'Alt', 'credit' => 'Staff', 'license' => 'Own',
            'scan_status' => 'clean', 'uploaded_by' => $editor->id, 'variants' => [],
        ]);
        $payload = ['alt' => 'Alt', 'credit' => 'Fake agency', 'license' => 'Fake', 'caption' => 'Fake caption'];
        $this->signIn($this->staff(Role::Author))->put('/admin/media/'.$media->id, $payload)->assertForbidden();
        $this->signIn($editor)->put('/admin/media/'.$media->id, $payload)->assertRedirect();
        $this->assertSame('Fake agency', $media->fresh()->credit);
    }

    public function test_finding3_authors_cannot_post_live_updates_to_public_articles(): void
    {
        $author = $this->staff(Role::Author);
        $a = $this->published($author, null, ['kind' => 'live']);
        $this->signIn($author)->post('/admin/articles/'.$a->id.'/live', ['body' => 'Unreviewed'])->assertForbidden();
        $this->post('/admin/articles/'.$a->id.'/live/end')->assertForbidden();
        $this->get($a->url())->assertDontSee('Unreviewed');
    }

    public function test_finding4_coeditor_cannot_approve_own_rewrite(): void
    {
        $author = $this->staff(Role::Author);
        $editorB = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);
        $workflow = app(ArticleWorkflow::class);
        $workflow->update($editorB, $a, ['body' => 'Rewritten by B'] + $workflow->currentInput($a), $a->revision);
        $a = $a->fresh();

        $this->signIn($editorB)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision])->assertSessionHasErrors('decision');

        // An approval recorded directly (bypassing decide) is still not accepted for publication.
        \App\Models\ArticleApproval::create(['article_id' => $a->id, 'user_id' => $editorB->id, 'content_hash' => $a->currentContentHash(), 'decision' => 'approved']);
        $this->assertNull($workflow->validApprovalFor($a, $a->currentContentHash()));

        $editorC = $this->staff(Role::Editor);
        $this->signIn($editorC)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision])->assertSessionHasNoErrors();
        $this->assertNotNull($workflow->validApprovalFor($a->fresh(), $a->fresh()->currentContentHash()));
    }

    public function test_editor_who_only_added_a_source_cannot_approve(): void
    {
        $author = $this->staff(Role::Author);
        $editorB = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review']);
        $this->signIn($editorB)->post('/admin/articles/'.$a->id.'/sources', ['title' => 'Added by B', 'source_type' => 'document'])->assertRedirect();
        $this->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->fresh()->revision])->assertSessionHasErrors('decision');
    }

    public function test_live_updates_written_before_publication_are_covered_by_approval(): void
    {
        $author = $this->staff(Role::Author);
        $editor = $this->staff(Role::Editor);
        $a = $this->article($author, null, ['status' => 'review', 'kind' => 'live']);
        $this->signIn($editor)->post('/admin/articles/'.$a->id.'/review', ['decision' => 'approved', 'version' => $a->revision])->assertSessionHasNoErrors();
        $this->signIn($author)->post('/admin/articles/'.$a->id.'/live', ['body' => 'Written after approval'])->assertRedirect();
        $a = $a->fresh();
        $this->signIn($editor)->put('/admin/articles/'.$a->id, $this->form($a, ['status' => 'published']))->assertSessionHasErrors('status');
    }

    public function test_mfa_guessing_is_limited_per_account_across_ip_addresses(): void
    {
        $user = $this->staff(Role::Editor);
        for ($i = 0; $i < 20; $i++) {
            $ip = '198.51.100.'.($i + 1);
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password']);
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/login/verify', ['code' => '000000']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->post('/login', ['email' => $user->email, 'password' => 'a-long-test-password']);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])->post('/login/verify', ['code' => '000000'])
            ->assertRedirect('/login')->assertSessionHasErrors(['email' => 'Too many verification attempts. Try again later.']);
    }

    public function test_finding6_any_decision_bumps_revision(): void
    {
        [$author, $editor, $a] = $this->approved();
        $this->assertSame(2, $a->revision);
        $this->expectException(ValidationException::class);
        app(ArticleWorkflow::class)->update($editor, $a, ['status' => 'published'] + app(ArticleWorkflow::class)->currentInput($a), 1);
    }

    public function test_finding7_external_redirects_need_owner_or_allow_list(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->post('/admin/redirects', ['source_path' => '/promo', 'target' => 'https://phish.example/login', 'status_code' => 301])->assertSessionHasErrors('target');
        config(['site.redirect_external_hosts' => ['partner.example']]);
        $this->post('/admin/redirects', ['source_path' => '/promo', 'target' => 'https://partner.example/x', 'status_code' => 301])->assertSessionHasNoErrors();
        $this->signIn($this->staff(Role::Owner))->post('/admin/redirects', ['source_path' => '/other', 'target' => 'https://anywhere.example', 'status_code' => 302])->assertSessionHasNoErrors();
    }

    public function test_finding9_ip_redaction_keeps_the_chain_valid(): void
    {
        $logger = app(AuditLogger::class);
        $logger->record('test.old', 'Old');
        DB::table('audit_logs')->update(['ip' => '203.0.113.9', 'created_at' => now()->subDays(100)]);
        // created_at is part of the hash; re-record to get a consistent chain with old timestamps.
        DB::table('audit_logs')->delete();
        $this->travel(-100)->days();
        $logger->record('test.old', 'Old');
        $this->travelBack();
        DB::table('audit_logs')->update(['ip' => '203.0.113.9']);
        $logger->record('test.new', 'New');

        $this->artisan('audit:redact-ips', ['--days' => 90])->assertSuccessful();
        $this->assertNull(DB::table('audit_logs')->where('event', 'test.old')->value('ip'));
        $this->assertNull($logger->verify());
    }
}
