<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Middleware\CacheAnonymousPages;
use App\Models\Comment;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Services\Editorial\ArticleWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Server-side page cache for readers who are not signed in (audit brief of 2026-12-13, P1 item 9;
 * App\Http\Middleware\CacheAnonymousPages). Proves it is used for anonymous public pages, and that admin pages,
 * previews, signed-in staff, readers with a one-time message, and pages that set cookies are never cached; that every
 * reader gets their own form tokens; and that an editorial change shows at once.
 */
class PageCacheTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = CacheAnonymousPages::HEADER;

    protected function setUp(): void
    {
        parent::setUp();
        // Off in the general test run (phpunit.xml PAGE_CACHE=false); on here, as in production.
        config(['site.page_cache' => true]);
    }

    private function state(TestResponse $response): ?string
    {
        return $response->headers->get(self::HEADER);
    }

    /** @return list<string> every CSRF token in the page's forms */
    private function csrfTokens(string $html): array
    {
        preg_match_all('~name="_token" value="([^"]+)"~', $html, $m);

        return $m[1];
    }

    public function test_an_anonymous_public_page_is_built_once_then_served_ready_made(): void
    {
        $story = $this->published($this->staff(), null, ['title' => 'Cached story', 'slug' => 'cached-story']);

        $this->category('politics');
        foreach (['/', $story->url(), route('politics')] as $url) {
            $first = $this->get($url)->assertOk();
            $this->assertSame('miss', $this->state($first), $url);
            $second = $this->get($url)->assertOk();
            $this->assertSame('hit', $this->state($second), $url);
            // Same page, apart from the reader's own form token.
            $this->assertSame(
                preg_replace('~name="_token" value="[^"]+"~', '', (string) $first->getContent()),
                preg_replace('~name="_token" value="[^"]+"~', '', (string) $second->getContent()),
                $url,
            );
            $this->assertStringNotContainsString('@@nm-', (string) $second->getContent());
        }
    }

    public function test_every_reader_gets_their_own_form_token_never_anothers(): void
    {
        $this->published($this->staff());
        $first = $this->get('/');
        $this->flushSession(); // a second reader: another session
        $second = $this->get('/');
        $this->assertSame(['miss', 'hit'], [$this->state($first), $this->state($second)]);

        $a = $this->csrfTokens((string) $first->getContent());
        $b = $this->csrfTokens((string) $second->getContent());
        $this->assertNotEmpty($a, 'the newsletter form has a token');
        $this->assertNotEquals($a, $b, 'two readers (two sessions) never share a token');
        // Each reader's token is the one in their own session, so their forms work.
        $this->assertSame([session()->token()], array_values(array_unique($b)));
    }

    public function test_the_comment_form_token_is_fresh_for_every_reader(): void
    {
        Setting::put('features.comments', true);
        $story = $this->published($this->staff(Role::Editor), null, ['comments_enabled' => true, 'slug' => 'open-for-comments']);
        $token = function (TestResponse $response): string {
            preg_match_all('~name="form_token" value="([^"]+)"~', (string) $response->getContent(), $m);
            $this->assertNotEmpty($m[1], 'the comment form is on the page');
            $this->assertCount(1, array_unique($m[1]), 'the comment and report forms share one token');

            return $m[1][0];
        };

        $first = $this->get($story->url());
        $second = $this->get($story->url());
        $this->assertSame(['miss', 'hit'], [$this->state($first), $this->state($second)]);
        $a = $token($first);
        $b = $token($second);
        $this->assertNotSame($a, $b, 'a comment token is accepted once, so each reader gets a new one');
        $this->travel(10)->seconds();
        $this->assertSame(CommentGuard::TOKEN_OK, app(CommentGuard::class)->verifyToken($b, $story), 'the filled-in token is valid');
    }

    public function test_signed_in_staff_never_get_or_create_cached_pages(): void
    {
        $editor = $this->staff();
        $story = $this->published($editor, null, ['slug' => 'staff-view']);

        $this->assertSame('bypass', $this->state($this->signIn($editor)->get($story->url())->assertOk()));
        $this->assertSame('bypass', $this->state($this->get($story->url())->assertOk()), 'still signed in');
        Auth::logout();
        // Nothing was stored while signed in: the first anonymous view builds the page.
        $this->flushSession();
        $this->assertSame('miss', $this->state($this->get($story->url())->assertOk()));
    }

    public function test_admin_pages_and_previews_are_never_cached(): void
    {
        $editor = $this->staff(Role::Owner);
        $draft = $this->article($editor, null, ['title' => 'Draft only', 'slug' => 'draft-only']);

        $admin = $this->signIn($editor)->get(route('admin.preview', $draft))->assertOk();
        $this->assertNull($this->state($admin), 'the page cache does not run on admin routes');
        $this->assertStringContainsString('no-store', (string) $admin->headers->get('Cache-Control'));
        Auth::logout();
        $this->flushSession();

        $signed = URL::temporarySignedRoute('preview.shared', now()->addHour(), ['article' => $draft->id, 'rev' => $draft->revision]);
        foreach ([1, 2] as $visit) {
            $response = $this->get($signed);
            $this->assertNull($this->state($response), "shared preview, visit $visit");
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        // A draft's public address is a 404, which is never stored.
        $this->assertSame('bypass', $this->state($this->get('/news/draft-only')->assertNotFound()));
        $this->assertSame('bypass', $this->state($this->get('/news/draft-only')->assertNotFound()));
    }

    public function test_a_reader_with_a_one_time_message_gets_a_page_built_for_them_alone(): void
    {
        $this->published($this->staff());
        $this->get('/'); // stored

        $mine = $this->withSession(['newsletter' => 'If this address can be subscribed, a confirmation email is on its way.', '_flash' => ['old' => [], 'new' => ['newsletter']]])->get('/');
        $this->assertSame('bypass', $this->state($mine));
        $mine->assertSee('If this address can be subscribed', false);
        $this->flushSession();
        $other = $this->get('/');
        $this->assertSame('hit', $this->state($other));
        $other->assertDontSee('If this address can be subscribed', false);
    }

    public function test_query_strings_other_than_a_page_number_are_not_cached(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'with-query']);

        foreach (['?utm_source=x', '?comments=oldest', '?reply=1', '?page=abc', '?page[]=2'] as $query) {
            $this->assertSame('bypass', $this->state($this->get($story->url().$query)), $query);
        }
        $this->assertNull($this->state($this->get('/search?q=budget')), 'search is not a cached route');
    }

    public function test_an_editorial_change_shows_at_once(): void
    {
        $editor = $this->staff(Role::Owner);
        $story = $this->published($editor, null, ['title' => 'First headline', 'slug' => 'changing-story']);
        $this->get($story->url())->assertSee('First headline');
        $this->assertSame('hit', $this->state($this->get($story->url())));

        $workflow = app(ArticleWorkflow::class);
        $story->refresh();
        $workflow->update($editor, $story, array_merge($workflow->currentInput($story), ['title' => 'Corrected headline']), (int) $story->revision);

        $after = $this->get($story->url());
        $this->assertSame('miss', $this->state($after), 'the edit made a new cache generation');
        $after->assertSee('Corrected headline')->assertDontSee('First headline');
    }

    public function test_a_ready_made_story_page_still_counts_as_a_reading(): void
    {
        $story = $this->published($this->staff(), null, ['slug' => 'counted']);
        $this->assertSame('miss', $this->state($this->get($story->url())));
        $this->assertSame('hit', $this->state($this->get($story->url(), ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Firefox/140.0'])));
        $this->assertSame('hit', $this->state($this->get($story->url(), ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'])));
        $this->assertDatabaseHas('article_views', ['article_id' => $story->id, 'views' => 3, 'bot_views' => 1]);
        // A HEAD request is not a reading, and a page built for one is not stored.
        $this->flushSession();
        $this->call('HEAD', route('article', 'counted'));
        $this->assertDatabaseHas('article_views', ['article_id' => $story->id, 'views' => 3]);
    }

    public function test_a_story_changed_outside_the_workflow_still_shows_at_once(): void
    {
        $story = $this->published($this->staff(), null, ['title' => 'Before the fix', 'slug' => 'direct-write']);
        $this->get($story->url());
        $this->assertSame('hit', $this->state($this->get($story->url())));
        $story->forceFill(['title' => 'After the fix'])->save(); // e.g. a script or a job writing the record directly
        $this->get($story->url())->assertSee('After the fix')->assertDontSee('Before the fix');
    }

    public function test_a_comment_a_moderator_removes_disappears_at_once_from_a_ready_made_page(): void
    {
        $owner = $this->staff(Role::Owner);
        Setting::put('features.comments', true);
        $story = $this->published($owner, null, ['slug' => 'moderated-story', 'comments_enabled' => true]);
        $first = Comment::create(['article_id' => $story->id, 'display_name' => 'Ada', 'body' => 'An abusive first comment', 'status' => Comment::APPROVED]);
        $second = Comment::create(['article_id' => $story->id, 'display_name' => 'Obi', 'body' => 'A second comment to ban', 'status' => Comment::APPROVED]);
        $second->forceFill(['email_hash' => str_repeat('a', 64)])->save();
        $this->get($story->url())->assertSee('An abusive first comment');
        $this->assertSame('hit', $this->state($this->get($story->url())->assertSee('A second comment to ban')));

        // Rejected by a moderator (a model update inside a transaction).
        $this->signIn($owner)->post(route('admin.comments.moderate', $first), ['decision' => Comment::REJECTED])->assertSessionHasNoErrors();
        Auth::logout();
        $this->flushSession();
        $this->get($story->url())->assertDontSee('An abusive first comment')->assertSee('A second comment to ban');

        // Rejected by a ban (a bulk update that skips model events).
        $this->signIn($owner)->post(route('admin.comments.ban', $second), ['type' => 'email', 'days' => 1, 'reject_all' => true])->assertSessionHasNoErrors();
        Auth::logout();
        $this->flushSession();
        $this->get($story->url())->assertDontSee('A second comment to ban');
    }

    public function test_a_ready_made_page_keeps_the_headers_the_page_set(): void
    {
        \Illuminate\Support\Facades\Route::middleware(['web', 'page-cache'])->get('/test-page-with-headers', fn () => response('<!doctype html><title>t</title>', 200, [
            'Content-Type' => 'text/html; charset=UTF-8', 'Content-Language' => 'en-NG', 'Link' => '<https://example.test/a>; rel="canonical"',
        ]));
        $this->assertSame('miss', $this->state($this->get('/test-page-with-headers')));
        $this->flushSession();
        $hit = $this->get('/test-page-with-headers');
        $this->assertSame('hit', $this->state($hit));
        $hit->assertHeader('Content-Language', 'en-NG')->assertHeader('Link', '<https://example.test/a>; rel="canonical"');
        $hit->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->assertStringNotContainsString('max-age', (string) $hit->headers->get('Cache-Control'), 'browsers still get the private default');
    }

    public function test_a_release_with_a_new_asset_version_never_serves_old_pages(): void
    {
        $this->published($this->staff());
        $this->get('/');
        $this->assertSame('hit', $this->state($this->get('/')));
        config(['site.asset_version' => 'next-release']);
        $this->assertSame('miss', $this->state($this->get('/')));
    }

    public function test_it_can_be_turned_off(): void
    {
        config(['site.page_cache' => false]);
        $this->published($this->staff());
        $this->assertSame('bypass', $this->state($this->get('/')));
        $this->assertSame('bypass', $this->state($this->get('/')));
    }
}
