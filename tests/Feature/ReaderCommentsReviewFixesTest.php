<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentReport;
use App\Models\CommentThread;
use App\Support\CommentText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * One test (or more) per finding of the independent review of the reader-comments branch (NM-REV comments, 20 kept
 * findings). The finding numbers refer to comments-review-kept.json.
 */
class ReaderCommentsReviewFixesTest extends TestCase
{
    use CommentTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCommentStory();
    }

    // F1, F10: invisible format characters and look-alike forms no longer get past the lists and checks.
    public function test_invisible_and_compatibility_characters_do_not_evade_word_lists_links_or_phone_check(): void
    {
        $this->assertSame('spellcaster', CommentText::clean("spell\u{2060}caster"));
        $this->assertSame('casino', CommentText::clean("cas\u{00AD}ino"));
        $this->assertSame('whatsapp', CommentText::clean("whats\u{034F}app"));
        $this->assertSame("Family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}", CommentText::clean("Family \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}"));
        $this->assertSame(1, CommentText::linkCount(CommentText::forChecks("evil\u{00AD}.com")));
        $this->assertTrue(CommentText::looksLikePersonalData(CommentText::forChecks("080\u{2060}31234567")));

        $this->trust();
        foreach (["Contact the best spell\u{2060}caster today", "A real love\u{200C}spell works", "Buy via\u{00AD}gra here", "Buy \u{FF56}\u{FF49}\u{FF41}\u{FF47}\u{FF52}\u{FF41} now"] as $body) {
            $this->post_($this->form(['body' => $body]))->assertSessionHasErrors(['body'], null, 'comment');
        }
        $this->assertSame(1, Comment::count());

        $this->post_($this->form(['body' => "Join my cas\u{00AD}ino for free money"]))->assertSessionHasNoErrors();
        $this->assertStringContainsString('review_words', (string) $this->onlyNewComment()->held_reason);
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => "Call me on 080\u{2060}31234567 about this"]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('personal_data', (string) $this->onlyNewComment()->held_reason);
    }

    // F2: the display-name rule runs on the cleaned name.
    public function test_display_name_rule_applies_after_cleaning(): void
    {
        foreach (["www\u{200B}.evil-shop.com", "https\u{FEFF}://x.example", "me\u{2060}@mail.example", "evil-shop\u{00AD}.com"] as $name) {
            $this->post_($this->form(['display_name' => $name]))->assertSessionHasErrors(['display_name'], null, 'comment');
        }
        $this->assertSame(0, Comment::count());
    }

    // F3: an array in ?reply no longer causes a server error.
    public function test_array_reply_parameter_is_ignored(): void
    {
        $this->get($this->story->url().'?reply[]=1')->assertOk();
        $this->get($this->story->url().'?comments[]=oldest&cpage[]=2')->assertOk();
    }

    // F4: a banned email (or network) gets the same answer as any held comment, and trust needs the same name too.
    public function test_bans_are_not_revealed_and_trust_needs_the_same_display_name(): void
    {
        $held = $this->post_($this->form(['email' => 'new@example.org']))->getSession()->get('comment');
        Comment::query()->delete();

        CommentBan::create(['type' => 'email', 'value_hash' => $this->guard()->emailHash('victim@example.org')]);
        $this->travel(40)->seconds();
        $response = $this->post_($this->form(['email' => 'victim@example.org']), null, '203.0.113.30')->assertSessionHasNoErrors();
        $this->assertSame($held, $response->getSession()->get('comment'));
        $this->assertSame(0, Comment::count());

        // Knowing someone's email is not enough to post without moderation: the display name must match too.
        $this->trust('known@example.org', 'Kemi');
        $this->post_($this->form(['email' => 'known@example.org', 'display_name' => 'Someone else']), null, '203.0.113.31');
        $this->assertSame('first_comment', $this->onlyNewComment()->held_reason);
        $this->travel(40)->seconds();
        $this->post_($this->form(['email' => 'known@example.org', 'display_name' => 'kemi', 'body' => 'Second comment by Kemi.']), null, '203.0.113.31');
        $this->assertSame('approved', $this->onlyNewComment()->status);
        // Case is ignored for names outside A-Z too.
        $this->trust('ola@example.org', 'Ọlá');
        $this->post_($this->form(['email' => 'ola@example.org', 'display_name' => 'ọlá', 'body' => 'A comment by Ola.']), null, '203.0.113.32');
        $this->assertSame('approved', $this->onlyNewComment()->status);
    }

    // F5, F7: the limit is reserved atomically before the work, so a request still in flight already counts.
    public function test_rate_limit_is_reserved_before_the_comment_is_stored(): void
    {
        $this->trust();
        // Request A has passed the limit and is still running (no comment stored yet) when request B arrives.
        $this->assertSame(['wait' => 0, 'hold' => false], $this->guard()->reserve($this->guard()->emailHash('ada@example.org'), $this->guard()->ipHash('198.51.100.7')));
        $this->post_($this->form(['body' => 'Request B in the same moment.']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(1, Comment::count());
    }

    public function test_counting_waits_for_the_lock_and_refuses_rather_than_skipping_the_count(): void
    {
        $this->trust();
        // Another request is updating the counters right now and does not finish in time. (The test clock is
        // frozen, so waiting moves it forward instead of sleeping.)
        Sleep::fake(syncWithCarbon: true);
        $lock = Cache::lock('comments:limits', 30);
        $this->assertTrue($lock->get());
        $this->post_($this->form(['body' => 'Arrives while the counters are locked.']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(1, Comment::count());
        $lock->release();
        $this->post_($this->form(['body' => 'Arrives after the lock is released.']))->assertSessionHasNoErrors();
        $this->assertSame(2, Comment::count());
    }

    public function test_reservation_also_holds_on_the_file_cache_used_in_production(): void
    {
        $dir = storage_path('framework/testing/comment-cache-'.bin2hex(random_bytes(4)));
        config(['cache.default' => 'file', 'cache.stores.file.path' => $dir, 'cache.stores.file.lock_path' => $dir]);
        Cache::forgetDriver('file');
        try {
            $email = $this->guard()->emailHash('ada@example.org');
            $ip = $this->guard()->ipHash('198.51.100.7');
            $this->assertSame(0, $this->guard()->reserve($email, $ip)['wait']);
            $this->assertGreaterThan(0, $this->guard()->reserve($email, $ip)['wait']);
            $this->assertTrue($this->guard()->claimBody($email, str_repeat('a', 64)));
            $this->assertFalse($this->guard()->claimBody($email, str_repeat('a', 64)));
        } finally {
            Cache::store('file')->flush();
            File::deleteDirectory($dir);
        }
    }

    public function test_the_same_text_is_claimed_atomically(): void
    {
        $this->trust();
        // Request A with the same words is in flight (claimed, not stored yet). Request B is answered like any
        // second send moments later (second review, finding 1: claims count as recent sends) and stores nothing.
        $this->assertTrue($this->guard()->claimBody($this->guard()->emailHash('ada@example.org'), CommentText::fingerprint('Exactly these words.')));
        $this->post_($this->form(['body' => 'Exactly these words.']))->assertSessionHasNoErrors()
            ->assertSessionHas('comment', 'Thank you. We already have this comment.');
        $this->assertSame(1, Comment::count());
    }

    // F6: an array Turnstile answer is a failed check (held), not a server error.
    public function test_array_turnstile_response_is_held_not_a_server_error(): void
    {
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
        config(['comments.turnstile' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret']]);
        $this->trust();
        $this->post_($this->form(['cf-turnstile-response' => ['x']]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('turnstile', (string) $this->onlyNewComment()->held_reason);
        Http::assertNothingSent();
    }

    // F8: reports need the page token; a /48 network counts once; without the browser check a report does not count;
    // the automatic hiding is audited without storing the reporter's address.
    public function test_reports_need_a_token_count_once_per_wide_network_and_auto_hide_is_audited(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'Target', 'body' => 'A fair opinion', 'status' => 'approved']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->post('/comments/'.$comment->id.'/report', ['reason' => 'abuse']);
        $this->assertSame(0, CommentReport::count());

        // One person with many /64s inside one /48.
        foreach (['2001:db8:aa:1::1', '2001:db8:aa:2::1', '2001:db8:aa:3::1', '2001:db8:aa:ff::1'] as $ip) {
            $this->report($comment, $ip);
        }
        $this->assertSame(1, CommentReport::count());
        $this->assertSame('approved', $comment->fresh()->status);

        // Two more networks without the browser check: stored for moderators, but they do not hide the comment.
        // (Different IPv4 /24 networks: neighbouring addresses count as one reporter, second review finding 3.)
        $this->report($comment, '192.0.2.2', [], false);
        $this->report($comment, '198.51.100.3', [], false);
        $this->assertSame('approved', $comment->fresh()->status);
        $this->assertSame(3, $comment->fresh()->report_count);

        $this->report($comment, '203.0.113.4');
        $this->report($comment, '192.0.3.5');
        $comment->refresh();
        $this->assertSame(['pending', 'reported'], [$comment->status, $comment->held_reason]);
        $log = AuditLog::query()->where('event', 'comment.auto_hidden')->firstOrFail();
        $this->assertNull($log->ip);
        $this->assertNull($log->user_id);
    }

    public function test_one_network_cannot_hide_many_comments_in_a_day(): void
    {
        config(['comments.report_daily_per_network' => 2]);
        $comments = collect(range(1, 3))->map(fn ($i) => Comment::create(['article_id' => $this->story->id, 'display_name' => 'C'.$i, 'body' => 'Comment '.$i, 'status' => 'approved']));
        foreach ($comments as $comment) {
            $this->report($comment, '2001:db8:bb:1::1');
        }
        $this->assertSame([true, true, false], CommentReport::query()->orderBy('id')->pluck('counted')->map(fn ($v) => (bool) $v)->all());
    }

    // F9: a flood from one wide network, or a full queue, is stopped.
    public function test_held_comments_per_wide_network_are_capped(): void
    {
        config(['comments.queue.per_network_hour' => 2]);
        foreach (['2001:db8:cc:1::1', '2001:db8:cc:2::1'] as $i => $ip) {
            $this->post_($this->form(['email' => "rot$i@example.org", 'body' => "Rotating spam number $i here"]), null, $ip)->assertSessionHasNoErrors();
        }
        $this->post_($this->form(['email' => 'rot9@example.org', 'body' => 'Rotating spam number nine']), null, '2001:db8:cc:3::1')->assertSessionHasErrors(['body'], null, 'comment');
        $this->assertSame(2, Comment::count());
        // Another network is not affected.
        $this->post_($this->form(['email' => 'other@example.org', 'body' => 'An ordinary new reader']), null, '2001:db8:dd:1::1')->assertSessionHasNoErrors();
    }

    public function test_a_full_moderation_queue_pauses_new_commenters_only(): void
    {
        config(['comments.queue.strict_threshold' => 2]);
        foreach ([1, 2] as $i) {
            Comment::create(['article_id' => $this->story->id, 'display_name' => 'Q'.$i, 'body' => 'Waiting '.$i, 'status' => 'pending']);
        }
        $this->post_($this->form(['email' => 'brand-new@example.org']))->assertSessionHasErrors(['body'], null, 'comment');
        $this->trust();
        $this->post_($this->form(['body' => 'A trusted reader still gets through.']), null, '203.0.113.40')->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->onlyNewComment()->status);
    }

    // F11, F18: readers behind one shared address are not refused because of each other.
    public function test_shared_address_readers_are_not_refused_for_each_others_comments(): void
    {
        $this->trust('a@example.org', 'Ada');
        $this->trust('b@example.org', 'Bola');
        $this->post_($this->form(['email' => 'a@example.org', 'body' => 'Well said!']))->assertSessionHasNoErrors();
        // Reader B, same carrier address, a few seconds later, the same common phrase: held, not refused.
        $this->post_($this->form(['email' => 'b@example.org', 'display_name' => 'Bola', 'body' => 'Well said.']))->assertSessionHasNoErrors();
        $copy = $this->onlyNewComment();
        $this->assertSame('pending', $copy->status);
        $this->assertStringContainsString('duplicate', (string) $copy->held_reason);
    }

    public function test_busy_shared_address_holds_first_and_refuses_only_far_above_the_limit(): void
    {
        config(['comments.rate.network_per_hour' => 1, 'comments.rate.network_max_per_hour' => 2]);
        foreach (['a' => 'Ada', 'b' => 'Bola', 'c' => 'Chi'] as $key => $name) {
            $this->trust("$key@example.org", $name);
        }
        $this->post_($this->form(['email' => 'a@example.org', 'body' => 'First reader on this address']))->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->onlyNewComment()->status);
        $this->post_($this->form(['email' => 'b@example.org', 'display_name' => 'Bola', 'body' => 'Second reader on this address']))->assertSessionHasNoErrors();
        $this->assertSame('busy_network', $this->onlyNewComment()->held_reason);
        $this->post_($this->form(['email' => 'c@example.org', 'display_name' => 'Chi', 'body' => 'Third reader on this address']))->assertSessionHasErrors(['body'], null, 'comment');
    }

    // F18: the comment routes no longer share the 5-a-minute per-address limit of the other public forms.
    public function test_comment_routes_are_not_capped_at_five_a_minute_per_address(): void
    {
        foreach (range(1, 8) as $i) {
            $this->post_($this->form(['email' => "reader$i@example.org", 'display_name' => "Reader $i", 'body' => "Comment number $i from a shared address"]))
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(8, Comment::count());
    }

    // F12: the server never asks for more work than the browser is willing to do.
    public function test_puzzle_difficulty_is_capped_to_what_the_browser_solves(): void
    {
        config(['comments.pow.bits' => 24]);
        $this->assertSame(20, $this->guard()->powBits());
        $this->get($this->story->url())->assertSee('data-pow-bits="20"', false);
        $this->assertStringContainsString('Math.pow(2, bits + 4)', file_get_contents(public_path('assets/comments.js')));
    }

    // F13: a refused reply comes back as a reply.
    public function test_refused_reply_keeps_its_parent(): void
    {
        $parent = Comment::create(['article_id' => $this->story->id, 'display_name' => 'Tunde', 'body' => 'Parent comment', 'status' => 'approved']);
        $data = $this->form(['parent_id' => $parent->id, 'body' => 'My reply']);
        $data['form_token'] = $this->guard()->issueToken($this->story); // too fast: refused

        $this->post_($data)->assertSessionHasErrors(['body'], null, 'comment');
        $page = $this->get($this->story->url())->assertOk();
        $page->assertSee('name="parent_id" value="'.$parent->id.'"', false)->assertSee('Replying to');
        $this->assertDoesNotMatchRegularExpression('/data-replying\s+hidden/', $page->getContent());
    }

    // F14: a second send of the same comment (double click) is not shown as an error.
    public function test_double_send_of_the_same_comment_is_acknowledged_not_an_error(): void
    {
        $this->trust();
        $this->post_($this->form(['body' => 'Sent twice by a double click.']))->assertSessionHasNoErrors();
        $this->post_($this->form(['body' => 'Sent twice by a double click.']))->assertSessionHasNoErrors()->assertSessionHas('comment');
        $this->assertSame(2, Comment::count());
        $js = file_get_contents(public_path('assets/comments.js'));
        $this->assertStringContainsString('submitButton.disabled = true', $js);
    }

    // F15: a network ban never rejects other readers' comments, and the audit entry lists what changed.
    public function test_network_ban_rejects_only_the_banned_persons_comments_and_records_them(): void
    {
        $guard = $this->guard();
        $ip = $guard->ipHash('198.51.100.7');
        $spam = Comment::create(['article_id' => $this->story->id, 'display_name' => 'S', 'body' => 'Spam one', 'status' => 'pending', 'email_hash' => $guard->emailHash('s@example.org'), 'ip_hash' => $ip]);
        $spam2 = Comment::create(['article_id' => $this->story->id, 'display_name' => 'S', 'body' => 'Spam two', 'status' => 'approved', 'email_hash' => $guard->emailHash('s@example.org'), 'ip_hash' => $ip]);
        $neighbour = Comment::create(['article_id' => $this->story->id, 'display_name' => 'N', 'body' => 'Innocent neighbour', 'status' => 'approved', 'email_hash' => $guard->emailHash('n@example.org'), 'ip_hash' => $ip]);

        $this->signIn($this->staff(Role::Moderator))->post('/admin/comments/'.$spam->id.'/ban', ['type' => 'ip', 'days' => 1, 'reject_all' => 1])->assertSessionHas('message');
        $this->assertSame('rejected', $spam2->fresh()->status);
        $this->assertSame('approved', $neighbour->fresh()->status);
        $context = AuditLog::query()->where('event', 'comment.banned')->firstOrFail()->context;
        $this->assertEquals([$spam->id => 'pending', $spam2->id => 'approved'], $context['rejected']);
    }

    // F16: banning clears the comment's reports, so it leaves the Reported list.
    public function test_ban_clears_reports(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'R', 'body' => 'Reported', 'status' => 'pending', 'held_reason' => 'reported', 'report_count' => 3, 'email_hash' => str_repeat('e', 64)]);
        CommentReport::create(['comment_id' => $comment->id, 'reason' => 'abuse', 'reporter_hash' => str_repeat('r', 64)]);
        $this->signIn($this->staff(Role::Moderator))->post('/admin/comments/'.$comment->id.'/ban', ['type' => 'email', 'days' => 7]);
        $this->assertSame(0, $comment->fresh()->report_count);
        $this->assertNotNull(CommentReport::first()->reviewed_at);
        $this->signIn($this->staff(Role::Moderator))->get('/admin/comments?status=reported')->assertSee('No comments in this list.');
    }

    // F17: emoji-only or punctuation-only comments do not all look like one duplicate.
    public function test_emoji_only_comments_have_their_own_fingerprints(): void
    {
        $this->assertNotSame(CommentText::fingerprint("\u{1F44D}\u{1F44D}\u{1F44D}\u{1F44D}\u{1F44D}"), CommentText::fingerprint("\u{1F525}\u{1F525}\u{1F525}\u{1F525}\u{1F525}"));
        $this->assertNotSame(CommentText::fingerprint('?????'), CommentText::fingerprint('!!!!!'));
        $this->assertSame(CommentText::fingerprint('Well said!'), CommentText::fingerprint('well  SAID.'));

        $this->trust();
        $this->post_($this->form(['body' => "\u{1F44D}\u{1F44D}\u{1F44D}\u{1F44D}\u{1F44D}"]))->assertSessionHasNoErrors();
        $this->travel(40)->seconds();
        $this->post_($this->form(['body' => "\u{1F525}\u{1F525}\u{1F525}\u{1F525}\u{1F525}"]))->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->onlyNewComment()->status);
    }

    // F19: a discussion closed by age shows as closed in the newsroom and can be reopened.
    public function test_age_closed_threads_show_closed_and_can_be_reopened(): void
    {
        config(['comments.close_after_days' => 14]);
        $old = $this->published($this->staff(), null, ['comments_enabled' => true, 'first_published_at' => now()->subDays(20), 'publish_at' => now()->subDays(20)]);
        Comment::create(['article_id' => $old->id, 'display_name' => 'W', 'body' => 'Waiting on an old story', 'status' => 'pending']);
        $editor = $this->staff(Role::Editor);

        $this->signIn($editor)->get('/admin/articles/'.$old->id.'/edit')->assertSee('Reopen comments');
        $this->signIn($editor)->get('/admin/comments')->assertSee('comments closed on this story');

        $this->signIn($editor)->put('/admin/articles/'.$old->id.'/comments', ['closed' => 0])->assertRedirect();
        $this->assertFalse(CommentThread::isClosed($old));
        $this->get($old->url())->assertSee('name="form_token"', false);

        $this->signIn($editor)->put('/admin/articles/'.$old->id.'/comments', ['closed' => 1]);
        $this->assertTrue(CommentThread::isClosed($old));
    }

    // F20: the privacy notice says what happens to network codes kept with a ban.
    public function test_privacy_notice_describes_ban_codes_accurately(): void
    {
        $text = file_get_contents(resource_path('content/pages/privacy.md'));
        $this->assertStringContainsString('A ban keeps its email or network code for as long as the ban lasts', $text);
        $this->assertStringContainsString('deleted automatically after 90 days', $text);
    }
}
