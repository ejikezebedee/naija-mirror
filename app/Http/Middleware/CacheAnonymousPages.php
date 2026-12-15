<?php

namespace App\Http\Middleware;

use App\Services\Analytics\ArticleViewCounter;
use App\Services\Analytics\BotDetector;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use App\Support\PageCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HtmlResponse;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Server-side cache of public pages for readers who are not signed in (audit brief of 2026-12-13, P1 item 9).
 *
 * Why the pages say "Cache-Control: no-cache, private": every page carries the reader's own form token (the
 * newsletter form in the layout; the comment form on stories) and starts a session, so a browser or a shared cache
 * must not hand one reader's copy to another. That stays true. What this middleware caches is the rendered page on the
 * server, with those per-reader parts cut out: the session's form token and the signed comment-form token are replaced
 * by placeholders when the page is stored, and filled in fresh for each reader when it is served. So a reader always
 * gets their own tokens, and the database and templates are skipped for up to config site.page_cache_ttl seconds.
 *
 * Only on the routes that list this middleware (routes/web.php: home, sections, stories, authors, country and topic
 * pages, podcast, about pages), and only when all of these hold; otherwise the page is built as usual and not stored:
 *  - a GET or HEAD request from a reader who is not signed in (staff never get or create cached pages);
 *  - no one-time message, form error or old form input in the reader's session (a page that shows "Thank you for
 *    subscribing" is that reader's alone);
 *  - the path in its one canonical spelling (lower-case letters, digits, hyphens and single slashes; no
 *    percent-encoding, no trailing slash), so one page can never be stored under many spellings;
 *  - no query string at all, except ?page=N on the routes that paginate ("page-cache:paged"), N written as the
 *    paginator writes it (1 to 999999, no leading zero); the paginator answers 404 past the last page, which is
 *    never stored, so the number of copies is bounded by the real pages;
 *  - the page came back 200, as HTML, without setting a cookie or asking not to be stored, and nothing on it was chosen
 *    for this reader alone (PERSONAL).
 * Storage is bounded (App\Support\PageCache: TTL, compressed size cap, stores per minute), because the store is shared
 * with sessions and queues. Publishing, editing, unpublishing and the front-page builder bump ContentCache's version,
 * which is part of the key, so an editorial change shows at once; a comment change drops only that story's page
 * (PageCache::forgetStories); everything else (scheduled stories) within the TTL. The asset version is in the key too,
 * so a release with new templates or styles never serves pages built by the old one. Placeholders are derived from
 * the application key (PageCache::hole), so no reader can write one into a page.
 * A story page served ready-made still counts as a reading (ArticleViewCounter), exactly as when it is built.
 * The X-Page-Cache response header says hit, miss (built and stored) or bypass.
 */
class CacheAnonymousPages
{
    public const HEADER = 'X-Page-Cache';

    /**
     * Request attribute set by anything that chose part of the page for this reader alone (an advert picked under a
     * campaign's per-reader frequency cap, AdServer::withinCaps): such a page is served but never stored.
     */
    public const PERSONAL = 'nm.page_is_personal';

    /** The path in its canonical spelling: lower-case slugs separated by single slashes, or the root. */
    private const CANONICAL_PATH = '~^/(?:[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*)?$~';

    /** A page number as the paginator writes it (App\Support\ListingPaginator). */
    private const CANONICAL_PAGE = '/^[1-9][0-9]{0,5}$/';

    public function __construct(private readonly ContentCache $content) {}

    /** @param  string  ...$options  "paged" on routes whose listing takes ?page=N */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        if (! config('site.page_cache', false)) {
            return $next($request); // switched off: exactly as without this middleware (no header, no cache access)
        }
        if (! $this->eligible($request, in_array('paged', $options, true))) {
            return $this->mark($next($request), 'bypass');
        }

