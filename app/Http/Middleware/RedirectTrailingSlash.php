<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware, runs before routing: one address per page (SEO programme, Phase 2, duplicate content).
 *
 * The router answers "/news/x/" exactly like "/news/x", so every page had a second address with a trailing slash that
 * returned 200 (the canonical tag already named the plain one; found by the baseline crawl of 2026-12-14). A GET or HEAD
 * for a path ending in "/" (other than the home page "/") now gets a permanent (301) redirect to the same path without
 * the trailing slashes, with the query string kept exactly as sent. Other methods pass through unchanged, so a form
 * posted to such an address still works and is never turned into a GET.
 *
 * The redirect uses a relative Location, so it never depends on the Host header (this middleware runs before the
 * trusted-host check, like RedirectFrontControllerPaths). Leading slashes and backslashes are collapsed to one "/", so
 * "//evil.example/" can never become a protocol-relative open redirect.
 */
class RedirectTrailingSlash
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->getPathInfo();
        if ($path === '/' || ! str_ends_with($path, '/') || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return $next($request);
        }

        $target = (string) preg_replace('#^[/\\\\]+#', '/', rtrim($path, '/'));
        if ($target === '' || $target === '/') {
            $target = '/';
        }
        $target = $request->getBaseUrl().$target;

        $requestUri = $request->getRequestUri();
        $queryAt = strpos($requestUri, '?');
        $query = $queryAt === false ? '' : substr($requestUri, $queryAt + 1);

        return new RedirectResponse($target.($query === '' ? '' : '?'.$query), 301);
    }
}
