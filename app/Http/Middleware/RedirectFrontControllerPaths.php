<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware, runs before routing: removes "/index.php" from addresses.
 *
 * A request such as /index.php/news/x reaches the app with a base URL of "/index.php", so every
 * absolute link built during that request (route(), url(), canonical tags) would contain
 * "/index.php". Values kept in the shared content cache (sitemaps, RSS, public API, menus) could
 * then store those links and serve them to every reader and crawler. This middleware stops such
 * a request before any controller or cache runs:
 *
 *  - GET and HEAD get a permanent (301) redirect to the same address without "/index.php", with
 *    the query string kept exactly as sent.
 *  - Every other method gets a plain 404. A 301 would make browsers repeat a form post as a GET
 *    and drop its body, and letting the post through would run it with the wrong base URL. The
 *    site's own forms and API clients never post to /index.php, so nothing legitimate is lost.
 *
 * The redirect uses a relative Location ("/news/x?x=1"), so it never depends on the Host header;
 * that is why this middleware can run before the trusted-host check. Leading slashes and
 * backslashes are collapsed to one "/" so "/index.php//evil.example" cannot become an open
 * redirect, and a path with a raw control character gets a plain 400. The plain path "/" (and every normal address) has an empty base URL and passes
 * straight through, so there is no redirect loop.
 */
class RedirectFrontControllerPaths
{
    public function handle(Request $request, Closure $next): Response
    {
        $baseUrl = $request->getBaseUrl();

        // Symfony keeps the base URL as sent, so a percent-encoded "/index%2Ephp" is caught too.
        if ($baseUrl === '' || ! str_ends_with(rawurldecode($baseUrl), '/index.php')) {
            return $next($request);
        }

        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return response('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // Browsers drop control characters from a Location, so "/index.php/\t/evil.example" would become a
        // protocol-relative "//evil.example": refuse such a path instead of redirecting it.
        if (preg_match('/[\x00-\x1f\x7f]/', $request->getPathInfo()) === 1) {
            return response('Bad Request', 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        // Anything before "/index.php" (empty when the site sits at the domain root). Trailing slashes are dropped
        // here too, so "/index.php/news/x/" reaches "/news/x" in one hop instead of two (see RedirectTrailingSlash).
        $prefix = substr($baseUrl, 0, (int) strrpos($baseUrl, '/'));
        $path = (string) preg_replace('#^[/\\\\]+#', '/', rtrim($prefix.$request->getPathInfo(), '/'));
        if ($path === '') {
            $path = '/';
        }

        $requestUri = $request->getRequestUri();
        $queryAt = strpos($requestUri, '?');
        $query = $queryAt === false ? '' : substr($requestUri, $queryAt + 1);

        return new RedirectResponse($path.($query === '' ? '' : '?'.$query), 301);
    }
}