        // Fail open: if the cache store (or anything reading it) fails, the page is built as usual and not kept.
        $key = null;
        try {
            $key = $this->key($request);
            $entry = PageCache::store()->get($key);
            $html = is_array($entry) && is_string($entry['html'] ?? null) ? PageCache::unpack($entry['html']) : null;
            if (is_array($entry) && $html !== null) {
                $hit = $this->serve($request, $html, $entry);
                $this->countReading($request, $entry);

                return $this->mark($hit, 'hit');
            }
        } catch (Throwable $e) {
            report($e);
            $key = null;
        }

        CommentGuard::forgetIssued();
        $response = $next($request);
        $kept = false;
        if ($key !== null) {
            try {
                $kept = $this->keep($request, $response, $key);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $this->mark($response, $kept ? 'miss' : 'bypass');
    }

    /**
     * Stores the page once: one builder per key (a short lock, so replicas rebuilding the same expired page do not
     * each store it), nothing when a copy is already there, and only within the minute's budget for its kind of page.
     */
    private function keep(Request $request, Response $response, string $key): bool
    {
        $entry = $this->storable($request, $response) ? $this->template($request, $response) : null;
        if ($entry === null) {
            return false;
        }
        $store = PageCache::store();
        if (! $store->add('page:lock:'.$key, 1, 10) || $store->has($key) || ! PageCache::allowStore($this->kind($request))) {
            return false;
        }
        $store->put($key, $entry, PageCache::ttl());

        return true;
    }

    /**
     * The budget a page is stored under (PageCache::allowStore): stories; the front pages (routes without parameters
     * and without a page number: a small fixed set, so crawling stories or listings can never leave them uncached);
     * and every other listing (sections, topics, authors, countries, later pages).
     */
    private function kind(Request $request): string
    {
        $route = $request->route();
        if ($route?->getName() === 'article') {
            return PageCache::STORIES;
        }

        return $route !== null && $route->parameters() === [] && (string) $request->server->get('QUERY_STRING', '') === ''
            ? PageCache::FRONT : PageCache::LISTINGS;
    }

    /** @param  array<string, mixed>  $entry */
    private function countReading(Request $request, array $entry): void
    {
        if (! is_int($entry['counts'] ?? null) || ! $request->isMethod('GET')) {
            return;
        }
        try {
            app(ArticleViewCounter::class)->count($entry['counts'], app(BotDetector::class)->isBot($request->userAgent()));
        } catch (Throwable $e) {
            report($e); // the reader still gets the page
        }
    }

    private function eligible(Request $request, bool $paged): bool
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return false;
        }
        if ($request->user() !== null || ! $request->hasSession() || $request->session()->has('reader_hash')) {
            return false;
        }
        $session = $request->session();
        if (! empty($session->get('_flash.old')) || ! empty($session->get('_flash.new')) || $session->has('errors') || $session->has('_old_input')) {
            return false;
        }
        // The site's own address only (APP_URL): a request through /index.php, or with another port in its Host header,
        // keeps that in every link and the canonical tag the page generates, while its path is the same.
        if ($request->getBaseUrl() !== '' || ! PageCache::canonicalRoot($request) || preg_match(self::CANONICAL_PATH, $request->getPathInfo()) !== 1) {
            return false;
        }
        // The raw query string, not the parsed one: "?page=2&x", "?page[]=2" or "?page=2&page=3" are other spellings.
        $query = (string) $request->server->get('QUERY_STRING', '');
        if ($query === '') {
            return true;
        }

