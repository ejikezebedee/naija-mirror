<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\CommentBan;
use App\Models\CommentReport;
use App\Services\Comments\CommentGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * One test (or more) per finding of the second review of the reader-comments branch (PR #35, review of 5802a86).
 */
class ReaderCommentsSecondReviewTest extends TestCase
{
    use CommentTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCommentStory();
    }

    /** The answers a sender sees: the message after the redirect and the "comment" error list. */
    private function answer($response): array
    {
        $session = $response->getSession();

        return [$session->get('comment'), $session->get('errors')?->getBag('comment')->all() ?? []];
    }

    // Finding 1: a quick repeat no longer tells a banned sender from anyone else, and nothing is stored for the ban.
    public function test_a_quick_repeat_gives_banned_and_other_senders_the_same_answers(): void
    {
        CommentBan::create(['type' => 'email', 'value_hash' => $this->guard()->emailHash('victim@example.org')]);
        $probe = function (string $email, string $ip): array {
            $first = $this->answer($this->post_($this->form(['email' => $email, 'display_name' => 'Probe']), null, $ip));
            $this->travel(5)->seconds();
            $second = $this->answer($this->post_($this->form(['email' => $email, 'display_name' => 'Probe']), null, $ip));
            $this->travel(3)->minutes();
            $third = $this->answer($this->post_($this->form(['email' => $email, 'display_name' => 'Probe']), null, $ip));

            return [$first, $second, $third];
        };

        $banned = $probe('victim@example.org', '198.51.100.20');
        $this->travel(2)->hours();
        $other = $probe('someone@example.org', '198.51.100.21');

        $this->assertSame($other, $banned);
        $this->assertSame('Thank you. We already have this comment.', $banned[1][0]);
        $this->assertSame(0, Comment::query()->where('email_hash', $this->guard()->emailHash('victim@example.org'))->count());
        $this->assertSame(1, Comment::query()->where('email_hash', $this->guard()->emailHash('someone@example.org'))->count());

        // The same holds for a network ban.
        CommentBan::create(['type' => 'network', 'value_hash' => $this->guard()->netHash('203.0.113.40')]);
        $this->travel(2)->hours();
        $this->assertSame($other, $probe('third@example.org', '203.0.113.40'));
        $this->assertSame(0, Comment::query()->where('email_hash', $this->guard()->emailHash('third@example.org'))->count());
    }

    // Finding 2: one network can no longer fill the queue and so pause commenting for every new reader.
    public function test_one_network_cannot_fill_the_queue_and_pause_new_commenters(): void
    {
        config(['comments.queue.strict_threshold' => 20]);
        for ($i = 1; $i <= 30; $i++) {
            $this->travel(61)->seconds();
            $this->post_($this->form(['email' => "spam$i@example.org", 'display_name' => "Name $i", 'body' => "Spam message number $i here"]), null, '198.51.100.99');
        }
        $this->assertSame(10, Comment::query()->where('status', 'pending')->where('net_hash', $this->guard()->netHash('198.51.100.99'))->count());
        $this->assertSessionErrorContains('Many comments from your network are waiting for a moderator');

        // A genuine new reader elsewhere is still accepted (held for a moderator, not refused).
        $this->travel(61)->seconds();
        $this->post_($this->form(['email' => 'reader@example.org', 'display_name' => 'Reader', 'body' => 'A genuine first comment.']), null, '192.0.2.50')
            ->assertSessionHasNoErrors();
        $genuine = $this->onlyNewComment();
        $this->assertSame('pending', $genuine->status);

        // Moderators clear the flood in one step; only that network's waiting comments are rejected, and it is audited.
        $flood = Comment::query()->where('net_hash', $this->guard()->netHash('198.51.100.99'))->firstOrFail();
        $moderator = $this->staff(Role::Moderator);
        $this->signIn($moderator)->get('/admin/comments')->assertOk()->assertSee('Reject all 10 waiting comments from this network');
        $this->signIn($moderator)->post('/admin/comments/'.$flood->id.'/reject-network-queue')->assertSessionHas('message', '10 waiting comment(s) from this network rejected.');
        $this->assertSame(10, Comment::query()->where('status', 'rejected')->count());
        $this->assertSame('pending', $genuine->fresh()->status);
        $this->assertSame(10, (int) AuditLog::query()->where('event', 'comment.network_queue_rejected')->firstOrFail()->context['comments_rejected']);

        // Other staff cannot use it.
        $this->signIn($this->staff(Role::Author))->post('/admin/comments/'.$flood->id.'/reject-network-queue')->assertForbidden();
    }

    private function assertSessionErrorContains(string $text): void
    {
        $errors = session('errors')?->getBag('comment')->all() ?? [];
        $this->assertTrue(collect($errors)->contains(fn ($e) => str_contains($e, $text)), 'Expected an error containing: '.$text);
    }

    // Finding 3: neighbouring addresses count as one reporter, one solved check gives one counted report, and a
    // comment a moderator has published is not hidden by reports again.
    public function test_reports_from_neighbouring_addresses_count_once(): void
    {
        $this->trust();
        $comment = Comment::query()->firstOrFail();
        foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $ip) {
            $this->report($comment, $ip);
        }
        $comment->refresh();
        $this->assertSame('approved', $comment->status);
        $this->assertSame(1, $comment->report_count);
    }

    public function test_one_solved_browser_check_counts_for_one_report_only(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'X', 'body' => 'Some words', 'status' => 'approved']);
        $form = $this->form();
        foreach (['192.0.2.1', '198.51.100.1', '203.0.113.1'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/comments/'.$comment->id.'/report', ['reason' => 'abuse', 'form_token' => $form['form_token'], 'pow' => $form['pow']]);
        }
        $this->assertSame('approved', $comment->fresh()->status);
        $this->assertSame([true, false, false], CommentReport::query()->orderBy('id')->pluck('counted')->all());
        $this->assertSame(3, $comment->fresh()->report_count);
    }

    public function test_a_comment_a_moderator_kept_is_not_hidden_by_new_reports(): void
    {
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'X', 'body' => 'Fair but unpopular', 'status' => 'approved']);
        foreach (['192.0.2.1', '198.51.100.1', '203.0.113.1'] as $ip) {
            $this->report($comment, $ip);
        }
        $this->assertSame('pending', $comment->fresh()->status);
        $this->signIn($this->staff(Role::Moderator))->post('/admin/comments/'.$comment->id.'/moderate', ['decision' => 'approved']);
        $this->assertSame('approved', $comment->fresh()->status);
        auth()->logout();

        // New networks (the earlier ones already reported it: one report per network per comment).
        foreach (['192.0.3.9', '198.51.101.9', '203.0.114.9'] as $ip) {
            $this->report($comment, $ip);
        }
        $comment->refresh();
        $this->assertSame('approved', $comment->status);
        $this->assertSame(3, $comment->report_count); // shown in the Reported list
        $this->get($this->story->url())->assertSee('Fair but unpopular');
    }

    public function test_ipv4_written_as_ipv6_is_not_one_shared_network(): void
    {
        $guard = $this->guard();
        $this->assertSame('203.0.113.5', CommentGuard::network('::ffff:203.0.113.5'));
        $this->assertSame($guard->ipHash('203.0.113.5'), $guard->ipHash('::ffff:203.0.113.5'));
        $this->assertNotSame($guard->ipHash('::ffff:203.0.113.5'), $guard->ipHash('::ffff:198.51.100.5'));
        $this->assertNotSame($guard->netHash('::ffff:203.0.113.5'), $guard->netHash('::ffff:198.51.100.5'));
        $this->assertSame($guard->reporterHash('192.0.2.1'), $guard->reporterHash('192.0.2.200'));
        $this->assertNotSame($guard->reporterHash('192.0.2.1'), $guard->reporterHash('192.0.3.1'));
        $this->assertSame($guard->reporterHash('2001:db8:bb:1::1'), $guard->reporterHash('2001:db8:bb:2::1'));
    }

    // Finding 5: the way back from the comment and report forms is not counted as another reading of the story.
    public function test_returning_from_the_comment_and_report_forms_does_not_count_as_a_view(): void
    {
        $views = fn () => (int) DB::table('article_views')->where('article_id', $this->story->id)->sum('views');
        $this->get($this->story->url())->assertOk();
        $this->assertSame(1, $views());

        $this->followingRedirects()->post_($this->form())->assertOk();
        $this->travel(40)->seconds();
        $this->followingRedirects()->post_($this->form(['body' => 'x']))->assertOk(); // too short: sent back
        $this->travel(40)->seconds();
        $this->followingRedirects()->post_($this->form(['website' => 'bot']))->assertOk(); // honeypot
        $comment = Comment::create(['article_id' => $this->story->id, 'display_name' => 'X', 'body' => 'Some words', 'status' => 'approved']);
        $form = $this->form();
        $this->followingRedirects()->post('/comments/'.$comment->id.'/report', ['reason' => 'abuse', 'form_token' => $form['form_token'], 'pow' => $form['pow']])->assertOk();
        $this->followingRedirects()->post('/comments/'.$comment->id.'/report', ['reason' => 'bogus'])->assertOk();
        $this->assertSame(1, $views());

        // A later ordinary visit counts again.
        $this->get($this->story->url())->assertOk();
        $this->assertSame(2, $views());
    }

    // Finding 6: the site-wide switch describes what happens (trusted commenters are published at once).
    public function test_the_settings_switch_describes_post_moderation_for_trusted_commenters(): void
    {
        $this->signIn($this->staff(Role::Owner))->get('/admin/settings')->assertOk()
            ->assertDontSee('Allow pre-moderated comments')
            ->assertSee('Allow reader comments on articles where editors enable them')
            ->assertSee('later comments from the same email address and display name appear at once');
    }

    // Findings 4, 8, 9, 10, 11: the privacy notice says what the code does.
    public function test_privacy_notice_matches_what_the_comment_and_statistics_code_does(): void
    {
        $text = (string) file_get_contents(resource_path('content/pages/privacy.md'));
        $this->assertStringNotContainsString('nobody here can read your email or network address', $text);
        $this->assertStringContainsString('anyone holding our secret key could check a guessed email or network address against them', $text);
        $this->assertStringContainsString('When you click an advert, our server counts the click', $text);
        $this->assertStringContainsString('a second code from your network address alone', $text);
        $this->assertStringContainsString('less than 3 seconds or more than 6 hours after the page was opened', $text);
        $this->assertStringContainsString('the display name contains a link or looks like an email address or phone number', $text);
        $this->assertStringContainsString('too many comments from your network are waiting or were held in the last hour', $text);
        $this->assertStringContainsString('only if your browser solved the puzzle', $text);
        $this->assertStringContainsString('unless a moderator has already checked and published it', $text);
        $this->assertStringContainsString('Short-lived counters for the limits, kept under the same codes', $text);
        $this->get('/privacy')->assertOk()->assertSee('could check a guessed email or network address');
    }

    // Finding 10: the route-level counters are kept under the keyed code, never under the address itself.
    public function test_route_rate_limit_counters_use_the_keyed_code_not_the_address(): void
    {
        $this->post_($this->form(), null, '198.51.100.9');
        $this->assertSame(0, RateLimiter::attempts(md5('comments'.'comments:198.51.100.9')));
        $this->assertSame(1, RateLimiter::attempts(md5('comments'.'comments:'.$this->guard()->ipHash('198.51.100.9'))));
    }
}
