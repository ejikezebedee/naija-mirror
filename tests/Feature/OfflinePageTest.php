<?php

namespace Tests\Feature;

use App\Http\Middleware\ResponseHeaders;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The offline page (public/sw.js, public/offline.html) and the web app manifest. How they behave in a real browser is
 * checked in tests/e2e/offline.spec.js; here: what they may touch, and that the lists kept in several files agree.
 */
class OfflinePageTest extends TestCase
{
    /** The pages the worker must leave alone, as the regular expression written in the given script. */
    private function privatePattern(string $file): string
    {
        $this->assertSame(1, preg_match('~/\^\\\\/\(admin\|.*?/i~', (string) file_get_contents(public_path($file)), $found), $file.' has one list of private pages');

        return $found[0];
    }

    public function test_the_worker_leaves_every_private_page_to_the_browser(): void
    {
        $pattern = $this->privatePattern('sw.js');
        $this->assertSame($pattern, $this->privatePattern('assets/site.js'), 'site.js registers the worker on the same pages the worker serves');

        foreach ((new \ReflectionClass(ResponseHeaders::class))->getConstant('PRIVATE_PATHS') as $path) {
            $this->assertMatchesRegularExpression($pattern, '/'.str_replace('*', 'x', $path));
        }

        // A partner who is signed in reads there what they earned.
        $this->assertMatchesRegularExpression($pattern, '/partners');

        // Every page behind a sign-in, for signed-out people only, or opened with a signed personal link.
        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $guards = array_filter($route->gatherMiddleware(), fn ($name) => is_string($name) && preg_match('/^(auth|guest|signed)\b/', $name));
            if (in_array('GET', $route->methods(), true) && $guards !== [] && ! str_starts_with($route->uri(), 'api/')) {
                $this->assertMatchesRegularExpression($pattern, '/'.$route->uri());
                $checked++;
            }
        }
        $this->assertGreaterThan(50, $checked);

        foreach (['/', '/politics', '/partnership-news', '/news/reader-letters', '/news/login-problems', '/readers', '/sections/education', '/about', '/search'] as $public) {
            $this->assertDoesNotMatchRegularExpression($pattern, $public);
        }
    }

    public function test_the_worker_keeps_only_the_offline_page_and_its_two_files(): void
    {
        $worker = (string) file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("var PAGE = '/offline.html';", $worker);
        $this->assertStringContainsString("var FILES = [PAGE, '/assets/offline.css?offline', '/assets/theme-init.js?offline'];", $worker);
        $this->assertSame(1, substr_count($worker, '.addAll('));
        $this->assertDoesNotMatchRegularExpression('/\.(put|add)\(/', $worker, 'nothing a reader opens is ever kept');

        $page = (string) file_get_contents(public_path('offline.html'));
        preg_match_all('/(?:src|href)="([^"]*)"/', $page, $links);
        $this->assertSame(['/assets/offline.css?offline', '/assets/theme-init.js?offline', '', '/'], $links[1]);
        // Strict CSP: no inline script, style or event handler.
        $this->assertDoesNotMatchRegularExpression('/<style|\sstyle=|\son[a-z]+=|<script(?![^>]*\ssrc=)/i', $page);
        $this->assertStringContainsString('<meta name="robots" content="noindex,nofollow">', $page);
        $this->assertFileExists(public_path('assets/theme-init.js'));

        // The same light and dark colours as the site.
        $site = (string) file_get_contents(public_path('assets/site.css'));
        preg_match_all('/--[a-z]+:#[0-9a-f]{6}/', (string) file_get_contents(public_path('assets/offline.css')), $colours);
        $this->assertCount(15, array_unique($colours[0]));
        foreach (array_unique($colours[0]) as $colour) {
            $this->assertStringContainsString($colour, $site);
        }
    }

    public function test_the_switch_off_worker_handles_no_page_and_clears_the_same_kept_files(): void
    {
        $off = (string) file_get_contents(base_path('deploy/service-worker/sw-off.js'));
        $this->assertStringNotContainsString("addEventListener('fetch'", $off);
        $this->assertStringContainsString('registration.unregister()', $off);
        $this->assertStringContainsString("indexOf('mirror-offline-') === 0", $off);
        // An image from before the worker answers 404 at /sw.js, and browsers then keep the worker they have.
        foreach ([$off, (string) file_get_contents(base_path('docs/HANDOVER.md'))] as $steps) {
            $this->assertStringContainsString('does not remove the service worker', $steps);
        }
        $this->assertStringContainsString("var PREFIX = 'mirror-offline-';", (string) file_get_contents(public_path('sw.js')));
    }

    public function test_nginx_never_keeps_the_worker_for_long(): void
    {
        $nginx = (string) file_get_contents(base_path('deploy/nginx/security.conf'));
        foreach (['/sw.js', '/offline.html', '/site.webmanifest'] as $path) {
            $this->assertSame(1, preg_match('~^location = '.preg_quote($path, '~').' \{(.*?)^\}~ms', $nginx, $block), $path);
            $this->assertStringContainsString('add_header Cache-Control "no-cache";', $block[1]);
            $this->assertStringContainsString('add_header X-Content-Type-Options "nosniff" always;', $block[1]);
        }
    }

    public function test_the_site_can_be_installed_and_keeps_the_browser_buttons(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('site.webmanifest')), true, 8, JSON_THROW_ON_ERROR);
        // Not "standalone": that hides the browser's back button and page menu (share), which readers of news need.
        $this->assertSame('minimal-ui', $manifest['display']);
        $this->assertSame(['/', '/', '/'], [$manifest['id'], $manifest['scope'], $manifest['start_url']]);
        // Holding the installed icon opens these pages. Each must really be there.
        $this->assertSame(['/latest', '/shop', '/reader'], array_column($manifest['shortcuts'], 'url'));
        foreach ($manifest['shortcuts'] as $shortcut) {
            $this->assertNotNull(Route::getRoutes()->match(\Illuminate\Http\Request::create($shortcut['url']))->getName());
        }
        foreach ($manifest['icons'] as $icon) {
            [$width, $height] = (array) getimagesize(public_path($icon['src']));
            $this->assertSame($icon['sizes'], $width.'x'.$height);
            // The emblem fills the picture: a round "maskable" crop would cut the letter N and the swoosh.
            $this->assertArrayNotHasKey('purpose', $icon);
        }
        $this->assertStringContainsString('rel="manifest" href="'.asset('site.webmanifest').'"', view('partials.brand-head')->render());
    }
}