        return $paged && str_starts_with($query, 'page=') && preg_match(self::CANONICAL_PAGE, substr($query, 5)) === 1;
    }

    private function key(Request $request): string
    {
        // Eligible requests have a canonical path and at most "page=N"; a story page also carries its own generation.
        $story = $request->route()?->getName() === 'article' ? PageCache::storyGeneration((string) $request->route('slug')) : '';

        return 'page:'.$this->content->version().':'.sha1(implode('|', [
            (string) config('site.asset_version'), $request->getSchemeAndHttpHost(), $request->getBaseUrl(), $request->getPathInfo(),
            (string) $request->server->get('QUERY_STRING', ''), $story,
        ]));
    }

    /** @phpstan-assert-if-true HtmlResponse $response */
    private function storable(Request $request, Response $response): bool
    {
        // Stored from GET only: a story page built for a HEAD request has not counted a reading (see 'counts').
        if (! $request->isMethod('GET') || ! $response instanceof HtmlResponse || $response->getStatusCode() !== 200) {
            return false;
        }
        if (! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }
        if ($response->headers->getCookies() !== [] || Cookie::getQueuedCookies() !== [] || $response->headers->hasCacheControlDirective('no-store')) {
            return false;
        }
        if ($request->attributes->get(self::PERSONAL) === true) {
            return false;
        }
        $session = $request->session();

        // Still a reader who is not signed in, and the page added no one-time message of its own.
        return $request->user() === null && ! $session->has('reader_hash') && empty($session->get('_flash.new')) && ! $session->has('errors');
    }

    /**
     * Headers a page may set itself that are not kept with it: those of the reader (cookies), of the moment (Date) or
     * worked out again when the copy is served. Every other header the page set (X-Robots-Tag, Link, ...) is kept.
     */
    private const NOT_KEPT = ['set-cookie', 'date', 'cache-control', 'content-length', 'x-page-cache'];

    /** @return array{html: string, type: string, headers: array<string, list<string|null>>, comments: list<int>, counts: ?int}|null */
    private function template(Request $request, HtmlResponse $response): ?array
    {
        $html = (string) $response->getContent();
        $token = (string) $request->session()->token();
        $csrfHole = PageCache::hole('csrf');
        if ($token === '' || str_contains($html, $csrfHole)) {
            return null;
        }
        $html = str_replace($token, $csrfHole, $html);
        $comments = [];
        foreach (CommentGuard::issued() as $issued => $articleId) {
            $html = str_replace($issued, PageCache::hole('comment:'.$articleId), $html);
            $comments[] = $articleId;
        }
        $packed = PageCache::pack($html);
        if ($packed === null) {
            return null; // larger than site.page_cache_max_kb compressed: served, not kept
        }

        $counts = $request->attributes->get(ArticleViewCounter::ATTRIBUTE);

        return [
            'html' => $packed,
            'type' => (string) $response->headers->get('Content-Type'),
            'headers' => array_filter($response->headers->allPreserveCaseWithoutCookies(),
                fn (string $name) => ! in_array(strtolower($name), self::NOT_KEPT, true), ARRAY_FILTER_USE_KEY),
            'comments' => array_values(array_unique($comments)),
            // A story page: each serving counts as a reading. HEAD requests build pages but are not counted.
            'counts' => is_int($counts) ? $counts : null,
        ];
    }

    /** @param  array{html: string, type?: string, headers?: array<string, list<string|null>>, comments?: list<int>}  $entry */
    private function serve(Request $request, string $html, array $entry): HtmlResponse
    {
        $html = str_replace(PageCache::hole('csrf'), (string) $request->session()->token(), $html);
        foreach ($entry['comments'] ?? [] as $articleId) {
            // A fresh signed token for this reader (each is accepted once); the comment form and the report forms of a
            // story share it, as when the page is built (comments.js solves one challenge for all of them).
            $html = str_replace(PageCache::hole('comment:'.$articleId), app(CommentGuard::class)->issueTokenForArticle((int) $articleId), $html);
        }

        $response = new HtmlResponse($html, 200, $entry['headers'] ?? []);
        if (! $response->headers->has('Content-Type')) {
            $response->headers->set('Content-Type', $entry['type'] ?? 'text/html; charset=UTF-8');
        }

        return $response;
    }

    private function mark(Response $response, string $state): Response
    {
        $response->headers->set(self::HEADER, $state);

        return $response;
    }
}
