<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Middleware\CacheAnonymousPages;
use App\Models\Comment;
use App\Models\Setting;
use App\Services\Comments\CommentGuard;
use App\Services\Editorial\ArticleWorkflow;
use App\Support\PageCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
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
        // Off by default and in the general test run (phpunit.xml PAGE_CACHE=false); on here, as when switched on.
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

        foreach (['?utm_source=x', '?comments=oldest', '?reply=1', '?page=abc', '?page[]=2', '?page=2'] as $query) {
            $this->assertSame('bypass', $this->state($this->get($story->url().$query)), $query);
        }
        $this->assertNull($this->state($this->get('/search?q=budget')), 'search is not a cached route');
    }

    public function test_only_listings_that_paginate_take_a_page_number_and_only_as_the_paginator_writes_it(): void
    {
        config(['site.per_page' => 2]);
        $editor = $this->staff();
        $business = $this->category('business');
        foreach (range(1, 5) as $i) {
            $this->published($editor, $business, ['slug' => "business-$i", 'publish_at' => now()->subMinutes($i)]);
        }

        // A listing that paginates: ?page=N is one more page, kept like any other.
        $this->assertSame('miss', $this->state($this->get('/sections/business?page=2')->assertOk()));
        $this->assertSame('hit', $this->state($this->get('/sections/business?page=2')));
        // Pages that do not paginate ignore ?page, so it would only make copies of the same page: never kept.
        foreach (['/?page=2', '/about?page=3', '/sections?page=2', '/news/business-1?page=2'] as $url) {
            $this->assertSame('bypass', $this->state($this->get($url)), $url);
        }
        // Other spellings of a page number, extra parameters, and pages past the last one (404) are never kept.
        foreach (['/sections/business?page=02', '/sections/business?page=2&x=1', '/sections/business?x=1&page=2', '/sections/business?page=9'] as $url) {
            $this->assertSame('bypass', $this->state($this->get($url)), $url);
        }
    }

    public function test_a_page_is_kept_only_under_its_canonical_path(): void
    {
        $this->published($this->staff(), null, ['slug' => 'canonical-story']);
        $this->assertSame('miss', $this->state($this->get('/news/canonical-story')));
        // The router finds the same story under these spellings; none of them creates a copy of its own.
        // (A trailing slash is trimmed by the test client before the request is made, so it is not listed here.)
        foreach (['/news/canonical%2Dstory', '/news//canonical-story'] as $url) {
            $response = $this->get($url);
            $this->assertNotSame('miss', $this->state($response), $url);
            $this->assertNotSame('hit', $this->state($response), $url);
        }
    }

    public function test_storage_is_bounded_and_compressed(): void
    {
        $editor = $this->staff();
        foreach (range(1, 3) as $i) {
            $this->published($editor, null, ['slug' => "bounded-$i"]);
        }
        // A copy larger than the cap is served but not kept.
        config(['site.page_cache_max_kb' => 1]);
        $this->assertSame('bypass', $this->state($this->get('/news/bounded-1')->assertOk()));
        $this->assertSame('bypass', $this->state($this->get('/news/bounded-1')));
        // At most page_cache_max_stories_per_minute story copies are stored a minute.
        config(['site.page_cache_max_kb' => 64, 'site.page_cache_max_stories_per_minute' => 2]);
        $this->assertSame('miss', $this->state($this->get('/news/bounded-2')));
        $this->assertSame('miss', $this->state($this->get('/news/bounded-3')));
        $this->assertSame('bypass', $this->state($this->get('/news/bounded-1')), 'the third copy this minute is not kept');
        $this->assertSame('hit', $this->state($this->get('/news/bounded-2')));
        // Kept compressed (a front page of about 125 KB is about 11 KB).
        $html = str_repeat('<p>The Naija Mirror</p>', 500);
        $packed = PageCache::pack($html);
        $this->assertNotNull($packed);
        $this->assertLessThan(strlen($html) / 10, strlen($packed));
        $this->assertSame($html, PageCache::unpack($packed));
    }

    public function test_a_forwarded_prefix_cannot_change_the_links_of_a_kept_page(): void
    {
        config(['site.trusted_proxies' => '10.0.0.0/8']);
        $this->published($this->staff(), null, ['slug' => 'prefix-story']);
        $poisoned = $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->withHeaders(['X-Forwarded-Prefix' => '/evil'])->get('/');
        $poisoned->assertOk();
        $this->assertStringNotContainsString('/evil', (string) $poisoned->getContent(), 'the prefix header is not trusted');
        $this->flushSession();
        $next = $this->withServerVariables(['REMOTE_ADDR' => '102.89.1.10'])->withHeaders(['X-Forwarded-Prefix' => ''])->get('/');
        $this->assertSame('hit', $this->state($next));
        $this->assertStringNotContainsString('/evil', (string) $next->getContent());
        // The scheme from the proxy is still trusted (HTTPS behind the proxy).
        $this->flushSession();
        $https = $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->withHeaders(['X-Forwarded-Proto' => 'https'])->get('/news/prefix-story');
        $this->assertStringContainsString('https://localhost/news/prefix-story', (string) $https->getContent());
    }

    public function test_a_new_comment_drops_only_its_own_story_page(): void
    {
        Setting::put('features.comments', true);
        $editor = $this->staff();
        $commented = $this->published($editor, null, ['slug' => 'commented-story', 'comments_enabled' => true]);
        $other = $this->published($editor, null, ['slug' => 'quiet-story', 'comments_enabled' => true]);
        foreach (['/', $commented->url(), $other->url()] as $url) {
            $this->get($url);
            $this->assertSame('hit', $this->state($this->get($url)), $url);
        }
        $version = app(\App\Services\ContentCache::class)->version();

        Comment::create(['article_id' => $commented->id, 'display_name' => 'Ngozi', 'body' => 'A trusted reader comments', 'status' => Comment::APPROVED]);

        $this->assertSame($version, app(\App\Services\ContentCache::class)->version(), 'the rest of the site keeps its copies');
        $page = $this->get($commented->url());
        $this->assertSame('miss', $this->state($page));
        $page->assertSee('A trusted reader comments');
        $this->assertSame('hit', $this->state($this->get($other->url())));
        $this->assertSame('hit', $this->state($this->get('/')));
    }

    public function test_a_reader_cannot_switch_the_cache_off_or_place_a_token_with_placeholder_text(): void
    {
        Setting::put('features.comments', true);
        $story = $this->published($this->staff(), null, ['slug' => 'placeholder-story', 'comments_enabled' => true]);
        Comment::create(['article_id' => $story->id, 'display_name' => 'Tricky', 'body' => 'Look @@nm-csrf-token@@ and @@nm-comment-token:1@@', 'status' => Comment::APPROVED]);
        $this->get($story->url());
        $page = $this->get($story->url());
        $this->assertSame('hit', $this->state($page), 'the old fixed placeholder text no longer stops caching');
        $page->assertSee('Look @@nm-csrf-token@@ and @@nm-comment-token:1@@');
        $this->assertStringNotContainsString(PageCache::hole('csrf'), (string) $page->getContent());
        $this->assertNotSame('@@nm-csrf-token@@', PageCache::hole('csrf'));
    }

    public function test_a_fact_check_verdict_and_its_sign_off_show_at_once(): void
    {
        $owner = $this->staff(Role::Owner);
        $checker = $this->staff(Role::FactChecker);
        $story = $this->published($owner, null, ['slug' => 'checked-claim', 'kind' => 'fact-check']);
        $cache = app(\App\Services\ContentCache::class);

        $before = $cache->version();
        $this->signIn($owner)->put('/admin/articles/'.$story->id.'/fact-check', ['claim' => 'A claim', 'claimant' => 'A speaker', 'rating' => 'false', 'rating_explanation' => 'Because evidence.'])->assertRedirect();
        $this->assertGreaterThan($before, $after = $cache->version(), 'saving a verdict');
        $this->signIn($checker)->post('/admin/articles/'.$story->id.'/fact-check/sign-off', ['verdict' => \App\Models\FactCheck::query()->firstOrFail()->fingerprint()])->assertRedirect();
        $this->assertGreaterThan($after, $cache->version(), 'signing it off');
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
        Setting::put('features.comments', true);
        $story = $this->published($this->staff(), null, ['slug' => 'off-story', 'comments_enabled' => true]);
        // Exactly as without the page cache: no X-Page-Cache header, nothing stored ...
        foreach (['/', '/', $story->url()] as $url) {
            $response = $this->get($url)->assertOk();
            $this->assertNull($this->state($response), $url);
        }
        // ... and a comment change writes nothing to the store.
        Comment::create(['article_id' => $story->id, 'display_name' => 'Ada', 'body' => 'Nothing to drop', 'status' => Comment::APPROVED]);
        $this->assertNull(PageCache::store()->get('page:story:off-story'));
    }

    public function test_a_request_through_index_php_is_never_kept_or_served_a_kept_copy(): void
    {
        $this->published($this->staff(), null, ['slug' => 'index-story']);
        $script = ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')];

        // Such a request would build links and a canonical tag with "/index.php", while its path is the same as the plain
        // address. It is now redirected (RedirectFrontControllerPaths) before routing, so it never reaches this
        // middleware: no page is rendered, kept or served from the store. (Full addresses: the test client builds
        // relative ones with url(), which keeps the last request's base.)
        foreach (['http://localhost/index.php' => '/', 'http://localhost/index.php/news/index-story' => '/news/index-story'] as $url => $target) {
            $poisoned = $this->withServerVariables($script)->get($url);
            $poisoned->assertStatus(301)->assertHeader('Location', $target);
            $this->assertNull($this->state($poisoned), $url);
            $this->assertStringNotContainsString('/index.php/', (string) $poisoned->getContent(), $url);
        }
        $this->withServerVariables([]);
        foreach (['http://localhost/', 'http://localhost/news/index-story'] as $url) {
            $plain = $this->get($url);
            $this->assertSame('miss', $this->state($plain), $url.' was not stored by the /index.php request');
            $this->assertStringNotContainsString('/index.php/', (string) $plain->getContent(), $url.' (nor the menu, which is kept for an hour)');
        }
    }

    public function test_a_request_with_another_port_in_its_host_is_never_kept_nor_stores_a_menu(): void
    {
        $this->assertSame('miss', $this->state($this->get('http://localhost/')));
        foreach ([8081, 8082, 8083] as $port) {
            $other = $this->get("http://localhost:$port/");
            $other->assertOk();
            $this->assertSame('bypass', $this->state($other), "port $port");
            $this->assertStringContainsString("http://localhost:$port/politics", (string) $other->getContent(), 'its links carry the port');
        }
        $plain = $this->get('http://localhost/');
        $this->assertSame('hit', $this->state($plain));
        $this->assertStringNotContainsString('localhost:808', (string) $plain->getContent());
        $menu = app(\App\Services\ContentCache::class)->remember('nav:v4', fn () => [], 300, 3600);
        $this->assertNotEmpty($menu, 'one menu, kept for the site address');
        $this->assertStringNotContainsString(':808', json_encode($menu));
    }

    public function test_the_live_address_with_another_port_neither_gets_a_kept_page_nor_adds_menu_entries(): void
    {
        config(['app.url' => 'https://thenaijamirror.com']);
        $this->assertSame('miss', $this->state($this->get('https://thenaijamirror.com/')));
        $other = $this->get('https://thenaijamirror.com:8443/');
        $other->assertOk();
        $this->assertSame('bypass', $this->state($other), 'not kept, and no front-page budget spent');
        $this->assertStringContainsString('https://thenaijamirror.com:8443/politics', (string) $other->getContent());
        $this->assertSame(1, (int) PageCache::store()->get('page:stored:front:'.intdiv(time(), 60)));
        $plain = $this->get('https://thenaijamirror.com/');
        $this->assertSame('hit', $this->state($plain));
        $this->assertStringNotContainsString(':8443', (string) $plain->getContent());
        // One menu, for the configured address; the port variant was built for that request alone.
        $menu = app(\App\Services\ContentCache::class)->remember('nav:v4', fn () => [], 300, 3600);
        $this->assertStringContainsString('https://thenaijamirror.com/sections', json_encode($menu, JSON_UNESCAPED_SLASHES));
        $this->assertStringNotContainsString(':8443', json_encode($menu));
    }

    public function test_app_url_is_compared_without_default_ports_and_a_mismatch_is_logged_once(): void
    {
        foreach (['https://thenaijamirror.com:443', 'https://THENAIJAMIRROR.com/', 'https://thenaijamirror.com'] as $appUrl) {
            config(['app.url' => $appUrl]);
            $this->assertTrue(PageCache::canonicalRoot(\Illuminate\Http\Request::create('https://thenaijamirror.com/news/x')), $appUrl);
        }
        config(['app.url' => 'https://www.thenaijamirror.com']);
        Log::spy();
        $this->assertFalse(PageCache::canonicalRoot(\Illuminate\Http\Request::create('https://thenaijamirror.com/')));
        $this->assertFalse(PageCache::canonicalRoot(\Illuminate\Http\Request::create('https://thenaijamirror.com/about')));
        // A probe on another port is not a configuration problem and is not logged.
        Cache::forget('page:root-mismatch-logged');
        $this->assertFalse(PageCache::canonicalRoot(\Illuminate\Http\Request::create('https://thenaijamirror.com:8443/')));
        Log::shouldNotHaveReceived('warning', [\Mockery::any(), \Mockery::on(fn ($c) => str_contains((string) ($c['request_root'] ?? ''), ':8443'))]);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_only_one_builder_stores_a_page_and_a_page_already_being_stored_costs_nothing(): void
    {
        $this->assertSame('miss', $this->state($this->get('/about')));
        $key = (new \ReflectionMethod(CacheAnonymousPages::class, 'key'))->invoke(app(CacheAnonymousPages::class), \Illuminate\Http\Request::create('http://localhost/about'));
        $budget = 'page:stored:front:'.intdiv(time(), 60);
        $spent = (int) PageCache::store()->get($budget);

        // The copy is gone (expired) but another builder holds the store lock: this one serves the page, stores nothing.
        PageCache::store()->forget($key);
        $this->assertSame('bypass', $this->state($this->get('/about')));
        $this->assertNull(PageCache::store()->get($key));
        $this->assertSame($spent, (int) PageCache::store()->get($budget), 'no budget spent');
        // Once the lock lapses, the next builder stores it.
        PageCache::store()->forget('page:lock:'.$key);
        $this->assertSame('miss', $this->state($this->get('/about')));
    }

    public function test_each_kind_of_page_has_its_own_budget_and_a_spent_budget_is_logged(): void
    {
        config(['site.page_cache_max_stories_per_minute' => 1, 'site.page_cache_max_listings_per_minute' => 1, 'site.page_cache_max_front_per_minute' => 1]);
        $editor = $this->staff();
        $this->category('business');
        foreach (range(1, 3) as $i) {
            $this->published($editor, $this->category('business'), ['slug' => "budget-$i"]);
        }
        Log::spy();

        $this->assertSame('miss', $this->state($this->get('/news/budget-1')));
        // A crawler reading stories spends the stories' budget ...
        $this->assertSame('bypass', $this->state($this->get('/news/budget-2')));
        $this->assertSame('bypass', $this->state($this->get('/news/budget-3')));
        // ... and the front pages and listings are still kept.
        $this->assertSame('miss', $this->state($this->get('/')));
        $this->assertSame('miss', $this->state($this->get('/sections/business')));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context = []) => ($context['kind'] ?? null) === PageCache::STORIES);
    }

    public function test_the_ttl_is_never_more_than_a_minute(): void
    {
        config(['site.page_cache_ttl' => 3600]);
        $this->assertSame(60, PageCache::ttl(), 'the storage bound counts copies stored in two minutes');
        config(['site.page_cache_ttl' => 0]);
        $this->assertSame(1, PageCache::ttl());
    }

    public function test_the_page_cache_is_off_unless_switched_on(): void
    {
        // The default when PAGE_CACHE is not set at all (the test run sets it to false in phpunit.xml).
        $this->assertStringContainsString("'page_cache' => (bool) env('PAGE_CACHE', false),", (string) file_get_contents(config_path('site.php')));
        config(['site.page_cache' => false]);
        $this->assertNull($this->state($this->get('/')));
    }

    public function test_a_failing_cache_store_never_breaks_a_page(): void
    {
        $this->useFailingStore();
        config(['site.page_cache_store' => 'failing']);
        Exceptions::fake();
        $this->published($this->staff(), null, ['slug' => 'store-down']);

        foreach (['/', '/news/store-down'] as $url) {
            $response = $this->get($url);
            $response->assertOk();
            $this->assertSame('bypass', $this->state($response), $url);
        }
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'cache store down');
    }

    public function test_a_failing_cache_store_never_undoes_or_breaks_a_committed_write(): void
    {
        Setting::put('features.comments', true);
        $story = $this->published($this->staff(), null, ['slug' => 'write-store-down', 'comments_enabled' => true]);
        $this->useFailingStore();
        Exceptions::fake();

        // A comment's story refresh (the page cache store) ...
        config(['site.page_cache_store' => 'failing']);
        $comment = Comment::create(['article_id' => $story->id, 'display_name' => 'Ada', 'body' => 'Saved even if the cache is down', 'status' => Comment::APPROVED]);
        $this->assertTrue($comment->exists);
        // ... and the content version (the default store), inside a transaction, as editorial writes do.
        config(['cache.default' => 'failing']);
        $after = DB::transaction(function () {
            app(\App\Services\ContentCache::class)->bump();

            return 'the code after it still runs';
        });
        $this->assertSame('the code after it still runs', $after);
        config(['cache.default' => 'array']);

        $this->assertDatabaseHas('comments', ['id' => $comment->id]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'cache store down');
    }

    private function useFailingStore(): void
    {
        Cache::extend('failing', fn () => Cache::repository(new class implements \Illuminate\Contracts\Cache\Store
        {
            private function down(): never
            {
                throw new \RuntimeException('cache store down');
            }

            public function get($key)
            {
                $this->down();
            }

            public function many(array $keys)
            {
                $this->down();
            }

            public function put($key, $value, $seconds)
            {
                $this->down();
            }

            public function putMany(array $values, $seconds)
            {
                $this->down();
            }

            public function increment($key, $value = 1)
            {
                $this->down();
            }

            public function decrement($key, $value = 1)
            {
                $this->down();
            }

            public function forever($key, $value)
            {
                $this->down();
            }

            public function touch($key, $seconds)
            {
                $this->down();
            }

            public function forget($key)
            {
                $this->down();
            }

            public function flush()
            {
                $this->down();
            }

            public function getPrefix()
            {
                return '';
            }
        }));
        config(['cache.stores.failing' => ['driver' => 'failing']]);
    }
}
