<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Jobs\SendNewsletterCampaign;
use App\Mail\NewsletterIssue;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Newsletter issues: compose, preview, test, send once to confirmed subscribers, one-click unsubscribe. */
class NewsletterCampaignTest extends TestCase
{
    use RefreshDatabase;

    private function subscriber(string $email, string $status = 'confirmed'): NewsletterSubscriber
    {
        return NewsletterSubscriber::create(['email' => $email, 'status' => $status, 'confirmed_at' => $status === 'confirmed' ? now() : null, 'consent_text' => 'Yes', 'source' => 'test']);
    }

    private function draft(array $extra = []): NewsletterCampaign
    {
        $editor = $this->staff(Role::Editor);
        $a = $this->published($editor, null, ['slug' => 'budget-passes', 'title' => 'Budget passes second reading', 'excerpt' => 'What it means for you.']);
        $b = $this->published($editor, null, ['slug' => 'inec-date', 'title' => 'INEC sets new date']);
        $this->signIn($editor)->post('/admin/newsletter/issues', $extra + ['subject' => 'The Mirror briefing', 'intro' => "Good morning.\nHere is the week.",
            'stories' => [$b->id => 2, $a->id => 1], 'sponsor_name' => 'Example Bank', 'sponsor_text' => 'Open an account in minutes.', 'sponsor_url' => 'https://bank.example'])
            ->assertSessionHasNoErrors();

        return NewsletterCampaign::query()->firstOrFail();
    }

