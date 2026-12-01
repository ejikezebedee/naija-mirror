<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\ComplaintUpdate;
use App\Models\Complaint;
use App\Models\Correction;
use App\Models\LegalMatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Formal complaints with decision and independent appeal; restricted legal register; retention schedule. */
class ComplaintsAndLegalTest extends TestCase
{
    use RefreshDatabase;

    private function file(array $extra = []): Complaint
    {
        $this->post('/complaints', $extra + ['type' => 'accuracy', 'article_url' => 'https://thenaijamirror.com/news/budget-passes',
            'description' => 'The article says the vote was 70 to 20; the Senate record shows 60 to 30.', 'name' => 'Ada Obi', 'email' => 'ada@example.org', 'understood' => 1])
            ->assertRedirect('/complaints')->assertSessionHas('complaint');

        return Complaint::query()->latest('id')->firstOrFail();
    }

    public function test_reader_files_a_complaint_and_gets_a_reference(): void
    {
        Mail::fake();
        $story = $this->published($this->staff(Role::Editor), null, ['slug' => 'budget-passes']);
        $complaint = $this->file();

        $this->assertMatchesRegularExpression('/^NC-[A-Z0-9]{6}$/', $complaint->reference);
        $this->assertSame($story->id, $complaint->article_id, 'the article is recognised from its address');
        $this->assertSame('received', $complaint->status);
        $this->assertStringNotContainsString('ada@example.org', (string) DB::table('complaints')->value('email'), 'contact details are encrypted');
        Mail::assertQueued(ComplaintUpdate::class, fn ($m) => $m->hasTo('ada@example.org') && $m->kind === 'received');
        $this->get('/news/budget-passes')->assertSee('use our complaints process');

        $this->post('/complaints', ['type' => 'accuracy', 'description' => 'short'])->assertSessionHasErrorsIn('complaint', ['description', 'name', 'email', 'understood']);

        // The acknowledgement carries none of the visitor's text, and one address gets at most three a day.
        $text = (new ComplaintUpdate($complaint, 'received'))->render();
        $this->assertStringNotContainsString('Ada Obi', $text);
        // (The form's own per-address throttle is lifted here to reach the per-recipient limit.)
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach (range(1, 4) as $i) {
            $this->file(['name' => 'Spam '.$i]);
        }
        Mail::assertQueued(ComplaintUpdate::class, fn ($m) => $m->hasTo('ada@example.org') && $m->kind === 'received');
        $this->assertSame(3, Mail::queued(ComplaintUpdate::class, fn ($m) => $m->hasTo('ada@example.org'))->count());
    }

    public function test_decision_with_correction_then_independent_appeal(): void
    {
        Mail::fake();
        $editor = $this->staff(Role::Editor);
        $story = $this->published($editor, null, ['slug' => 'budget-passes']);
        $correction = Correction::create(['article_id' => $story->id, 'user_id' => $editor->id, 'type' => 'correction', 'note' => 'The vote was 60 to 30.', 'published_at' => now()]);
        $complaint = $this->file();

        $this->signIn($editor)->put("/admin/complaints/{$complaint->id}", ['action' => 'decide'])->assertSessionHasErrors('decision');
        $this->signIn($editor)->put("/admin/complaints/{$complaint->id}", ['action' => 'decide', 'status' => 'upheld',
            'decision' => 'You were right; we corrected the article.', 'correction_id' => $correction->id])->assertSessionHasNoErrors();
        $complaint->refresh();
        $this->assertSame('upheld', $complaint->status);
        Mail::assertQueued(ComplaintUpdate::class, fn ($m) => $m->kind === 'decided');

        // The complainant appeals through the signed link from the email.
        $this->get('/complaints/'.$complaint->reference.'/appeal')->assertForbidden();
        $this->get($complaint->appealUrl())->assertOk()->assertSee('Appeal our decision');
        $this->post($complaint->appealUrl(), ['appeal_text' => 'The correction does not mention the abstentions at all.'])->assertOk();
        $this->assertSame('pending', $complaint->fresh()->appeal_status);
        $this->post($complaint->appealUrl(), ['appeal_text' => 'A second appeal should not be possible here.'])->assertStatus(410);

        // The original decider may not decide the appeal.
        $this->signIn($editor)->put("/admin/complaints/{$complaint->id}", ['action' => 'appeal', 'appeal_status' => 'dismissed', 'appeal_decision' => 'Stands.'])->assertSessionHasErrors('appeal_status');
        $this->signIn($this->staff(Role::EditorInChief))->put("/admin/complaints/{$complaint->id}", ['action' => 'appeal', 'appeal_status' => 'allowed', 'appeal_decision' => 'We will add the abstentions.'])->assertSessionHasNoErrors();
        $this->assertSame('allowed', $complaint->fresh()->appeal_status);
        Mail::assertQueued(ComplaintUpdate::class, fn ($m) => $m->kind === 'appeal_decided');
    }

    public function test_appeal_window_closes_and_contacts_expire(): void
    {
        $complaint = $this->file();
        $complaint->forceFill(['status' => 'not_upheld', 'decision' => 'No error found.', 'decided_at' => now()->subDays(Complaint::APPEAL_DAYS + 1), 'closed_at' => now()->subDays(Complaint::APPEAL_DAYS + 1)])->save();
        $this->assertFalse($complaint->fresh()->canBeAppealed());

        DB::table('complaints')->where('id', $complaint->id)->update(['closed_at' => now()->subDays(Complaint::RETENTION_DAYS + 1)]);
        $this->artisan('complaints:prune')->assertExitCode(0);
        $this->assertNull($complaint->fresh()->email);
        $this->assertNull($complaint->fresh()->name);
        $this->assertNotNull($complaint->fresh()->description, 'the complaint itself stays on record');
    }

    public function test_legal_register_is_restricted_and_tracks_deadlines(): void
    {
        $lawyer = $this->staff(Role::LegalReviewer);
        $this->signIn($lawyer)->post('/admin/legal', ['type' => 'defamation', 'title' => 'Letter from counsel re: governor profile', 'counterparty' => 'X & Co',
            'received_on' => now()->subDays(10)->toDateString(), 'deadline_on' => now()->subDay()->toDateString(), 'document_url' => 'https://drive.example/doc'])->assertSessionHasNoErrors();
        $matter = LegalMatter::query()->firstOrFail();
        $this->assertTrue($matter->isOverdue());
        $this->signIn($lawyer)->get('/admin/legal')->assertOk()->assertSee('Deadline passed')->assertSee('X &amp; Co', false);
        $this->signIn($lawyer)->put("/admin/legal/{$matter->id}", ['type' => 'defamation', 'title' => $matter->title, 'received_on' => $matter->received_on->toDateString(), 'status' => 'closed', 'outcome' => 'Settled with a clarification.'])->assertSessionHasNoErrors();
        $this->assertNotNull($matter->fresh()->closed_at);
        $this->signIn($lawyer)->get('/admin/retention')->assertOk()->assertSee('complaints:prune');

        $this->signIn($this->staff(Role::Editor))->get('/admin/legal')->assertForbidden();
        $this->signIn($this->staff(Role::Author))->get('/admin/complaints')->assertForbidden();
        $this->signIn($lawyer)->get('/admin/complaints')->assertOk();
    }
}
