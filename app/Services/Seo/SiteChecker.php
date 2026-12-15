<?php

namespace App\Services\Seo;

use App\Http\Middleware\ResolveRedirects;
use App\Models\Article;
use App\Models\ArticleSource;
use App\Services\Analytics\ArticleViewCounter;
use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\PublicCopy;
use App\Services\Newsroom\RegistrableDomain;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Deterministic site checks behind the seo:* commands (SEO programme, phase 13). Every page is rendered inside the
 * application through the HTTP kernel, exactly as a reader would get it, but without the network: these checks never
 * fetch an outside address, so they cannot be pointed at another server (no SSRF) and never visit a movement's website
 * (MV-10). Outside links are only counted, and reported if they point at a movement's website; an outside address is
 * printed only when it is not, or does not carry, a movement's website. Reader counts are not touched: while the checks
 * run, the story-view counter (ArticleViewCounter, also used by the page cache) is replaced by one that records nothing,
 * and the browser beacon behind reader analytics does not run here. The checks write nothing to the database.
 *
 * Findings: severity "error" (broken for readers or Google), "warn" (worth fixing), "info".
 */
class SiteChecker
{
    public const CHECKS = ['sitemaps', 'pages', 'schema', 'links', 'images', 'content'];

    public const SITEMAP_MAX_URLS = 50000;

    public const NEWS_MAX_URLS = 1000;

    public const NEWS_MAX_AGE_HOURS = 48;

    /** @var list<array{severity: string, check: string, code: string, url: string, message: string}> */
    private array $findings = [];

    /** @var array<string, array{status: int, location: ?string, body: string, type: string, robots: string}> pages already rendered (bodies are not kept) */
    private array $rendered = [];

    /** @var list<string>|null */
    private ?array $movementDomains = null;

    private string $host = '';

    public function __construct(private readonly SeoAuditor $auditor) {}

    /**
     * @param  list<string>  $only  checks to run (empty: all)
     * @return array{findings: list<array{severity: string, check: string, code: string, url: string, message: string, fingerprint: string}>, stats: array<string, int>}
     */
    public function run(array $only = [], int $limit = 200): array
    {
        $this->findings = [];
        $this->rendered = [];
        $this->host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $only = $only === [] ? self::CHECKS : array_values(array_intersect(self::CHECKS, $only));

        // A page rendered for checking is not a reading: no story-view counts while the checks run.
        $counter = app()->bound(ArticleViewCounter::class) ? app(ArticleViewCounter::class) : null;
        app()->instance(ArticleViewCounter::class, new class extends ArticleViewCounter
        {
            public function count(int $articleId, bool $bot): void {}
        });
        try {
            return $this->checks($only, $limit);
        } finally {
            if ($counter !== null) {
                app()->instance(ArticleViewCounter::class, $counter);
            } else {
                app()->forgetInstance(ArticleViewCounter::class);
            }
        }
    }

    /**
     * @param  list<string>  $only
     * @return array{findings: list<array{severity: string, check: string, code: string, url: string, message: string, fingerprint: string}>, stats: array<string, int>}
     */
    private function checks(array $only, int $limit): array
    {
        $stats = ['pages_rendered' => 0, 'sitemap_urls' => 0, 'news_urls' => 0, 'internal_links' => 0, 'outside_links' => 0];

        $urls = $this->sitemapUrls($stats, in_array('sitemaps', $only, true));
        $pages = $this->pagesToCheck($urls, max(1, $limit));
        if (array_intersect(['pages', 'schema', 'links', 'images'], $only) !== []) {
            $this->checkPages($pages, $only, $limit, $stats);
        }
        if (in_array('content', $only, true)) {
            $this->checkContent($limit);
        }
        $stats['pages_rendered'] = count($this->rendered);

        // Numbers in a message (counts, lengths, sizes) do not make a finding new: "same title as 2 pages" and "... 3 pages"
        // are the same finding.
        // A link finding is the same finding whichever page is named first in "Linked from ...": it is keyed by the
        // linked address alone.
        $findings = array_map(fn (array $f) => $f + ['fingerprint' => substr(sha1($f['check'].'|'.$f['code'].'|'.$f['url'].(str_starts_with($f['code'], 'link.') ? '' : '|'.preg_replace('/\d+/', '#', $f['message']))), 0, 16)], $this->findings);
        usort($findings, fn ($a, $b) => [self::rank($a['severity']), $a['check'], $a['url']] <=> [self::rank($b['severity']), $b['check'], $b['url']]);

        return ['findings' => $findings, 'stats' => $stats];
    }

