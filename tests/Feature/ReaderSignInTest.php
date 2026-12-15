<?php

namespace Tests\Feature;

use App\Mail\ReaderCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReaderSignInTest extends TestCase
{
    use RefreshDatabase;
    use CommentTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->setUpCommentStory();
    }

    private function requestCode(): string
    {
        $this->post('/reader/code', ['address' => 'reader@example.org', 'story' => $this->story->slug])
            ->assertRedirect()->assertSessionHas('reader_challenge');
        Mail::assertSent(ReaderCode::class, fn ($mail) => $mail->hasTo('reader@example.org'));

        return Mail::sent(ReaderCode::class)->last()->code;
    }

    public function test_new_reader_can_return_to_the_story_post_and_sign_out_without_a_staff_login(): void
    {
        config(['site.page_cache' => true]);
        $this->get('/reader')->assertOk()->assertSee('Sign in or join free');
        $this->get($this->story->url())->assertOk()->assertSee('comment as a guest');
        $code = $this->requestCode();
        $this->get('/reader')->assertSee('Check your email')->assertDontSee($code);
        $this->post('/reader/verify', ['code' => $code])->assertRedirect($this->story->url().'#comments');
        $this->assertGuest();
        $this->get($this->story->url())->assertHeader('X-Page-Cache', 'bypass')
            ->assertSee('Signed in as a reader')->assertDontSee('reader@example.org');
        $data = $this->form();
        unset($data['email']);
        $this->post_($data)->assertSessionHas('comment');
        $comment = $this->onlyNewComment();
        $this->assertSame('pending', $comment->status);
        $this->assertSame($this->guard()->emailHash('reader@example.org'), $comment->email_hash);
        $this->get('/reader')->assertSee('Ada');
        $this->post('/reader/logout')->assertSessionMissing('reader_hash')->assertSessionMissing('reader_name');
        $this->get($this->story->url())->assertDontSee('Signed in as a reader');
        $this->post('/reader/verify', ['code' => $code])->assertSessionMissing('reader_hash');
        $this->travel(2)->minutes();
        $this->post('/reader/verify', ['code' => $this->requestCode()])->assertSessionHas('reader_name', 'Ada');
        $this->assertDatabaseCount('reader_profiles', 1);
    }

    public function test_invalid_or_expired_codes_do_not_create_profiles(): void
    {
        $code = $this->requestCode();
        $this->post('/reader/verify', ['code' => '00000000'])->assertSessionMissing('reader_hash');
        $this->travel(11)->minutes();
        $this->post('/reader/verify', ['code' => $code])->assertSessionMissing('reader_hash');
        $this->assertDatabaseCount('reader_profiles', 0);
    }

    public function test_five_wrong_attempts_exhaust_the_code(): void
    {
        $code = $this->requestCode();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/reader/verify', ['code' => '00000000'])->assertSessionMissing('reader_hash');
        }
        $this->post('/reader/verify', ['code' => $code])
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSessionMissing('reader_hash')->assertSessionMissing('reader_challenge');
        $this->assertDatabaseCount('reader_profiles', 0);
    }

    public function test_rate_limits_and_rejects_external_return_targets(): void
    {
        $this->post('/reader/code', ['address' => 'reader@example.org', 'story' => '//example.org'])
            ->assertSessionHasErrors(['story'], null, 'reader');
        Mail::assertNothingSent();
        $this->requestCode();
        $this->post('/reader/code', ['address' => 'reader@example.org']);
        Mail::assertSent(ReaderCode::class, 1);
    }

    public function test_signed_in_comments_cannot_change_identity_with_submitted_email(): void
    {
        $code = $this->requestCode();
        $this->post('/reader/verify', ['code' => $code]);
        $this->post_($this->form(['email' => 'other@example.org']))->assertSessionHas('comment');
        $this->assertSame($this->guard()->emailHash('reader@example.org'), $this->onlyNewComment()->email_hash);
    }
}
