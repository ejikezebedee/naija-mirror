<?php

namespace App\Http\Middleware;

use App\Models\Redirect;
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

        if (! $this->inRedirectTable($path)) {
            return $plain;
        }
        $response = $next($request);

        return $response->isRedirection() || $response->getStatusCode() === 410 ? $response : $plain;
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
