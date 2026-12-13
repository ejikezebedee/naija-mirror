<?php

namespace App\Http\Middleware;

use App\Services\Analytics\ArticleViewCounter;
use App\Services\Analytics\BotDetector;
use App\Services\Comments\CommentGuard;
use App\Services\ContentCache;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HtmlResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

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
 *  - no query string other than a page number (search, comment sorting, replies, signed previews, tracking tags ...);
 *  - the page came back 200, as HTML, without setting a cookie or asking not to be stored.
 * Publishing, editing, unpublishing and the front-page builder bump ContentCache's version, which is part of the key,
 * so an editorial change shows at once; everything else (new comments, scheduled stories) within the TTL. The asset
 * version is in the key too, so a release with new templates or styles never serves pages built by the old one.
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

    private const CSRF_HOLE = '@@nm-csrf-token@@';

    private const COMMENT_HOLE = '@@nm-comment-token:%d@@';

    public function __construct(private readonly ContentCache $content) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->eligible($request)) {
            return $this->mark($next($request), 'bypass');
        }

        $key = $this->key($request);
        $entry = Cache::get($key);
        if (is_array($entry) && is_string($entry['html'] ?? null)) {
            if (is_int($entry['counts'] ?? null) && $request->isMethod('GET')) {
                app(ArticleViewCounter::class)->count($entry['counts'], app(BotDetector::class)->isBot($request->userAgent()));
            }

            return $this->mark($this->serve($request, $entry), 'hit');
        }

        CommentGuard::forgetIssued();
        $response = $next($request);
        $entry = $this->storable($request, $response) ? $this->template($request, $response) : null;
        if ($entry === null) {
            return $this->mark($response, 'bypass');
        }
        Cache::put($key, $entry, max(1, (int) config('site.page_cache_ttl', 60)));

        return $this->mark($response, 'miss');
    }

    private function eligible(Request $request): bool
    {
        if (! config('site.page_cache', true) || ! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return false;
        }
        if ($request->user() !== null || ! $request->hasSession()) {
            return false;
        }
        $session = $request->session();
        if (! empty($session->get('_flash.old')) || ! empty($session->get('_flash.new')) || $session->has('errors') || $session->has('_old_input')) {
            return false;
        }
        $query = $request->query();
        unset($query['page']);
        $page = $request->query('page');

        return $query === [] && ($page === null || (is_string($page) && ctype_digit($page) && strlen($page) <= 6));
    }

    private function key(Request $request): string
    {
        $page = $request->query('page');

        return 'page:'.$this->content->version().':'.sha1((string) config('site.asset_version').'|'.$request->getSchemeAndHttpHost().'|'.$request->getPathInfo().'|'.($page ?? ''));
    }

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
        return $request->user() === null && empty($session->get('_flash.new')) && ! $session->has('errors');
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
        if ($token === '' || str_contains($html, self::CSRF_HOLE)) {
            return null;
        }
        $html = str_replace($token, self::CSRF_HOLE, $html);
        $comments = [];
        foreach (CommentGuard::issued() as $issued => $articleId) {
            $html = str_replace($issued, sprintf(self::COMMENT_HOLE, $articleId), $html);
            $comments[] = $articleId;
        }

        $counts = $request->attributes->get(ArticleViewCounter::ATTRIBUTE);

        return [
            'html' => $html,
            'type' => (string) $response->headers->get('Content-Type'),
            'headers' => array_filter($response->headers->allPreserveCaseWithoutCookies(),
                fn (string $name) => ! in_array(strtolower($name), self::NOT_KEPT, true), ARRAY_FILTER_USE_KEY),
            'comments' => array_values(array_unique($comments)),
            // A story page: each serving counts as a reading. HEAD requests build pages but are not counted.
            'counts' => is_int($counts) ? $counts : null,
        ];
    }

    /** @param  array{html: string, type?: string, headers?: array<string, list<string|null>>, comments?: list<int>}  $entry */
    private function serve(Request $request, array $entry): HtmlResponse
    {
        $html = str_replace(self::CSRF_HOLE, (string) $request->session()->token(), $entry['html']);
        foreach ($entry['comments'] ?? [] as $articleId) {
            // A fresh signed token for this reader (each is accepted once); the comment form and the report forms of a
            // story share it, as when the page is built (comments.js solves one challenge for all of them).
            $html = str_replace(sprintf(self::COMMENT_HOLE, $articleId), app(CommentGuard::class)->issueTokenForArticle((int) $articleId), $html);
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