    /**
     * The sitemap addresses a limited run renders. The sitemaps list stories oldest first, so slicing them would check the
     * oldest stories and never today's. Instead about half the limit goes to the newest stories (by publication time) and
     * the rest to the other pages in sitemap order (home, sections, topics, people, countries first); whatever one side
     * does not use goes to the other.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private function pagesToCheck(array $urls, int $limit): array
    {
        $listed = array_flip($urls);
        $stories = [];
        foreach (Article::query()->indexable()->orderByDesc('publish_at')->orderByDesc('id')->pluck('slug') as $slug) {
            $url = route('article', $slug);
            if (isset($listed[$url])) {
                $stories[$url] = true;
            }
        }
        $others = array_values(array_filter($urls, fn (string $url) => ! isset($stories[$url])));
        $stories = array_keys($stories);

        $storyShare = min(count($stories), intdiv($limit + 1, 2));
        $otherShare = min(count($others), $limit - $storyShare);
        $storyShare = min(count($stories), $limit - $otherShare);

        return array_merge(array_slice($others, 0, $otherShare), array_slice($stories, 0, $storyShare));
    }

    /** @return list<string> page addresses listed in the sitemaps, pages shard first */
    private function sitemapUrls(array &$stats, bool $report): array
    {
        $urls = [];
        $index = $this->render(url('/sitemap.xml'));
        $xml = $this->xml($index['body']);
        if ($index['status'] !== 200 || $xml === null) {
            $report && $this->add('error', 'sitemaps', 'sitemap.index-unreadable', url('/sitemap.xml'), 'The sitemap index did not load as XML (status '.$index['status'].').');

            return [];
        }
        foreach ($this->nodes($xml, '//sm:sitemap/sm:loc') as $loc) {
            $shard = trim($loc->textContent);
            if (! $this->ownAddress($shard)) {
                $report && $this->add('error', 'sitemaps', 'sitemap.foreign-shard', $this->printable($shard), 'The sitemap index lists an address on another website.');

                continue;
            }
            $page = $this->render($shard);
            $doc = $this->xml($page['body']);
            if ($page['status'] !== 200 || $doc === null) {
                $report && $this->add('error', 'sitemaps', 'sitemap.shard-unreadable', $shard, 'Sitemap did not load as XML (status '.$page['status'].').');

                continue;
            }
            $entries = $this->nodes($doc, '//sm:url');
            if (count($entries) > self::SITEMAP_MAX_URLS) {
                $report && $this->add('error', 'sitemaps', 'sitemap.too-many', $shard, count($entries).' addresses; Google reads at most '.self::SITEMAP_MAX_URLS.' per sitemap.');
            }
            foreach ($entries as $entry) {
                $loc = trim((string) $this->first($doc, 'sm:loc', $entry)?->textContent);
                $lastmod = trim((string) $this->first($doc, 'sm:lastmod', $entry)?->textContent);
                if ($report) {
                    $this->checkSitemapEntry($shard, $loc, $lastmod, isset($urls[$loc]));
                    foreach ($this->nodes($doc, 'image:image/image:loc', $entry) as $image) {
                        if (! $this->ownAddress(trim($image->textContent))) {
                            $this->add('warn', 'sitemaps', 'sitemap.foreign-image', $this->printable($loc), 'Image sitemap entry on another website: '.$this->printable(trim($image->textContent)));
                        }
                    }
                }
                $urls[$loc] = true;
            }
        }
        $stats['sitemap_urls'] = count($urls);

        if ($report) {
            $this->checkNewsSitemap($stats);
        }

        return array_keys($urls);
    }

