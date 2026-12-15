<?php

namespace App\Http\Middleware;

use App\Models\Redirect;
use App\Services\Analytics\ArticleViewCounter;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global middleware, runs before routing: one address per page (SEO programme, Phase 2, duplicate content).
 *
 * The router answers "/news/x/" exactly like "/news/x", so every page had a second address with a trailing slash that
 * returned 200 (the canonical tag already named the plain one; found by the baseline crawl of 2026-12-14). A GET or HEAD
 * for a path ending in "/" (other than the home page "/") now gets a permanent (301) redirect to the same path without
 * the trailing slashes, with the query string kept exactly as sent. Other methods pass through unchanged, so a form
 * posted to such an address still works and is never turned into a GET.
 *
 * An old address kept in the redirects table ("/old-story/") goes to its target in one hop, not two: when the table has
 * an entry for the path, the request is let through, the router answers it like "/old-story", and ResolveRedirects
 * answers from the table (after the trusted-host check, so its absolute Location is safe). Only if the plain address
 * turns out to be a live page is the usual 301 to it sent instead.
 *
 * An address the app itself forwards (an earlier slug of a story, /article/<slug>, a section shown elsewhere such as a
 * politics sub-section, a topic that is a country or state page, a merged author profile, the fixed redirects such as
 * /rss.xml) also goes to its final address in one hop (follow-up URL-1 of the SEO release): for those routes only, the
 * request is let through and the app's own permanent redirect is sent on unchanged, so the slash address ends exactly
 * where the same address without the slash ends, query included. That pass leaves nothing behind: no reading is counted
 * (ArticleViewCounter is silenced), no session is kept (it runs on the array session driver) and the forward carries
 * no cookie. When the plain address turns out to be a page, the usual 301 to it is sent instead.
 *
 * The redirect uses a relative Location, so it never depends on the Host header (this middleware runs before the
 * trusted-host check, like RedirectFrontControllerPaths). Leading slashes and backslashes are collapsed to one "/", so
 * "//evil.example/" can never become a protocol-relative open redirect, and a path holding a raw control character
 * (which browsers drop from a Location, so "/\t/evil.example" would turn into "//evil.example") is refused with 400.
 */
class RedirectTrailingSlash
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();
        if ($path === '/' || ! str_ends_with($path, '/') || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return response('Bad Request', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $target = (string) preg_replace('#^[/\\\\]+#', '/', rtrim($path, '/'));
        if ($target === '' || $target === '/') {
            $target = '/';
        }
        $target = $request->getBaseUrl().$target;

        $requestUri = $request->getRequestUri();
        $queryAt = strpos($requestUri, '?');
        $query = $queryAt === false ? '' : substr($requestUri, $queryAt + 1);
        $plain = new RedirectResponse($target.($query === '' ? '' : '?'.$query), 301);

        $table = $this->inRedirectTable($path);
        if (! $table && ! $this->mayForward($request)) {
            return $plain;
        }
        $response = $table ? $next($request) : $this->withoutTrace(fn () => $next($request));

        return $response->isRedirection() || $response->getStatusCode() === 410 ? $response : $plain;
    }

    /** Routes whose plain address the app may forward elsewhere (see the class comment). */
    private const FORWARDING_ROUTES = ['article', 'article.legacy', 'section', 'tag', 'author', 'section.feed'];

    private function mayForward(Request $request): bool
    {
        try {
            $route = app('router')->getRoutes()->match($request);
        } catch (Throwable) {
            return false;
        }

        return in_array($route->getName(), self::FORWARDING_ROUTES, true)
            || str_contains($route->getActionName(), \Illuminate\Routing\RedirectController::class);
    }

    /**
     * Run the app for a forward without leaving a trace: no story reading is counted (a page rendered here is answered
     * with a redirect, not shown), no session is stored (the array driver keeps it in memory for this pass only) and the
     * answer sets no cookie.
     */
    private function withoutTrace(Closure $pass): Response
    {
        $counter = app()->bound(ArticleViewCounter::class) ? app(ArticleViewCounter::class) : null;
        app()->instance(ArticleViewCounter::class, new class extends ArticleViewCounter
        {
            public function count(int $articleId, bool $bot): void {}
        });
        $driver = config('session.driver');
        config(['session.driver' => 'array']);
        try {
            $response = $pass();
        } finally {
            config(['session.driver' => $driver]);
            if ($counter !== null) {
                app()->instance(ArticleViewCounter::class, $counter);
            } else {
                app()->forgetInstance(ArticleViewCounter::class);
            }
        }
        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }

        return $response;
    }

    private function inRedirectTable(string $path): bool
    {
        try {
            return Redirect::query()->where('source_path', Redirect::normalise($path))->exists();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