    public function test_compose_preview_and_test_send(): void
    {
        Mail::fake();
        $campaign = $this->draft();
        $this->assertCount(2, $campaign->article_ids);
        $editor = $this->staff(Role::Editor);

        $html = $this->signIn($editor)->get("/admin/newsletter/issues/{$campaign->id}/preview")->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'INEC sets new date'), strpos($html, 'Budget passes second reading'), 'stories in the chosen order');
        $this->assertStringContainsString('Sponsored · Example Bank', $html);
        $this->assertStringContainsString('utm_source=newsletter', $html);
        $this->assertStringContainsString('Good morning.<br', $html);
        $this->assertStringNotContainsString('<script', $html);

        $this->signIn($editor)->post("/admin/newsletter/issues/{$campaign->id}/test")->assertSessionHasNoErrors();
        Mail::assertSent(NewsletterIssue::class, fn ($mail) => $mail->hasTo($editor->email) && $mail->subscriber === null);
        $this->assertSame(0, DB::table('newsletter_deliveries')->count());
    }

    public function test_sending_reaches_each_confirmed_subscriber_exactly_once(): void
    {
        Mail::fake();
        config(['newsroom.independent_approval' => false]);
        $campaign = $this->draft();
        $this->subscriber('one@example.org');
        $this->subscriber('two@example.org');
        $this->subscriber('pending@example.org', 'pending');
        $this->subscriber('gone@example.org', 'unsubscribed');
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post("/admin/newsletter/issues/{$campaign->id}/send", [])->assertSessionHasErrors('confirm');
        $this->signIn($editor)->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertSessionHasNoErrors();

        Mail::assertSent(NewsletterIssue::class, 2);
        Mail::assertSent(NewsletterIssue::class, fn ($mail) => $mail->hasTo('one@example.org'));
        Mail::assertNotSent(NewsletterIssue::class, fn ($mail) => $mail->hasTo('pending@example.org') || $mail->hasTo('gone@example.org'));
        $fresh = $campaign->fresh();
        $this->assertSame('sent', $fresh->status);
        $this->assertSame(2, $fresh->sent_count);

        // A second send (double click, or the job running twice) mails nobody again.
        $this->signIn($editor)->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertSessionHasErrors('send');
        $fresh->forceFill(['status' => 'sending'])->save();
        SendNewsletterCampaign::dispatchSync($campaign->id);
        Mail::assertSent(NewsletterIssue::class, 2);
    }

    public function test_with_independent_approval_another_editor_sends_and_text_part_is_plain(): void
    {
        Mail::fake();
        config(['newsroom.independent_approval' => true]);
        $campaign = $this->draft(['intro' => "Tinubu's budget & the week"]);
        $writer = \App\Models\User::query()->findOrFail($campaign->created_by);
        $this->subscriber('one@example.org');

        $this->signIn($writer)->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertSessionHasErrors('send');

        // Anyone who edited it at any point is excluded, not just the last editor.
        $reviser = $this->staff(Role::Editor);
        $this->signIn($reviser)->put("/admin/newsletter/issues/{$campaign->id}", ['subject' => 'Revised briefing', 'intro' => 'Hello readers.'])->assertSessionHasNoErrors();
        $this->signIn($writer)->put("/admin/newsletter/issues/{$campaign->id}", ['subject' => 'Revised briefing again', 'intro' => 'Hello readers.'])->assertSessionHasNoErrors();
        $this->signIn($reviser)->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertSessionHasErrors('send');

        $this->signIn($this->staff(Role::EditorInChief))->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertSessionHasNoErrors();
        Mail::assertSent(NewsletterIssue::class, 1);

        $text = view('mail.newsletter-issue-text', ['campaign' => $campaign, 'stories' => $campaign->stories(), 'unsubscribeUrl' => null, 'address' => null])->render();
        $this->assertStringContainsString("Tinubu's budget & the week", $text);
    }

    public function test_interrupted_sends_are_recovered_without_duplicates(): void
    {
        Mail::fake();
        $campaign = $this->draft();
        $campaign->forceFill(['status' => 'sending'])->save();
        $stuck = \App\Models\NewsletterDelivery::create(['campaign_id' => $campaign->id, 'subscriber_id' => $this->subscriber('stuck@example.org')->id, 'status' => 'sending']);
        $orphan = \App\Models\NewsletterDelivery::create(['campaign_id' => $campaign->id, 'subscriber_id' => $this->subscriber('orphan@example.org')->id, 'status' => 'queued']);
        DB::table('newsletter_deliveries')->update(['updated_at' => now()->subHour()]);

        $this->artisan('newsletter:recover')->assertExitCode(0);

        $this->assertSame('failed', $stuck->fresh()->status);
        $this->assertSame('sent', $orphan->fresh()->status);
        Mail::assertSent(NewsletterIssue::class, fn ($m) => $m->hasTo('orphan@example.org'));
        Mail::assertNotSent(NewsletterIssue::class, fn ($m) => $m->hasTo('stuck@example.org'));
        $this->assertSame('sent', $campaign->fresh()->status);
    }

    public function test_every_issue_carries_one_click_unsubscribe_that_mail_clients_can_use(): void
    {
        $campaign = $this->draft();
        $subscriber = $this->subscriber('reader@example.org');

        $mail = new NewsletterIssue($campaign, $subscriber);
        $headers = $mail->headers()->text;
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
        $this->assertStringContainsString('/newsletter/unsubscribe/'.$subscriber->id, $headers['List-Unsubscribe']);
        $this->assertStringContainsString('Unsubscribe</a> with one click', $mail->render());

        // The mail client POSTs to the signed address with no CSRF token (RFC 8058).
        $url = URL::signedRoute('newsletter.unsubscribe', ['subscriber' => $subscriber]);
        $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();
        $this->assertSame('unsubscribed', $subscriber->fresh()->status);
        $this->post('/newsletter/unsubscribe/'.$subscriber->id)->assertForbidden();
    }

    public function test_only_editors_send_and_sent_issues_are_locked(): void
    {
        $campaign = $this->draft();
        $this->signIn($this->staff(Role::Author))->get('/admin/newsletter/issues')->assertForbidden();
        $this->signIn($this->staff(Role::Moderator))->post("/admin/newsletter/issues/{$campaign->id}/send", ['confirm' => 1])->assertForbidden();

        $campaign->forceFill(['status' => 'sent'])->save();
        $this->signIn($this->staff(Role::Editor))->put("/admin/newsletter/issues/{$campaign->id}", ['subject' => 'Changed'])->assertStatus(409);
        $this->signIn($this->staff(Role::Editor))->get('/admin/newsletter/issues')->assertOk()->assertSee('The Mirror briefing')->assertSee('Sent');
    }

    public function test_sponsor_link_must_be_https_and_unpublished_stories_are_ignored(): void
    {
        $editor = $this->staff(Role::Editor);
        $draftStory = $this->article($editor, null, ['title' => 'Secret draft']);
        $this->signIn($editor)->post('/admin/newsletter/issues', ['subject' => 'S', 'sponsor_name' => 'X', 'sponsor_text' => 'Y', 'sponsor_url' => 'http://x.example'])->assertSessionHasErrors('sponsor_url');
        $this->signIn($editor)->post('/admin/newsletter/issues', ['subject' => 'S', 'stories' => [$draftStory->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame([], NewsletterCampaign::query()->firstOrFail()->article_ids);
    }
}
