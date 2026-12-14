<?php

namespace Tests\Feature;

use App\Http\Middleware\RedirectFrontControllerPaths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Addresses that name the front controller (/index.php/...) are redirected before routing, so no
 * link built with an "/index.php" base URL can reach a page, a feed or the shared content cache.
 */
class FrontControllerPathTest extends TestCase
{
    use RefreshDatabase;

    /** Public documents whose data (some with ready-made links) is kept in ContentCache. */
    private const CACHED_DOCUMENTS = ['/sitemap.xml', '/sitemaps/pages.xml', '/news-sitemap.xml', '/feed.xml', '/api/v1/articles', '/api/v1/authors', '/api/v1/topics'];

    protected function setUp(): void
    {
        parent::setUp();

        // What nginx + PHP-FPM pass for every request in production (serversideup/php image):
        // the script is always /index.php. With these, Symfony works out a base URL of
        // "/index.php" for /index.php/... addresses and an empty one for every other address.
        $this->withServerVariables([
            'SCRIPT_FILENAME' => public_path('index.php'),
            'SCRIPT_NAME' => '/index.php',
            'PHP_SELF' => '/index.php',
        ]);
    }

    /**
     * The default helper builds the test address with url(), which keeps the base URL of the
     * previous request: after one /index.php request, '/feed.xml' would silently become
     * '/index.php/feed.xml'. Build it from APP_URL instead, and keep a trailing slash as given.
     */
    protected function prepareUrlForRequest($uri)
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim((string) $uri, '/');
    }

    public function test_bare_front_controller_redirects_to_the_home_page(): void
    {
        $this->get('/index.php')->assertStatus(301)->assertHeader('Location', '/');
        $this->get('/index.php/')->assertStatus(301)->assertHeader('Location', '/');
        $this->get('/index.php?utm_source=x')->assertStatus(301)->assertHeader('Location', '/?utm_source=x');
    }

    public function test_path_and_query_string_are_kept(): void
    {
        $this->get('/index.php/news/some-slug?x=1')
            ->assertStatus(301)
            ->assertHeader('Location', '/news/some-slug?x=1');

        // The query string is passed on exactly as sent (order and encoding unchanged).
        $this->get('/index.php/search?q=a%20b&page=2&q2=%2F')
            ->assertStatus(301)
            ->assertHeader('Location', '/search?q=a%20b&page=2&q2=%2F');

        $this->head('/index.php/news/some-slug')->assertStatus(301)->assertHeader('Location', '/news/some-slug');
        $this->get('/index.php/api/v1/articles')->assertStatus(301)->assertHeader('Location', '/api/v1/articles');
        $this->get('/index.php/admin')->assertStatus(301)->assertHeader('Location', '/admin');
        $this->get('/index.php/up')->assertStatus(301)->assertHeader('Location', '/up');
    }

    public function test_redirect_carries_the_security_headers(): void
    {
        $this->get('/index.php/news/x')
            ->assertStatus(301)
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_percent_encoded_front_controller_is_caught_too(): void
    {
        $this->get('/index%2Ephp/news/x')->assertStatus(301)->assertHeader('Location', '/news/x');
    }

    public function test_redirect_cannot_point_to_another_site(): void
    {
        $this->get('/index.php//evil.example/x')->assertStatus(301)->assertHeader('Location', '/evil.example/x');
        // A raw backslash cannot go through the test client (Symfony refuses it in Request::create),
        // but PHP-FPM can pass one in REQUEST_URI, so call the middleware with such a request directly.
        $request = new Request(server: [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/index.php/\\evil.example/x',
            'SCRIPT_FILENAME' => public_path('index.php'),
            'SCRIPT_NAME' => '/index.php',
            'PHP_SELF' => '/index.php',
        ]);
        $response = (new RedirectFrontControllerPaths)->handle($request, fn () => response('not redirected'));
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('/evil.example/x', $response->headers->get('Location'));
        $this->get('/index.php/%5Cevil.example')->assertStatus(301)->assertHeader('Location', '/%5Cevil.example');
    }

    public function test_other_methods_get_a_plain_404(): void
    {
        $this->post('/index.php/contact', ['name' => 'A'])->assertNotFound()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->post('/index.php/news/x/comments')->assertNotFound();
        $this->put('/index.php/admin/articles/1')->assertNotFound();
        $this->delete('/index.php/admin/articles/1')->assertNotFound();
        $this->post('/index.php')->assertNotFound();
    }

    public function test_normal_addresses_are_untouched(): void
    {
        $this->get('/')->assertOk();
        $this->get('/sitemap.xml')->assertOk()->assertHeaderMissing('Location');
        $this->get('/feed.xml')->assertOk();
        $this->get('/up')->assertOk();
        $this->get('/api/v1/articles')->assertOk();
        $this->get('/admin')->assertRedirect('/login');
        $this->get('/login')->assertOk();
        // A real address that merely contains "index.php" further along is not a front-controller path.
        $this->get('/news/index.php')->assertNotFound();
    }

    public function test_normal_form_posts_still_work(): void
    {
        $editor = $this->staff();
        // Laravel skips the CSRF token check in unit tests, so this proves only that the middleware
        // lets ordinary form posts through; the CSRF middleware itself is unchanged.
        $this->signIn($editor)->post('/admin/redirects', ['source_path' => '/old-story', 'target' => '/politics', 'status_code' => 301])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    public function test_feeds_and_sitemaps_never_contain_index_php_after_a_request_through_it(): void
    {
        config(['site.indexable' => true]);
        $editor = $this->staff();
        $this->published($editor, $this->category('politics'), ['title' => 'Cache safety', 'slug' => 'cache-safety']);
        Cache::flush();

        // The first visitor of each cached document arrives through /index.php ...
        foreach (self::CACHED_DOCUMENTS as $path) {
            $this->get('/index.php'.$path)->assertStatus(301)->assertHeader('Location', $path);
        }

        // ... and everyone after, Google included, still gets clean links.
        foreach (self::CACHED_DOCUMENTS as $path) {
            $body = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('/index.php', (string) $body, $path);
        }
        $this->assertStringContainsString('/news/cache-safety', (string) $this->get('/feed.xml')->getContent());
    }

    public function test_without_the_middleware_the_problem_is_real(): void
    {
        // Control: proves the server variables above reproduce the production behaviour, so the
        // tests in this class would fail if the middleware were removed.
        config(['site.indexable' => true]);
        $this->published($this->staff(), null, ['title' => 'Cache safety', 'slug' => 'cache-safety']);
        Cache::flush();

        $this->withoutMiddleware(RedirectFrontControllerPaths::class);
        $this->assertStringContainsString('/index.php/news/cache-safety', (string) $this->get('/index.php/feed.xml')->assertOk()->getContent());
        // The pages sitemap keeps finished links in ContentCache, so the poisoned copy is then
        // served to a normal request as well.
        $this->assertStringContainsString('localhost/index.php/', (string) $this->get('/index.php/sitemaps/pages.xml')->assertOk()->getContent());
        $this->assertStringContainsString('localhost/index.php/', (string) $this->get('/sitemaps/pages.xml')->assertOk()->getContent());
    }
}
