<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Article;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentReport;
use App\Models\CommentThread;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Services\Comments\CommentRetention;
use App\Support\CommentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReaderCommentsTest extends TestCase
{
    use RefreshDatabase;

    private Article $story;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::put('features.comments', true);
        $this->story = $this->published($this->staff(Role::Editor), null, ['comments_enabled' => true, 'title' => 'Budget debate']);
    }

    private function guard(): CommentGuard
    {
        return app(CommentGuard::class);
    }

    /** A form as a real browser sends it: a signed token from a few seconds ago and a solved browser check. */
    private function form(array $overrides = [], ?Article $article = null, bool $solve = true): array
    {
        $article ??= $this->story;
        $now = now()->toImmutable();
        $this->travelTo($now->subSeconds(5));
        $token = $this->guard()->issueToken($article);
        $this->travelTo($now);

        return array_merge([
            'display_name' => 'Ada',
            'email' => 'ada@example.org',
            'body' => 'A thoughtful point about the budget.',
            'guidelines' => 1,
            'form_token' => $token,
            'pow' => $solve ? $this->solve($token) : '',
        ], $overrides);
    }

    private function solve(string $token): string
    {
        for ($n = 0; ; $n++) {
            if ($this->guard()->verifyPow($token, (string) $n)) {
                return (string) $n;
            }
        }
    }

    private function wrongAnswer(string $token): string
    {
        for ($n = 0; ; $n++) {
            if (! $this->guard()->verifyPow($token, (string) $n)) {
                return (string) $n;
            }
        }
    }

    private function post_(array $data, ?Article $article = null, string $ip = '198.51.100.7')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/news/'.($article ?? $this->story)->slug.'/comments', $data);
    }

    /** Make an email address trusted: one earlier approved comment. */
    private function trust(string $email = 'ada@example.org'): void
    {
        Comment::create(['article_id' => $this->story->id, 'display_name' => 'Ada', 'body' => 'Earlier approved comment', 'status' => 'approved',
            'email_hash' => $this->guard()->emailHash($email), 'created_at' => now()->subDays(3)]);
    }

    private function onlyNewComment(): Comment
    {
        return Comment::query()->latest('id')->firstOrFail();
    }

    // ------------------------------------------------------------------ posting and display

    public function test_first_comment_waits_for_moderation_and_stores_no_email_or_ip(): void
    {
        $this->post_($this->form())->assertRedirect($this->story->url().'#comments')->assertSessionHas('comment');

        $comment = $this->onlyNewComment();
        $this->assertSame('pending', $comment->status);
        $this->assertStringContainsString('first_comment', (string) $comment->held_reason);
        $row = json_encode(\DB::table('comments')->where('id', $comment->id)->first());
        $this->assertStringNotContainsString('ada@example.org', $row);
        $this->assertStringNotContainsString('198.51.100.7', $row);
        $this->assertSame($this->guard()->emailHash('ADA@example.org '), $comment->email_hash);
        $this->get($this->story->url())->assertDontSee('A thoughtful point about the budget.');
    }

    public function test_trusted_commenter_appears_at_once_and_email_is_never_shown(): void
    {
        $this->trust();
        $this->post_($this->form())->assertSessionHas('comment', 'Thank you. Your comment is published.');

        $comment = $this->onlyNewComment();
        $this->assertSame('approved', $comment->status);
        $this->assertNull($comment->held_reason);
        $this->get($this->story->url())->assertOk()->assertSee('A thoughtful point about the budget.')->assertSee('id="comment-'.$comment->id.'"', false)
            ->assertDontSee('ada@example.org')->assertSee('House rules');
    }

    public function test_html_is_escaped_and_only_web_addresses_become_safe_links(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => "<script>alert(1)</script> <b>bold</b> see https://example.org/report?a=1&b=2. javascript:alert(2)"]));

        $html = $this->get($this->story->url())->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('<a href="https://example.org/report?a=1&amp;b=2" rel="nofollow ugc noopener noreferrer">https://example.org/report?a=1&amp;b=2</a>.', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
    }

    public function test_comment_text_helper_handles_quotes_and_disguising_characters(): void
    {
        $this->assertSame('&quot;x&quot; &lt;a href=&quot;y&quot;&gt;', CommentText::toHtml('"x" <a href="y">'));
        // A quote ends the address; it can never break out of the attribute.
        $this->assertSame('<a href="https://a.example/" rel="nofollow ugc noopener noreferrer">https://a.example/</a>&quot;onmouseover=x', CommentText::toHtml('https://a.example/"onmouseover=x'));
        $this->assertSame("abc\n\ndef", CommentText::clean("a\u{202E}b\u{200B}c\x07\n\n\n\ndef "));
        $this->assertSame(2, CommentText::linkCount('see www.spam.example and buy.cheap.xyz now'));
        $this->assertTrue(CommentText::looksLikePersonalData('call me on 0803 123 4567'));
        $this->assertTrue(CommentText::looksLikePersonalData('write to me@example.org'));
        $this->assertFalse(CommentText::looksLikePersonalData('The budget is 27,500,000,000 naira for 2027.'));
    }

    public function test_length_limits_and_required_fields(): void
    {
        $this->post_($this->form(['body' => 'hi']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->post_($this->form(['body' => str_repeat('a', 2001)]))->assertSessionHasErrors(['body'], null, 'comment');
        $this->post_($this->form(['email' => 'not-an-email']))->assertSessionHasErrors(['email'], null, 'comment');
        $this->post_($this->form(['display_name' => 'www.spam.example']))->assertSessionHasErrors(['display_name'], null, 'comment');
        $this->post_($this->form(['guidelines' => null]))->assertSessionHasErrors(['guidelines'], null, 'comment');
        $this->assertSame(0, Comment::count());
    }

    public function test_newest_and_oldest_order_and_one_level_replies(): void
    {
        $old = Comment::create(['article_id' => $this->story->id, 'display_name' => 'First', 'body' => 'Oldest comment here', 'status' => 'approved']);
        $old->forceFill(['created_at' => now()->subHour()])->save();
        Comment::create(['article_id' => $this->story->id, 'display_name' => 'Second', 'body' => 'Newest comment here', 'status' => 'approved']);

        $newest = $this->get($this->story->url())->getContent();
        $this->assertLessThan(strpos($newest, 'Oldest comment here'), strpos($newest, 'Newest comment here'));
        $oldest = $this->get($this->story->url().'?comments=oldest')->getContent();
        $this->assertLessThan(strpos($oldest, 'Newest comment here'), strpos($oldest, 'Oldest comment here'));

        $this->trust();
        $this->post_($this->form(['parent_id' => $old->id, 'body' => 'I agree with the first one.']));
        $reply = $this->onlyNewComment();
        $this->assertSame($old->id, $reply->parent_id);
        $this->get($this->story->url())->assertSeeInOrder(['Oldest comment here', 'comment-replies', 'I agree with the first one.'], false);

        // No reply to a reply, and no reply to a comment of another story.
        $this->post_($this->form(['parent_id' => $reply->id, 'body' => 'Nested reply attempt']))->assertSessionHasErrors(['parent_id'], null, 'comment');
        $other = $this->published($this->staff(), null, ['comments_enabled' => true]);
        $this->post_($this->form(['parent_id' => $old->id, 'body' => 'Cross story reply'], $other), $other)->assertSessionHasErrors(['parent_id'], null, 'comment');

        // The reply link works without JavaScript.
        $this->get($this->story->url().'?reply='.$old->id)->assertSee('Replying to')->assertSee('value="'.$old->id.'"', false);
    }

    public function test_sorting_and_replying_do_not_count_as_extra_story_views(): void
    {
        $this->get($this->story->url());
        $this->get($this->story->url().'?comments=oldest');
        $this->get($this->story->url().'?reply=1');
        $this->assertSame(1, (int) \DB::table('article_views')->where('article_id', $this->story->id)->sum('views'));
    }

    // ------------------------------------------------------------------ spam and bot defences

    public function test_honeypot_pretends_success_and_stores_nothing(): void
    {
        $this->post_($this->form(['website' => 'http://spam.example']))->assertSessionHas('comment');
        $this->assertSame(0, Comment::count());
    }

    public function test_form_sent_too_fast_is_refused(): void
    {
        $data = $this->form();
        $data['form_token'] = $this->guard()->issueToken($this->story); // issued just now
        $this->post_($data)->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(0, Comment::count());
    }

    public function test_forged_missing_or_other_article_token_is_refused(): void
    {
        $data = $this->form();
        [$id, $time, $nonce] = explode('.', $data['form_token']);
        $forged = $id.'.'.($time - 100).'.'.$nonce.'.'.str_repeat('0', 64);
        $this->post_(array_merge($data, ['form_token' => $forged]))->assertSessionHasErrors(['body'], null, 'comment');
        $this->post_(array_merge($data, ['form_token' => '']))->assertSessionHasErrors(['body'], null, 'comment');

        $other = $this->published($this->staff(), null, ['comments_enabled' => true]);
        $this->post_($this->form([], $other), $this->story)->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(0, Comment::count());
    }

    public function test_expired_token_is_refused_and_a_token_works_only_once(): void
    {
        $now = now()->toImmutable();
        $this->travelTo($now->subHours(7));
        $old = $this->guard()->issueToken($this->story);
        $this->travelTo($now);
        $this->post_(array_merge($this->form(), ['form_token' => $old, 'pow' => $this->solve($old)]))->assertSessionHasErrors(['body'], null, 'comment');

        $data = $this->form();
        $this->post_($data)->assertSessionHasNoErrors();
        $this->travel(5)->minutes();
        $this->post_(array_merge($data, ['body' => 'A different second comment.']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(1, Comment::count());
    }

    public function test_rate_limit_per_network_address_and_per_email(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'First comment in a row.']))->assertSessionHasNoErrors();
        // Same email from another network: still too soon.
        $this->post_($this->form(['body' => 'Second comment too soon.']), null, '203.0.113.9')->assertSessionHasErrors(['body'], null, 'comment');
        // Same network, another email: still too soon.
        $this->post_($this->form(['body' => 'Third comment too soon.', 'email' => 'other@example.org']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(2, Comment::count()); // the trusted one + the first

        $this->travel(31)->seconds();
        $this->post_($this->form(['body' => 'Allowed after thirty seconds.']))->assertSessionHasNoErrors();
    }

    public function test_hourly_limit_is_configurable(): void
    {
        config(['comments.rate.per_hour' => 2, 'comments.rate.min_interval_seconds' => 1]);
        $this->trust();
        foreach (['One comment number one.', 'Two comment number two.'] as $body) {
            $this->post_($this->form(['body' => $body]))->assertSessionHasNoErrors();
            $this->travel(2)->seconds();
        }
        $this->post_($this->form(['body' => 'Three comment number three.']))->assertSessionHasErrors(['body'], null, 'comment');
    }

    public function test_duplicate_from_same_person_is_refused_and_copied_text_is_held(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'Exactly the same words.']))->assertSessionHasNoErrors();
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'exactly   the same WORDS!']))->assertSessionHasErrors(['body'], null, 'comment');

        $this->trust('bee@example.org');
        $this->post_($this->form(['body' => 'Exactly the same words.', 'email' => 'bee@example.org']), null, '203.0.113.20')->assertSessionHasNoErrors();
        $copy = $this->onlyNewComment();
        $this->assertSame('pending', $copy->status);
        $this->assertStringContainsString('duplicate', (string) $copy->held_reason);
    }

    public function test_comments_with_several_links_are_held(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'One source: https://example.org/a']))->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->onlyNewComment()->status);

        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'Buy at https://spam.example and www.spam2.example now']))->assertSessionHasNoErrors();
        $held = $this->onlyNewComment();
        $this->assertSame('pending', $held->status);
        $this->assertStringContainsString('links', (string) $held->held_reason);
    }

    public function test_blocked_words_are_refused_and_review_words_are_held(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'Contact the best spell caster today']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(1, Comment::count());

        $this->post_($this->form(['body' => 'Join my casino for free money']))->assertSessionHasNoErrors();
        $this->assertStringContainsString('review_words', (string) $this->onlyNewComment()->held_reason);
    }

    public function test_personal_data_is_held_for_moderation(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'Call me on 08031234567 about this']))->assertSessionHasNoErrors();
        $this->assertSame('pending', $this->onlyNewComment()->status);
        $this->assertStringContainsString('personal_data', (string) $this->onlyNewComment()->held_reason);
    }

    public function test_missing_or_wrong_browser_check_holds_instead_of_refusing(): void
    {
        $this->trust();
        $this->post_($this->form([], null, false))->assertSessionHasNoErrors();
        $held = $this->onlyNewComment();
        $this->assertSame('pending', $held->status);
        $this->assertSame('no_pow', $held->held_reason);

        $this->travel(40)->seconds();
        $data = $this->form(['body' => 'Another comment with a wrong answer.']);
        $this->post_(array_merge($data, ['pow' => $this->wrongAnswer($data['form_token'])]))->assertSessionHasNoErrors();
        $this->assertSame('no_pow', $this->onlyNewComment()->held_reason);

        config(['comments.pow.enabled' => false]);
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'Check switched off by the owner.'], null, false))->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->onlyNewComment()->status);
    }

    public function test_proof_of_work_verification(): void
    {
        $token = $this->guard()->issueToken($this->story);
        $this->assertTrue($this->guard()->verifyPow($token, $this->solve($token)));
        $this->assertFalse($this->guard()->verifyPow($token, 'abc'));
        $this->assertFalse($this->guard()->verifyPow($token, null));
        $this->assertFalse($this->guard()->verifyPow($token, '1234567890123'));
    }

    public function test_banned_email_or_network_cannot_comment(): void
    {
        CommentBan::create(['type' => 'email', 'value_hash' => $this->guard()->emailHash('ada@example.org')]);
        $this->post_($this->form())->assertSessionHasErrors(['body'], null, 'comment');

        CommentBan::query()->delete();
        CommentBan::create(['type' => 'ip', 'value_hash' => $this->guard()->ipHash('198.51.100.7')]);
        $this->post_($this->form(['email' => 'new@example.org']))->assertSessionHasErrors(['body'], null, 'comment');

        // An expired ban no longer applies.
        CommentBan::query()->update(['expires_at' => now()->subMinute()]);
        $this->post_($this->form(['email' => 'new@example.org']))->assertSessionHasNoErrors();
        $this->assertSame(1, Comment::count());
    }

    public function test_ipv6_addresses_are_grouped_by_network(): void
    {
        $this->assertSame($this->guard()->ipHash('2001:db8:1:2::1'), $this->guard()->ipHash('2001:db8:1:2:ffff::9'));
        $this->assertNotSame($this->guard()->ipHash('2001:db8:1:2::1'), $this->guard()->ipHash('2001:db8:1:3::1'));
    }

    public function test_optional_turnstile_is_off_by_default_and_holds_on_failure_when_switched_on(): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);
        $this->trust();
        $this->post_($this->form())->assertSessionHasNoErrors();
        Http::assertNothingSent();
        $this->get($this->story->url())->assertDontSee('challenges.cloudflare.com');
        $this->assertStringNotContainsString('challenges.cloudflare.com', (string) $this->get('/')->headers->get('Content-Security-Policy'));

        config(['comments.turnstile' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret']]);
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'With Turnstile switched on.', 'cf-turnstile-response' => 'x']))->assertSessionHasNoErrors();
        $this->assertStringContainsString('turnstile', (string) $this->onlyNewComment()->held_reason);
        Http::assertSent(fn ($request) => $request['secret'] === 'secret' && $request['response'] === 'x');
        $this->assertStringContainsString('https://challenges.cloudflare.com', (string) $this->get('/')->headers->get('Content-Security-Policy'));
    }

    // ------------------------------------------------------------------ availability and closing

    public function test_comments_need_the_site_switch_and_the_article_switch(): void
    {
        Setting::put('features.comments', false);
        $this->post_($this->form())->assertNotFound();
        $this->get($this->story->url())->assertDontSee('Reader comments');

        Setting::put('features.comments', true);
        $closedStory = $this->published($this->staff(), null, ['comments_enabled' => false]);
        $this->post_($this->form([], $closedStory), $closedStory)->assertNotFound();
    }

    public function test_closed_thread_shows_comments_but_accepts_no_new_ones(): void
    {
        Comment::create(['article_id' => $this->story->id, 'display_name' => 'Kemi', 'body' => 'Visible before closing', 'status' => 'approved']);
        CommentThread::create(['article_id' => $this->story->id, 'closed_at' => now()]);

        $this->get($this->story->url())->assertSee('Visible before closing')->assertSee('Comments on this story are closed.')->assertDontSee('name="form_token"', false);
        $this->trust();
        $this->post_($this->form())->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(2, Comment::count());
    }

    public function test_threads_can_close_automatically_after_a_configured_age(): void
    {
        config(['comments.close_after_days' => 14]);
        $old = $this->published($this->staff(), null, ['comments_enabled' => true, 'first_published_at' => now()->subDays(20), 'publish_at' => now()->subDays(20)]);
        $this->assertTrue(CommentThread::isClosed($old));
        $this->assertFalse(CommentThread::isClosed($this->story));
    }

    public function test_editor_and_moderator_can_close_and_reopen_but_journalist_cannot(): void
    {
        $this->signIn($this->staff(Role::Author))->put('/admin/articles/'.$this->story->id.'/comments', ['closed' => 1])->assertForbidden();

        $moderator = $this->staff(Role::Moderator);
        $this->signIn($moderator)->put('/admin/articles/'.$this->story->id.'/comments', ['closed' => 1])->assertRedirect();
        $this->assertTrue(CommentThread::isClosed($this->story));
        $this->assertTrue(AuditLog::query()->where('event', 'comment.thread_closed')->exists());

        $this->signIn($this->staff(Role::Editor))->put('/admin/articles/'.$this->story->id.'/comments', ['closed' => 0])->assertRedirect();
        $this->assertFalse(CommentThread::isClosed($this->story));
        $this->assertTrue(AuditLog::query()->where('event', 'comment.thread_reopened')->exists());
    }

    // ------------------------------------------------------------------ reports

    public function test_reports_are_one_per_reader_and_hide_the_comment_at_the_threshold(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'Troll', 'body' => 'Rude words here', 'status' => 'approved']);
        $report = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/comments/'.$comment->id.'/report', ['reason' => 'abuse']);

        $report('192.0.2.1')->assertSessionHas('comment');
        $report('192.0.2.1')->assertSessionHas('comment'); // same reader again: not counted twice
        $this->assertSame(1, $comment->fresh()->report_count);
        $report('192.0.2.2');
        $this->assertSame('approved', $comment->fresh()->status);
        $report('192.0.2.3');

        $comment->refresh();
        $this->assertSame(3, $comment->report_count);
        $this->assertSame('pending', $comment->status);
        $this->assertSame('reported', $comment->held_reason);
        $this->get($this->story->url())->assertDontSee('Rude words here');
        $this->assertSame(3, CommentReport::count());

        // Invalid reason, honeypot, and reports on comments that are not published.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.9'])->post('/comments/'.$comment->id.'/report', ['reason' => 'abuse'])->assertNotFound();
        $other = Comment::create(['article_id' => $this->story->id, 'display_name' => 'Fine', 'body' => 'Fine words', 'status' => 'approved']);
        $this->post('/comments/'.$other->id.'/report', ['reason' => 'bogus'])->assertSessionHasErrors(['reason'], null, 'report');
        $this->post('/comments/'.$other->id.'/report', ['reason' => 'spam', 'website' => 'x'])->assertSessionHas('comment');
        $this->assertSame(0, $other->reports()->count());
    }

    // ------------------------------------------------------------------ moderation screen

    public function test_moderation_queue_shows_reasons_and_history_but_no_addresses(): void
    {
        $this->post_($this->form(['body' => 'Waiting comment with www.a.example and www.b.example']));
        $moderator = $this->staff(Role::Moderator);

        $this->signIn($moderator)->get('/admin/comments')->assertOk()
            ->assertSee('Waiting comment')->assertSee('First comment from this email address')->assertSee('Contains several links')
            ->assertSee('this commenter: 0 published')->assertDontSee('ada@example.org')->assertDontSee('198.51.100.7');
        foreach (['reported', 'approved', 'rejected', 'bans'] as $tab) {
            $this->signIn($moderator)->get('/admin/comments?status='.$tab)->assertOk();
        }
    }

    public function test_approving_publishes_trusts_the_commenter_and_is_audited(): void
    {
        $this->post_($this->form());
        $comment = $this->onlyNewComment();
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'approved'])->assertRedirect();
        $this->assertSame('approved', $comment->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('event', 'comment.approved')->exists());
        $this->get($this->story->url())->assertSee('A thoughtful point about the budget.');

        // Their next comment appears at once.
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'My second comment, now trusted.']));
        $this->assertSame('approved', $this->onlyNewComment()->status);
    }

    public function test_reject_hide_and_dismiss_reports(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'X', 'body' => 'Reported but fine', 'status' => 'pending', 'held_reason' => 'reported', 'report_count' => 3]);
        CommentReport::create(['comment_id' => $comment->id, 'reason' => 'abuse', 'reporter_hash' => str_repeat('a', 64)]);
        $moderator = $this->staff(Role::Moderator);

        $this->signIn($moderator)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'approved']);
        $comment->refresh();
        $this->assertSame(['approved', 0, null], [$comment->status, $comment->report_count, $comment->held_reason]);
        $this->assertNotNull(CommentReport::first()->reviewed_at);

        $this->signIn($moderator)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'pending']);
        $this->assertSame(['pending', 'manual'], [$comment->fresh()->status, $comment->fresh()->held_reason]);
        $this->signIn($moderator)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'rejected']);
        $this->assertSame('rejected', $comment->fresh()->status);
        $this->signIn($moderator)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'deleted'])->assertSessionHasErrors('decision');
        $this->assertSame(3, AuditLog::query()->where('event', 'like', 'comment.%')->count());
    }

    public function test_delete_needs_confirmation_removes_replies_and_is_audited(): void
    {
        $parent = Comment::create(['article_id' => $this->story->id, 'display_name' => 'P', 'body' => 'Parent text', 'status' => 'approved']);
        Comment::create(['article_id' => $this->story->id, 'parent_id' => $parent->id, 'display_name' => 'R', 'body' => 'Reply text', 'status' => 'approved']);
        $moderator = $this->staff(Role::Moderator);

        $this->signIn($moderator)->delete('/admin/comments/'.$parent->id)->assertSessionHasErrors('confirm');
        $this->assertSame(2, Comment::count());
        $this->signIn($moderator)->delete('/admin/comments/'.$parent->id, ['confirm' => 1])->assertSessionHas('message');
        $this->assertSame(0, Comment::count());
        $log = AuditLog::query()->where('event', 'comment.deleted')->firstOrFail();
        $this->assertEquals(1, $log->context['replies_deleted']);
    }

    public function test_ban_by_email_or_network_rejects_and_blocks_new_comments_and_can_be_lifted(): void
    {
        $this->post_($this->form(['body' => 'First spam comment here.']));
        $first = $this->onlyNewComment();
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'Second spam comment here.']));
        $moderator = $this->staff(Role::Moderator);

        $this->signIn($moderator)->post('/admin/comments/'.$first->id.'/ban', ['type' => 'email', 'days' => 30, 'reason' => 'spam', 'reject_all' => 1])->assertSessionHas('message');
        $this->assertSame(2, Comment::query()->where('status', 'rejected')->count());
        $ban = CommentBan::query()->firstOrFail();
        $this->assertSame('email', $ban->type);
        $this->assertTrue($ban->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $this->assertTrue(AuditLog::query()->where('event', 'comment.banned')->exists());

        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => 'Trying again after the ban.']), null, '203.0.113.50')->assertSessionHasErrors(['body'], null, 'comment');

        $this->signIn($moderator)->post('/admin/comments/'.$first->id.'/ban', ['type' => 'ip', 'days' => ''])->assertSessionHas('message');
        $this->assertNull(CommentBan::query()->where('type', 'ip')->firstOrFail()->expires_at);
        $this->signIn($moderator)->get('/admin/comments?status=bans')->assertOk()->assertSee('permanent');

        $this->signIn($moderator)->delete('/admin/comment-bans/'.$ban->id)->assertSessionHas('message');
        $this->assertSame(1, CommentBan::count());
        $this->assertTrue(AuditLog::query()->where('event', 'comment.ban_lifted')->exists());
    }

    public function test_only_comment_moderators_reach_the_moderation_actions(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'X', 'body' => 'Some text', 'status' => 'pending', 'email_hash' => str_repeat('b', 64)]);
        foreach ([Role::Author, Role::CommercialManager, Role::Analyst, Role::FactChecker] as $role) {
            $user = $this->staff($role);
            $this->signIn($user)->get('/admin/comments')->assertForbidden();
            $this->signIn($user)->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'approved'])->assertForbidden();
            $this->signIn($user)->delete('/admin/comments/'.$comment->id, ['confirm' => 1])->assertForbidden();
            $this->signIn($user)->post('/admin/comments/'.$comment->id.'/ban', ['type' => 'email'])->assertForbidden();
        }
        $this->assertSame('pending', $comment->fresh()->status);
        $this->assertTrue(Role::Moderator->can('comments.close'));
        $this->assertFalse(Role::SectionEditor->can('comments.moderate'));
    }

    public function test_article_editor_shows_the_close_control_to_editors(): void
    {
        $editor = $this->staff(Role::Editor);
        $this->signIn($editor)->get('/admin/articles/'.$this->story->id.'/edit')->assertOk()->assertSee('Close comments (keep existing ones visible)');
    }

    // ------------------------------------------------------------------ retention

    public function test_retention_removes_old_network_codes_and_expired_bans(): void
    {
        $old = Comment::create(['article_id' => $this->story->id, 'display_name' => 'O', 'body' => 'Old one', 'status' => 'approved', 'ip_hash' => str_repeat('c', 64), 'email_hash' => str_repeat('d', 64)]);
        $old->forceFill(['created_at' => now()->subDays(91)])->save();
        $new = Comment::create(['article_id' => $this->story->id, 'display_name' => 'N', 'body' => 'New one', 'status' => 'approved', 'ip_hash' => str_repeat('e', 64)]);
        CommentBan::create(['type' => 'ip', 'value_hash' => str_repeat('f', 64), 'expires_at' => now()->subDay()]);
        CommentBan::create(['type' => 'email', 'value_hash' => str_repeat('1', 64)]);

        $this->assertSame(['comments' => 1, 'reports' => 0, 'bans' => 1], CommentRetention::prune());
        $this->assertNull($old->fresh()->ip_hash);
        $this->assertSame(str_repeat('d', 64), $old->fresh()->email_hash);
        $this->assertNotNull($new->fresh()->ip_hash);
        $this->assertSame(1, CommentBan::count());
        $this->artisan('comments:prune')->assertSuccessful();
    }

    public function test_migration_rolls_back_and_reapplies_keeping_existing_comments(): void
    {
        Comment::create(['article_id' => $this->story->id, 'display_name' => 'Kept', 'body' => 'Survives a rollback', 'status' => 'approved']);
        $migration = require database_path('migrations/2026_12_11_000100_reader_comments.php');

        $migration->down();
        $this->assertFalse(\Schema::hasColumn('comments', 'email_hash'));
        $this->assertFalse(\Schema::hasTable('comment_bans'));
        $this->assertSame(1, \DB::table('comments')->count());

        $migration->up();
        $this->assertTrue(\Schema::hasColumn('comments', 'parent_id'));
        $this->assertTrue(\Schema::hasTable('comment_threads'));
        $this->assertSame('Survives a rollback', Comment::firstOrFail()->body);
    }

    public function test_form_renders_with_token_browser_check_and_accessible_labels(): void
    {
        $html = $this->get($this->story->url())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="form_token" value="'.$this->story->id.'\.\d+\.[0-9a-f]{24}\.[0-9a-f]{64}"/', $html);
        $this->assertStringContainsString('data-pow-bits="14"', $html);
        $this->assertStringContainsString('assets/comments.js', $html);
        $this->assertStringContainsString('autocomplete="email"', $html);
        $this->assertStringContainsString('never shown or shared', $html);
        $this->assertStringNotContainsString('<script>', $html); // no inline scripts (CSP script-src 'self')
    }
}