    private function checkSitemapEntry(string $shard, string $loc, string $lastmod, bool $duplicate): void
    {
        if ($loc === '' || ! $this->ownAddress($loc)) {
            $this->add('error', 'sitemaps', 'sitemap.foreign-url', $this->printable($loc ?: $shard), 'Sitemap lists an address that is not on this website.');
        } elseif (str_starts_with((string) config('app.url'), 'https://') && ! str_starts_with($loc, 'https://')) {
            $this->add('error', 'sitemaps', 'sitemap.http-url', $loc, 'Sitemap lists an http address on an https website.');
        }
        if ($duplicate) {
            $this->add('warn', 'sitemaps', 'sitemap.duplicate', $loc, 'Listed more than once across the sitemaps.');
        }
        if ($lastmod !== '') {
            $time = strtotime($lastmod);
            if ($time === false || ! preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?([+-]\d{2}:\d{2}|Z))?$/', $lastmod)) {
                $this->add('error', 'sitemaps', 'sitemap.bad-lastmod', $loc, 'lastmod "'.$lastmod.'" is not a W3C date.');
            } elseif ($time > time() + 300) {
                $this->add('error', 'sitemaps', 'sitemap.future-lastmod', $loc, 'lastmod is in the future ('.$lastmod.').');
            }
        }
    }

    private function checkNewsSitemap(array &$stats): void
    {
        $address = url('/news-sitemap.xml');
        $page = $this->render($address);
        $doc = $this->xml($page['body']);
        if ($page['status'] !== 200 || $doc === null) {
            $this->add('error', 'sitemaps', 'news.unreadable', $address, 'The news sitemap did not load as XML (status '.$page['status'].').');

            return;
        }
        $entries = $this->nodes($doc, '//sm:url');
        $stats['news_urls'] = count($entries);
        if (count($entries) > self::NEWS_MAX_URLS) {
            $this->add('error', 'sitemaps', 'news.too-many', $address, count($entries).' stories; Google News reads at most '.self::NEWS_MAX_URLS.'.');
        }
        foreach ($entries as $entry) {
            $loc = trim((string) $this->first($doc, 'sm:loc', $entry)?->textContent);
            $date = trim((string) $this->first($doc, 'news:news/news:publication_date', $entry)?->textContent);
            $title = trim((string) $this->first($doc, 'news:news/news:title', $entry)?->textContent);
            if (! $this->ownAddress($loc)) {
                $this->add('error', 'sitemaps', 'news.foreign-url', $this->printable($loc ?: $address), 'News sitemap lists an address that is not on this website.');
            }
            if ($title === '') {
                $this->add('error', 'sitemaps', 'news.no-title', $loc, 'News sitemap entry has no title.');
            }
            $time = strtotime($date);
            if ($date === '' || $time === false) {
                $this->add('error', 'sitemaps', 'news.bad-date', $loc, 'News sitemap entry has no valid publication date.');
            } elseif ($time < time() - self::NEWS_MAX_AGE_HOURS * 3600) {
                $this->add('warn', 'sitemaps', 'news.too-old', $loc, 'First published more than two days ago ('.$date.'); Google News ignores it.');
            }
        }
    }

    /** @param  list<string>  $pages */
    private function checkPages(array $pages, array $only, int $limit, array &$stats): void
    {
        $titles = [];
        $descriptions = [];
        $links = [];
        foreach ($pages as $address) {
            $page = $this->render($address);
            if ($page['status'] !== 200) {
                in_array('pages', $only, true) && $this->add('error', 'pages', 'page.status', $this->printable($address), 'Listed in the sitemap but answers '.$page['status'].($page['location'] ? ' (to '.$this->printable($page['location']).')' : '').'.');

                continue;
            }
            $doc = $this->html($page['body']);
            if (in_array('pages', $only, true)) {
                $this->checkHead($doc, $address, $page['robots'], $titles, $descriptions);
            }
            if (in_array('schema', $only, true)) {
                $this->checkSchema($doc, $address);
            }
            if (in_array('images', $only, true)) {
                $this->checkImages($doc, $address);
            }
            foreach ($this->nodes($doc, '//a[@href]') as $a) {
                $links[] = [$address, trim($a->getAttribute('href'))];
            }
        }
        foreach (['title' => $titles, 'description' => $descriptions] as $what => $seen) {
            foreach ($seen as $text => $addresses) {
                if (count($addresses) > 1) {
                    foreach ($addresses as $address) {
                        $this->add('warn', 'pages', 'page.duplicate-'.$what, $address, 'Same '.$what.' as '.(count($addresses) - 1).' other page(s): "'.mb_strimwidth($text, 0, 80, '…').'"');
                    }
                }
            }
        }
        if (in_array('links', $only, true)) {
            $this->checkLinks($links, $limit, $stats);
        }
    }

    /**
     * @param  array<string, list<string>>  $titles
     * @param  array<string, list<string>>  $descriptions
     */
    private function checkHead(DOMDocument $doc, string $address, string $robotsHeader, array &$titles, array &$descriptions): void
    {
        $canonicals = $this->nodes($doc, '//link[@rel="canonical"]');
        if (count($canonicals) !== 1) {
            $this->add('error', 'pages', 'page.canonical-count', $address, count($canonicals).' canonical links; a page needs exactly one.');
        } elseif (($canonical = $canonicals[0]->getAttribute('href')) !== $address) {
            $this->add('error', 'pages', 'page.canonical-mismatch', $address, 'Listed in the sitemap, but its canonical address is '.$this->printable($canonical).'.');
        }
        $robots = strtolower((string) $this->first($doc, '//meta[@name="robots"]')?->getAttribute('content').' '.$robotsHeader);
        if (str_contains($robots, 'noindex')) {
            $this->add('error', 'pages', 'page.noindex-in-sitemap', $address, 'Listed in the sitemap but asks Google not to index it.');
        }
        $title = trim((string) $this->first($doc, '//head/title')?->textContent);
        if ($title === '') {
            $this->add('error', 'pages', 'page.no-title', $address, 'The page has no title.');
        } else {
            $titles[mb_strtolower($title)][] = $address;
        }
        $description = trim((string) $this->first($doc, '//meta[@name="description"]')?->getAttribute('content'));
        if ($description === '') {
            $this->add('warn', 'pages', 'page.no-description', $address, 'The page has no meta description.');
        } else {
            $descriptions[mb_strtolower($description)][] = $address;
        }
        $h1 = count($this->nodes($doc, '//h1'));
        if ($h1 !== 1) {
            $this->add('warn', 'pages', 'page.h1-count', $address, $h1.' main headings (h1); one is expected.');
        }
        if ($this->first($doc, '//meta[@property="og:image"]') === null && str_contains($address, '/news/')) {
            $this->add('warn', 'pages', 'page.no-og-image', $address, 'Story has no sharing image (og:image).');
        }
    }

    private function checkSchema(DOMDocument $doc, string $address): void
    {
        $blocks = $this->nodes($doc, '//script[@type="application/ld+json"]');
        if ($blocks === []) {
            $this->add('warn', 'schema', 'schema.none', $address, 'No structured data on the page.');

            return;
        }
        foreach ($blocks as $block) {
            try {
                $data = json_decode($block->textContent, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $this->add('error', 'schema', 'schema.invalid-json', $address, 'Structured data is not valid JSON: '.$e->getMessage());

                continue;
            }
            if (! is_array($data) || ! str_contains((string) ($data['@context'] ?? ''), 'schema.org')) {
                $this->add('error', 'schema', 'schema.no-context', $address, 'Structured data without a schema.org @context.');

                continue;
            }
            $nodes = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : [$data];
            foreach ($nodes as $node) {
                if (! is_array($node) || ! isset($node['@type'])) {
                    $this->add('error', 'schema', 'schema.no-type', $address, 'A structured data item has no @type.');

                    continue;
                }
                $types = (array) $node['@type'];
                if (array_intersect($types, ['NewsArticle', 'Article', 'AnalysisNewsArticle', 'OpinionNewsArticle', 'BackgroundNewsArticle', 'ReportageNewsArticle', 'LiveBlogPosting']) !== []) {
                    foreach (['headline', 'datePublished', 'author', 'publisher'] as $field) {
                        if (empty($node[$field])) {
                            $this->add('error', 'schema', 'schema.article-missing-'.$field, $address, implode('/', $types).' has no '.$field.'.');
                        }
                    }
                    if (empty($node['image'])) {
                        $this->add('warn', 'schema', 'schema.article-no-image', $address, implode('/', $types).' has no image.');
                    }
                    if (isset($node['headline']) && mb_strlen((string) $node['headline']) > 110) {
                        $this->add('warn', 'schema', 'schema.headline-long', $address, 'Structured-data headline is longer than 110 characters.');
                    }
                }
            }
            array_walk_recursive($data, function ($value) use ($address) {
                if (is_string($value) && preg_match('#^https?://#i', $value) && $this->namesMovementSite($value)) {
                    $this->add('error', 'schema', 'schema.movement-address', $address, 'Structured data contains a movement website address (MV-10).');
                }
            });
        }
    }

    private function checkImages(DOMDocument $doc, string $address): void
    {
        foreach ($this->nodes($doc, '//img') as $img) {
            $src = $this->printable($img->getAttribute('src'));
            if (! $img->hasAttribute('alt')) {
                $this->add('warn', 'images', 'image.no-alt', $address, 'Image without alt text: '.$src);
            }
            if (! $img->hasAttribute('width') || ! $img->hasAttribute('height')) {
                $this->add('warn', 'images', 'image.no-size', $address, 'Image without width and height (the page can jump while loading): '.$src);
            }
        }
    }

    /** @param  list<array{0: string, 1: string}>  $links */
    private function checkLinks(array $links, int $limit, array &$stats): void
    {
        $targets = [];
        foreach ($links as [$from, $href]) {
            if ($href === '' || str_starts_with($href, '#') || preg_match('#^(mailto|tel|javascript|data):#i', $href)) {
                continue;
            }
            $absolute = str_starts_with($href, '//') ? 'https:'.$href : (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) ? $href : url($href));
            if ($this->ownAddress($absolute)) {
                $target = strtok($absolute, '#');
                $targets[$target][] = $from;
            } else {
                $stats['outside_links']++;
                if ($this->namesMovementSite($absolute)) {
                    $this->add('error', 'links', 'link.movement-site', $from, 'Links to a movement website (MV-10). The link is reported here and was not followed.');
                }
            }
        }
        $stats['internal_links'] = count($targets);
        $checked = 0;
        foreach ($targets as $target => $from) {
            if ($checked >= $limit && ! isset($this->rendered[$target])) {
                continue;
            }
            $checked++;
            $where = $this->printable($from[0]).(count($from) > 1 ? ' and '.(count($from) - 1).' other page(s)' : '');
            // Uploaded media and other files are served by the web server, not the application, so they are looked up on
            // disk: rendering them would answer 404 for a file that readers can download.
            $file = $this->publicFile($target);
            if ($file !== null) {
                if (! $file) {
                    $this->add('error', 'links', 'link.broken', $target, 'Linked from '.$where.' but the file is not on the server.');
                }

                continue;
            }
            $page = $this->render($target);
            if ($page['status'] >= 400) {
                $this->add('error', 'links', 'link.broken', $target, 'Linked from '.$where.' but answers '.$page['status'].'.');
            } elseif ($page['status'] >= 300 && $page['location'] !== null && $this->ownAddress($page['location'])) {
                $next = $this->render($page['location']);
                if ($next['status'] >= 300) {
                    $this->add('error', 'links', 'link.redirect-chain', $target, 'Linked from '.$where.'; it redirects to '.$this->printable($page['location']).', which answers '.$next['status'].'.');
                } elseif (! str_contains($target, '?')) {
                    $this->add('info', 'links', 'link.redirects', $target, 'Linked from '.$where.'; it forwards to '.$this->printable($page['location']).'. Linking the final address saves a step.');
                }
            }
        }
    }

    /**
     * Whether a file the web server serves directly exists: true or false for an uploaded file (public disk) or a file in
     * public/, null for any other address (a page, which is rendered instead). An address that climbs out of its folder
     * ("..") is never looked up.
     */
    private function publicFile(string $address): ?bool
    {
        $path = rawurldecode((string) parse_url($address, PHP_URL_PATH));
        if ($path === '' || $path === '/' || str_contains($path, '..') || str_contains($path, "\0")) {
            return null;
        }
        $media = (string) parse_url((string) config('filesystems.disks.public.url'), PHP_URL_PATH);
        $media = rtrim($media === '' ? '/storage' : $media, '/').'/';
        if (str_starts_with($path, $media) && strlen($path) > strlen($media)) {
            return Storage::disk('public')->exists(substr($path, strlen($media)));
        }

        return is_file(public_path(ltrim($path, '/'))) ? true : null;
    }

    private function checkContent(int $limit): void
    {
        $result = $this->auditor->run();
        foreach ($result['site'] as $check) {
            if ($check['level'] !== 'ok') {
                $this->add($check['level'], 'content', 'site', url('/'), $check['message']);
            }
        }
        foreach ($result['articles']->take(max(1, $limit)) as $row) {
            foreach ($row['issues'] as [$level, $message]) {
                $this->add($level, 'content', 'article', $row['article']->url(), $message);
            }
        }
    }

    /**
     * Render one page of this site. The body is returned to the caller once and not kept, so a large run does not hold
     * every page in memory; a second request for the same address returns the status only.
     *
     * @return array{status: int, location: ?string, body: string, type: string, robots: string}
     */
    private function render(string $address): array
    {
        if (isset($this->rendered[$address])) {
            return $this->rendered[$address];
        }
        $kernel = app(Kernel::class);
        // "bot" in the user agent: anything that classifies visitors files these renders under automated traffic.
        $request = Request::create($address, 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html,application/xml', 'HTTP_USER_AGENT' => 'NaijaMirror-SeoCheck-bot/1 (internal)']);
        // A link to an old address in the redirects table is answered as for a reader, but no hit is counted.
        $request->attributes->set(ResolveRedirects::UNCOUNTED, true);
        try {
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            $result = [
                'status' => $response->getStatusCode(),
                'location' => $response->headers->get('Location'),
                'body' => (string) $response->getContent(),
                'type' => (string) $response->headers->get('Content-Type'),
                'robots' => (string) $response->headers->get('X-Robots-Tag'),
            ];
        } catch (\Throwable) {
            $result = ['status' => 500, 'location' => null, 'body' => '', 'type' => '', 'robots' => ''];
        }
        $this->rendered[$address] = ['body' => ''] + $result;

        return $result;
    }

    private function ownAddress(string $address): bool
    {
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));

        return $host !== '' && $host === $this->host && in_array(strtolower((string) parse_url($address, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    /**
     * Whether an address is, or carries, a movement's website (the reader pages' own MV-10 rules): its host on the known
     * list or marked by staff or the newsroom, or such a website named anywhere in it (path, query, user name; an address
     * on this site too, and relative or unreadable addresses as text).
     */
    private function namesMovementSite(string $address): bool
    {
        $this->movementDomains ??= ArticleSource::readerAddresses(
            ArticleSource::movementDomainsIn(ArticleSource::query()->where('on_movement_site', true)->get())
        );
        $host = parse_url($address, PHP_URL_HOST);
        if (is_string($host) && $host !== '' && strtolower($host) !== $this->host) {
            if (DeskSections::isMovementHost($host)) {
                return true;
            }
            $normal = RegistrableDomain::normalHost($host);
            foreach ($this->movementDomains as $domain) {
                if (RegistrableDomain::hostMatches($host, $domain) || RegistrableDomain::hostMatches($normal, $domain)) {
                    return true;
                }
            }
        }

        return PublicCopy::namedInAddress($address, $this->movementDomains) !== null;
    }

    /** An address as it may appear in a report: never a movement's website, nor an address carrying one (MV-10). */
    private function printable(string $address): string
    {
        return $this->namesMovementSite($address) ? '[movement website address withheld]' : $address;
    }

    private function add(string $severity, string $check, string $code, string $url, string $message): void
    {
        $url = $this->printable($url);
        $this->findings[] = compact('severity', 'check', 'code', 'url', 'message');
    }

    private static function rank(string $severity): int
    {
        return ['error' => 0, 'warn' => 1, 'info' => 2][$severity] ?? 3;
    }

    private function xml(string $body): ?DOMDocument
    {
        if (trim($body) === '') {
            return null;
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $ok ? $doc : null;
    }

    private function html(string $body): DOMDocument
    {
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $doc;
    }

    /** @return list<DOMElement> */
    private function nodes(DOMDocument $doc, string $query, ?\DOMNode $context = null): array
    {
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('sm', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xpath->registerNamespace('news', 'http://www.google.com/schemas/sitemap-news/0.9');
        $xpath->registerNamespace('image', 'http://www.google.com/schemas/sitemap-image/1.1');
        $list = $xpath->query($query, $context);

        return $list === false ? [] : array_values(array_filter(iterator_to_array($list), fn ($n) => $n instanceof DOMElement));
    }

    private function first(DOMDocument $doc, string $query, ?\DOMNode $context = null): ?DOMElement
    {
        return $this->nodes($doc, $query, $context)[0] ?? null;
    }
}
