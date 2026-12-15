<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;
use App\Services\Content\ContentRenderer;

/**
 * What text readers see about a story may never contain (MV-10: a movement's website is never linked or named, nor the
 * address of a source we do not link), with one check for every reader-visible string: source titles, publishers,
 * "carried by" names, correction notes and the newsroom's list of uncovered stories (round 8 of PR 62), and a fact check's
 * claim, claimant, explanation and "where the claim was made" link, and live updates (headline and body, and their links).
 *
 * Two kinds of term:
 * - addresses: the known movement list (config autonomist_movements.movement_domains) and the story's movement websites
 *   (ArticleSource::movementDomainsIn), each with its subdomains (ArticleSource::readerAddresses);
 * - paths: the host and path of each source readers see unlinked ("facebook.com/ipob/posts/1"), with or without the
 *   scheme, "www.", a mobile label ("m.", "web."), a port or a trailing dot, and with "//", "/./" and "/../" read as a
 *   browser reads them (pagesOf()). A shared host or an independent outlet may be named (vanguardngr.com, facebook.com),
 *   but never the page we keep unlinked.
 *
 * Each is checked when text is saved (the staff and newsroom correction forms, the source form, the fact check and live
 * update forms), and again whenever it is shown, because a website can be marked as a movement's, or added to the known
 * list, after the text was saved, and a correction is permanent.
 */
final class ReaderText
{
    /** What readers see in place of a note (a correction, a fact check's text) that names a term in a way the page cannot cut out cleanly. */
    public const WITHHELD_NOTE = 'This note is not shown: it named the address of a website or page we do not link.';

    /** What readers see in place of a live update that names a term in a way the page cannot cut out cleanly. */
    public const WITHHELD_UPDATE = 'This update is not shown: it named the address of a website or page we do not link.';

    /** What readers see in place of a live update's headline that names a term in a way the page cannot cut out cleanly. */
    public const WITHHELD_HEADLINE = 'Headline not shown: it named the address of a website or page we do not link.';

    /** What replaces an address cut out of a correction note. */
    public const WITHHELD_ADDRESS = '[address not shown]';

    /**
     * @param  list<string>  $addresses  ArticleSource::readerAddresses() of the story
     * @param  list<string>  $paths  host and path of each source readers see unlinked
     * @param  array<string, string>  $pageLabels  each of $paths with the first written form of its source's page
     */
    public function __construct(public readonly array $addresses, public readonly array $paths, array $pageLabels = [])
    {
        $this->pageLabels = $pageLabels;
    }

    /** Each of $paths with the first written form of its source's page, to name it to staff (pageIn()). @var array<string, string> */
    private array $pageLabels;

    /** $paths, each with its label, made the first time named() needs it. @var array<string, string>|null */
    private ?array $pageSet = null;

    /** forSources() answers per collection, with what they were worked out from. @var \WeakMap<\Illuminate\Support\Collection<int, ArticleSource>, array{0: string, 1: self}>|null */
    private static ?\WeakMap $forCollections = null;

    /** @param  iterable<ArticleSource>  $sources  one story's sources */
    public static function forSources(iterable $sources): self
    {
        // One collection for the whole list, which keeps the pages ArticleSource::isShownUnlinked works out (once per list).
        $original = $sources instanceof \Illuminate\Support\Collection ? $sources : collect(is_array($sources) ? $sources : iterator_to_array($sources, false));
        $sources = array_values($original->all());
        // Worked out once per collection while its sources are unchanged: /corrections asks once per correction, and
        // corrections of one story share its sources (seventh review of PR 64, F6).
        $fingerprint = ArticleSource::listFingerprint($sources);
        $known = (self::$forCollections ??= new \WeakMap)[$original] ?? null;
        if ($known !== null && $known[0] === $fingerprint) {
            return $known[1];
        }
        $domains = ArticleSource::movementDomainsIn($sources);
        // Every source readers see unlinked, by the one rule the story page and the site list use (sixth review of PR 64).
        $labels = ArticleSource::shownUnlinkedPagesIn($original, $domains);
        $reader = new self(ArticleSource::readerAddresses($domains), array_keys($labels), $labels);
        self::$forCollections[$original] = [$fingerprint, $reader];

        return $reader;
    }

    /**
     * Labels that make a mobile mirror of a website's pages (m.facebook.com, mobile.twitter.com, m.punchng.com,
     * en.m.wikipedia.org). Read as the website itself on every host but a blogging platform's (ArticleSource::PLATFORM_ROOTS),
     * where such a label is another person's blog (mobile.substack.com is a blog of its own).
     */
    private const MIRROR_LABELS = ['m', 'mobile', 'web', 'mbasic', 'touch', 'lite'];

    /** Other names of one website: a page on the first is the same page on the second (fb.com/ipob is facebook.com/ipob). */
    private const HOST_ALIASES = ['fb.com' => 'facebook.com', 'instagr.am' => 'instagram.com', 'telegram.me' => 't.me', 'telegram.dog' => 't.me', 'x.com' => 'twitter.com'];

    /**
     * Short links whose page nobody can read from the address and that only ever lead into one platform (seventh review
     * of PR 64, F4): beside a page of that platform kept unlinked, such a link could be that page. A shortener or link
     * wrapper that may lead to any website (bit.ly, linktr.ee, lnkd.in, t.co, l.facebook.com: PublicCopy::REDIRECTORS) is
     * not here and is allowed as a link (eighth review, R7-3: the site always has some page kept unlinked, so refusing
     * those hid every staff link on them); a wrapper that carries its target is read by its target (addressesOf()), and
     * youtu.be is read (platformForms()).
     */
    private const SHORT_LINK_PLATFORMS = ['fb.watch' => 'facebook.com', 'fb.me' => 'facebook.com', 'fb.gg' => 'facebook.com',
        'vm.tiktok.com' => 'tiktok.com', 'vt.tiktok.com' => 'tiktok.com'];

    /** At most this many addresses are read out of one address (addressesOf()); one that carries more is never linked. */
    private const MOST_ADDRESSES = 16;

    /** Archives whose address carries the page in its path after a prefix (archiveTarget()). */
    private const ARCHIVE_HOSTS = ['archive.ph', 'archive.today', 'archive.is', 'archive.li', 'archive.vn', 'archive.md', 'archive.fo'];

    /**
     * Query parameters that only track a visit and never pick the page ("?utm_source=...", "?fbclid=...", "?si=..."). Short
     * names some scripts pick pages with ("t" for a forum topic, "s", "src") are not on it.
     */
    private const TRACKING_PARAMETERS = [
        'fbclid', 'gclid', 'dclid', 'msclkid', 'igshid', 'igsh', 'mibextid', 'ref', 'ref_src', 'ref_url', 'referrer', 'via',
        'si', 'feature', 'share', 'sharer', 'rdid', '__tn__', '__cft__', 'cmpid', 'ocid', 'mc_cid', 'mc_eid', '_ga', 'sfnsn',
    ];

    /**
     * Parameters that name the page itself when a query has more than one ("v" in "watch?v=x&list=y", "story_fbid" in
     * "permalink.php?story_fbid=1&id=2"), first match wins; otherwise the first parameter of the query.
     */
    private const PAGE_PARAMETERS = ['v', 'story_fbid', 'fbid', 'p', 'page_id', 'article', 'id', 't', 'topic', 'item', 'video_id',
        // A search picks its page by what is searched ("x.com/search?src=typed_query&q=%23EndSARS"; final gate of PR 64, G64-1).
        'q', 'query', 'search_query', 'keyword', 'tag'];

    /**
     * Path segments that name a kind of page, not an account: a path made only of them ("/watch", "/watch/live",
     * "/permalink.php") shows many pages, picked by the query (genericPath()).
     */
    private const GENERIC_SEGMENTS = [
        'watch', 'live', 'view', 'read', 'item', 'items', 'story', 'article', 'show', 'index', 'permalink', 'photo', 'photos',
        'video', 'videos', 'post', 'posts', 'page', 'p', 'viewtopic', 'showthread', 'node', 'default', 'home', 'media', 'reel',
        'reels', 'embed', 'v', 'profile', 'playlist', 'attribution_link',
        // Searches, hashtags and similar pages with no account, picked by their query ("x.com/search?q=%23EndSARS",
        // "youtube.com/results?search_query=x", "facebook.com/search/top?q=x"): never shortened to their path (G64-1).
        'search', 'results', 'explore', 'hashtag', 'top', 'latest', 'keyword', 'tags', 'tag', 'discover', 'trending', 'find',
    ];

    /**
     * The last path segment of a redirect endpoint ("google.com/url", "youtube.com/redirect", "vk.com/away.php"): with a
     * full address in its query it is a wrapper, whose own page is no one's (isCarrier()).
     */
    private const REDIRECT_ENDPOINTS = ['url', 'redirect', 'redir', 'away', 'out', 'outgoing', 'l', 'link', 'go', 'goto', 'r', 'exit', 'leave',
        'click', 'jump', 'external', 'redirect_to'];

    /** Hosts whose every address is a link wrapper: with an address it carries, its own page is no one's (isCarrier()). */
    private const WRAPPER_HOSTS = ['l.facebook.com', 'lm.facebook.com', 'l.instagram.com', 'l.messenger.com', 'l.wl.co', 'href.li',
        'webcache.googleusercontent.com', 'out.reddit.com', 't.umblr.com', 'away.vk.com', 'cdn.ampproject.org'];

    /** Whether a host is on a shared platform (ArticleSource::WHOLE_HOST_PLATFORMS, by any of its names). */
    private static function sharedHost(string $host): bool
    {
        $domain = RegistrableDomain::of(RegistrableDomain::normalHost($host)) ?? '';

        return in_array(self::HOST_ALIASES[$domain] ?? $domain, ArticleSource::WHOLE_HOST_PLATFORMS, true);
    }

    /** pagesOf() results already worked out in this process, by address (at most 1000). @var array<string, list<string>> */
    private static array $pages = [];

    /**
     * How the page at $url may be written in text, without the scheme or "www.". The host: as written, as compared for
     * marks (radiobiafra.blogspot.com.ng is radiobiafra.blogspot.com), without a mobile mirror label (m.facebook.com,
     * m.punchng.com, en.m.wikipedia.org; not on a blogging platform) and under the website's other name (fb.com as
     * facebook.com; hostForms()), so that every spelling is one page (MovementChecks::namedAddress also reads any subdomain
     * in front of a term). The path: percent-decoded, with repeated, "." and ".." segments resolved (collapsePath()), in the
     * form namedAddress() compares (NFKD, marks dropped). A page picked by its query, at the website's root
     * ("vanguardngr.com/?p=48211") or behind a path that names only a kind of page ("youtube.com/watch?v=X",
     * "facebook.com/watch/live/?v=1", "facebook.com/permalink.php?story_fbid=1"; genericPath()), is written with the one
     * parameter that picks it (pageParameter(): "youtube.com/watch?v=x", not the playlist it is in), never the bare
     * path, which would cut every link to it. A path that names only a kind of page with no such parameter
     * ("facebook.com/watch/?ref=saved") is no one's page and gives nothing; a script with any other name keeps its path.
     * An account's own page ("facebook.com/ipob/videos") is always its path. A form every spelling of one page on a
     * platform shares is added (platformForms(): YouTube, X and Twitter, Facebook, Telegram, Instagram, TikTok). Nothing
     * for the root itself: the website may be named.
     *
     * Every form is in lower case, the ids in a path or query too. Some ids are case-sensitive (YouTube's "watch?v=AbC1"
     * and "watch?v=abc1" are two videos), so two such pages count as one: an accepted over-block (fifth review of PR 64),
     * because it only ever unlinks more, and text is compared without regard to case anyway (MovementChecks::namedAddress).
     *
     * @return list<string>
     */
    public static function pagesOf(string $url): array
    {
        if (isset(self::$pages[$url])) {
            return self::$pages[$url];
        }
        if (count(self::$pages) >= 1000) {
            self::$pages = [];
        }

        return self::$pages[$url] = self::pagesOfUrl($url);
    }

    /** @return list<string> */
    private static function pagesOfUrl(string $url): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
            return [];
        }
        $path = (string) ($parts['path'] ?? '');
        for ($i = 0; $i < 3 && str_contains($path, '%'); $i++) {
            $path = rawurldecode($path);
        }
        $path = rtrim(self::collapsePath($path), '/');
        $query = (string) ($parts['query'] ?? '');
        $picks = self::pageParameter($query);
        $hosts = self::hostForms((string) $parts['host']);
        $tails = [];
        foreach (self::canonicalPaths(self::canonicalHost((string) $parts['host']), $path) as $form) {
            if ($form === '') {
                array_push($tails, ...($picks === null ? [] : ['/?'.$picks, '?'.$picks]));
            } elseif ($picks !== null && self::genericPath($form)) {
                array_push($tails, $form.'?'.$picks, $form.'/?'.$picks); // "watch/live?v=1" and "watch/live/?v=1" are one page
            } elseif ($picks === null && self::genericWords($form) && self::sharedHost((string) $parts['host'])) {
                // On a shared platform, a kind of page with nothing that picks one ("facebook.com/watch/?ref=saved") is no
                // one's page: naming it, or linking it, never names the source (third review of PR 64, F4). On any other
                // website ("channelstv.com/live/") it is that website's page and keeps its path (fourth review).
                continue;
            } else {
                $tails[] = $form;
            }
        }
        $pages = [];
        foreach ($hosts as $host) {
            foreach ($tails as $tail) {
                $pages[] = $host.$tail;
            }
        }
        array_push($pages, ...self::platformForms($hosts[0] ?? '', $path, $query));

        return array_values(array_unique(array_map(fn (string $page) => self::plain(strtolower($page)), $pages)));
    }

    /**
     * The other spellings of one page on the platforms that give it several (reviews of PR 64, P1 and B2), each giving a
     * form every spelling of that page shares, so that ArticleSource::onUnlinkedPage and named() find it whichever was
     * written:
     * - YouTube: one video at watch?v=, youtu.be/, /shorts/, /embed/, /live/, /v/ and youtube-nocookie.com;
     * - X and Twitter: one post at /<anyone>/status/ID, /i/status/ID and /i/web/status/ID ("twitter.com/i/web/status/ID");
     * - Facebook (and fb.com): one post at permalink.php or story.php?story_fbid=ID and /<page>/posts/ID
     *   ("facebook.com/permalink.php?story_fbid=ID"); one video at /<page>/videos/ID, /watch/?v=ID, /watch/live/?v=ID and
     *   /video.php?v=ID ("facebook.com/watch?v=ID"); one profile at profile.php?id=N and /N;
     * - Telegram: one post at t.me/s/<channel>/ID, telegram.me/<channel>/ID and t.me/<channel>/ID;
     * - Instagram (and instagr.am): one post at /p/X, /reel/X, /tv/X and /<user>/p/X ("instagram.com/p/X");
     * - TikTok: one video at /@<anyone>/video/ID and /v/ID.html ("tiktok.com/video/ID").
     *
     * @return list<string>
     */
    private static function platformForms(string $host, string $path, string $query): array
    {
        parse_str($query, $parameters);
        $parameter = fn (string $key): ?string => isset($parameters[$key]) && is_string($parameters[$key]) && $parameters[$key] !== '' ? strtolower($parameters[$key]) : null;
        $domain = RegistrableDomain::of($host) ?? $host;
        $domain = self::HOST_ALIASES[$domain] ?? $domain;
        $path = strtolower($path);
        if ($domain === 'youtube.com' && $path === '/attribution_link' && ($inner = $parameter('u')) !== null) {
            // A shared link that leads to a video ("/attribution_link?u=/watch?v=ID") is that video.
            $innerParts = parse_url($inner);
            if (! is_array($innerParts) || ! isset($innerParts['path'])) {
                return [];
            }

            return self::platformForms($host, strtolower($innerParts['path']), $innerParts['query'] ?? '');
        }
        if (in_array($domain, ['youtube.com', 'youtu.be', 'youtube-nocookie.com'], true)) {
            $id = $domain === 'youtu.be'
                ? (preg_match('#^/([\w-]{6,})$#', $path, $m) === 1 ? $m[1] : null)
                : ($path === '/watch' ? $parameter('v') : (preg_match('#^/(?:shorts|embed|live|v)/([\w-]{6,})$#', $path, $m) === 1 ? $m[1] : null));
            if ($id === null) {
                return [];
            }

            return ['youtube.com/watch?v='.$id, 'youtu.be/'.$id, 'youtube.com/shorts/'.$id, 'youtube.com/embed/'.$id, 'youtube.com/live/'.$id,
                'youtube.com/v/'.$id, 'youtube-nocookie.com/embed/'.$id];
        }
        if ($domain === 'twitter.com' && preg_match('#^/(?:(\w{1,30})/status(?:es)?|i/web/status|status(?:es)?)/(\d+)#', $path, $m) === 1) {
            $forms = [];
            foreach (['twitter.com', 'x.com'] as $site) {
                array_push($forms, $site.'/i/web/status/'.$m[2], $site.'/i/status/'.$m[2]);
                if ($m[1] !== '') {
                    $forms[] = $site.'/'.$m[1].'/status/'.$m[2];
                }
            }

            return $forms;
        }
        if ($domain === 'facebook.com') {
            $forms = [];
            $story = in_array($path, ['/permalink.php', '/story.php'], true) ? $parameter('story_fbid')
                : (preg_match('#^/[^/]+/posts/(\d+|pfbid\w+)$#', $path, $m) === 1 ? $m[1] : null);
            if ($story !== null) {
                array_push($forms, 'facebook.com/permalink.php?story_fbid='.$story, 'facebook.com/story.php?story_fbid='.$story);
            }
            if (preg_match('#^/groups/([^/]+)/(?:permalink|posts)/(\d+)$#', $path, $m) === 1) {
                array_push($forms, 'facebook.com/groups/'.$m[1].'/posts/'.$m[2], 'facebook.com/groups/'.$m[1].'/permalink/'.$m[2]);
            }
            if (in_array($path, ['/photo.php', '/photo', '/photos'], true) && ($photo = $parameter('fbid')) !== null) {
                array_push($forms, 'facebook.com/photo.php?fbid='.$photo, 'facebook.com/photo?fbid='.$photo, 'facebook.com/photo/?fbid='.$photo);
            }
            $video = in_array($path, ['/watch', '/watch/live', '/video.php'], true) ? $parameter('v')
                : (preg_match('#^/(?:[^/]+/videos/(?:[^/]+/)?|reel/)(\d+)$#', $path, $m) === 1 ? $m[1] : null);
            if ($video !== null) {
                $forms[] = 'facebook.com/watch?v='.$video;
            }
            if ($path === '/profile.php' && ($id = $parameter('id')) !== null && ctype_digit($id)) {
                array_push($forms, 'facebook.com/'.$id, 'facebook.com/profile.php?id='.$id);
            }

            return $forms;
        }
        if ($domain === 't.me' && preg_match('#^/(?:s/)?(\w+)/(\d+)$#', $path, $m) === 1) {
            return ['t.me/'.$m[1].'/'.$m[2]];
        }
        if ($domain === 'instagram.com' && preg_match('#^/(?:[\w.]+/)?(?:p|reels?|tv)/([\w-]+)$#', $path, $m) === 1) {
            return ['instagram.com/p/'.$m[1]];
        }
        if ($domain === 'tiktok.com' && preg_match('#^/(?:@[^/]+/video|v|embed(?:/v2)?)/(\d+)(?:\.html)?$#', $path, $m) === 1) {
            return ['tiktok.com/video/'.$m[1]];
        }

        return [];
    }

    /**
     * The forms of a host a page on it may be written with (pagesOf()), the widest first so that staff are told
     * "facebook.com/ipob/posts/2" whichever form they wrote: without a mobile mirror label (MIRROR_LABELS, on every host
     * but a blogging platform's), as compared for marks, as written (without "www."), and under the website's other name
     * (HOST_ALIASES: fb.com as facebook.com).
     *
     * @return list<string>
     */
    private static function hostForms(string $host): array
    {
        $raw = (string) preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
        $normal = RegistrableDomain::normalHost($raw);
        $base = $normal;
        $registrable = RegistrableDomain::of($normal);
        if ($registrable !== null && ! in_array($registrable, ArticleSource::PLATFORM_ROOTS, true)) {
            $labels = explode('.', $normal);
            $own = count($labels) - substr_count($registrable, '.') - 1; // labels in front of the registrable domain
            $kept = array_values(array_filter($labels, fn (string $label, int $i) => $i >= $own || ! in_array($label, self::MIRROR_LABELS, true), ARRAY_FILTER_USE_BOTH));
            $base = implode('.', $kept);
        }
        $hosts = [$base, $normal, $raw, self::aliased($base)];

        return array_values(array_unique(array_filter($hosts, fn ($h) => $h !== '')));
    }

    /**
     * A path as written and, where a website writes one page under two paths, in its one form too (fifth review of
     * PR 64: Telegram's preview "t.me/s/ipobchannel" is the channel "t.me/ipobchannel"), so that the pages kept unlinked
     * are written the way canonicalText() writes text.
     *
     * @return list<string>
     */
    private static function canonicalPaths(string $canonicalHost, string $path): array
    {
        $paths = [$path];
        if ((RegistrableDomain::of($canonicalHost) ?? $canonicalHost) === 't.me' && preg_match('#^/s(/[^/].*)$#i', $path, $m) === 1) {
            $paths[] = $m[1];
        }

        return $paths;
    }

    /** A host by its one name: without "www." or a mobile label, under its main name (fb.com as facebook.com). */
    private static function canonicalHost(string $host): string
    {
        return self::aliased(self::hostForms($host)[0] ?? '');
    }

    /** A host under its website's main name (HOST_ALIASES), or as it is. */
    private static function aliased(string $host): string
    {
        $domain = RegistrableDomain::of($host);

        return $domain !== null && isset(self::HOST_ALIASES[$domain]) ? substr($host, 0, -strlen($domain)).self::HOST_ALIASES[$domain] : $host;
    }

    /**
     * The parameter of a query that picks the page ("p=48211", "v=x"), percent-decoded and in lower case: the first of
     * PAGE_PARAMETERS present, else the first parameter that does not only track a visit; null when there is none.
     */
    private static function pageParameter(string $query): ?string
    {
        $picking = self::pickingParameters($query);
        foreach (self::PAGE_PARAMETERS as $key) {
            foreach ($picking as $parameter) {
                if (str_starts_with($parameter, $key.'=')) {
                    return $parameter;
                }
            }
        }

        return $picking[0] ?? null;
    }

    /**
     * The parameters of a query that may pick a page, percent-decoded and in lower case, without those that only track a
     * visit (TRACKING_PARAMETERS, "utm_...").
     *
     * @return list<string>
     */
    private static function pickingParameters(string $query): array
    {
        $picking = [];
        foreach (preg_split('/[&;]/', $query) ?: [] as $parameter) {
            for ($i = 0; $i < 3 && str_contains($parameter, '%'); $i++) {
                $parameter = rawurldecode($parameter);
            }
            $parameter = strtolower(trim($parameter));
            $key = (string) strstr($parameter.'=', '=', true);
            if ($key === '' || str_starts_with($key, 'utm_') || in_array($key, self::TRACKING_PARAMETERS, true)) {
                continue;
            }
            $picking[] = $parameter;
        }

        return array_values(array_unique($picking));
    }

    /**
     * Whether a path names only a kind of page, so its query picks the page: every segment is a GENERIC_SEGMENTS word
     * ("/watch", "/watch/live", "/photo"), or it is a script ("/permalink.php", "/forum/viewtopic.php"). A path with an
     * account in it ("/ipob/videos", "/@RadioBiafraLondon/videos") is that account's page.
     */
    private static function genericPath(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', strtolower($path)), fn (string $segment) => $segment !== ''));
        if ($segments === []) {
            return false;
        }
        if (preg_match('/\.(?:php|asp|aspx|jsp|cgi|pl|cfm)$/', (string) end($segments)) === 1) {
            return true;
        }
        return self::genericWords($path);
    }

    /** Whether every segment of a path is a GENERIC_SEGMENTS word, with or without an extension ("/watch/live", "/permalink.php"). */
    private static function genericWords(string $path): bool
    {
        $segments = array_values(array_filter(explode('/', strtolower($path)), fn (string $segment) => $segment !== ''));
        foreach ($segments as $segment) {
            if (! in_array((string) preg_replace('/\.[a-z0-9]{1,5}$/', '', $segment), self::GENERIC_SEGMENTS, true)) {
                return false;
            }
        }

        return $segments !== [];
    }

    /**
     * A path as a browser reads it: "//" as "/", "." segments dropped and ".." taking the segment before it away (never
     * the website's name). Applied to each word of a text that contains "/".
     */
    private static function collapsePath(string $path): string
    {
        // On a regex failure the text is kept as written, so it is still checked.
        return preg_replace_callback('#[^\s/]*/\S*#u', function (array $word): string {
            $segments = explode('/', (string) preg_replace('#/{2,}#', '/', $word[0]));
            // Keep the first segment (empty for a path, the website's name or "https:" in text) and, after a scheme, the name.
            $floor = str_ends_with($segments[0], ':') ? 2 : 1;
            $kept = [];
            $last = count($segments) - 1;
            foreach ($segments as $i => $segment) {
                if ($i >= $floor && ($segment === '.' || $segment === '..')) {
                    if ($segment === '..' && count($kept) > $floor) {
                        array_pop($kept);
                    }
                    if ($i === $last) {
                        $kept[] = '';
                    }

                    continue;
                }
                $kept[] = $segment;
            }

            return implode('/', $kept);
        }, $path) ?? $path;
    }

    /** A term in the form namedAddress() reads text in: NFKD, with combining marks dropped. */
    private static function plain(string $term): string
    {
        $decomposed = \Normalizer::normalize($term, \Normalizer::FORM_KD);

        return (string) preg_replace('/\p{Mn}/u', '', is_string($decomposed) ? $decomposed : $term);
    }

    /**
     * Text as compared with the page terms: a host's trailing dot or port before the path or query dropped
     * ("facebook.com.:443/ipob" is "facebook.com/ipob"), the path read as a browser reads it (collapsePath()), and each
     * address with a query written once per parameter ("youtube.com/watch?t=5&v=x" as "youtube.com/watch?t=5
     * youtube.com/watch?v=x"), so that the order of the parameters, or others added, does not hide a page picked by one.
     */
    private static function pageForm(string $text): string
    {
        // On a regex failure the text is kept as written, so it is still checked.
        $text = preg_replace('#(?<=[\p{L}\p{N}])\.?(?::\d{1,5})?(?=[/?])#u', '', $text) ?? $text;
        $text = self::collapsePath($text);

        return preg_replace_callback('/([^\s?]*)\?([^\s#]+)/u', function (array $m): string {
            $parameters = array_filter(preg_split('/[&;]/', $m[2]) ?: [], fn ($p) => $p !== '');

            return $parameters === [] ? $m[0] : implode(' ', array_map(fn ($p) => $m[1].'?'.$p, $parameters));
        }, $text) ?? $text;
    }

    /**
     * The terms of a list made by terms(), split again into addresses and pages (a page has a "/" or "?"), for callers
     * that were given the list (ArticleSource::readerText()).
     *
     * @param  list<string>  $terms
     */
    public static function ofTerms(array $terms): self
    {
        $isPage = fn (string $term): bool => str_contains($term, '/') || str_contains($term, '?');

        return new self(array_values(array_filter($terms, fn ($t) => ! $isPage($t))), array_values(array_filter($terms, $isPage)));
    }

    /** Whether a term named() returned is the page of a source readers see unlinked, not a movement's website. */
    public function isPage(string $term): bool
    {
        return in_array($term, $this->paths, true) && ! in_array($term, $this->addresses, true);
    }

    /**
     * How a term named() returned is named to staff: a movement's website, or the page of a source readers see unlinked
     * ("vanguardngr.com?p=48211" is a page, not a website).
     */
    public function label(string $term): string
    {
        return $this->isPage($term)
            ? 'the address of a source of this story that readers see unlinked ('.$term.')'
            : 'the address of a movement\'s website ('.$term.')';
    }

    /**
     * Both kinds of term, for ArticleSource::readerText() and unlinkedOrigin(), which compare text with
     * MovementChecks::namedAddress (any written form, with its subdomains).
     *
     * @return list<string>
     */
    public function terms(): array
    {
        return array_values(array_unique([...$this->addresses, ...$this->paths]));
    }

    /**
     * The first term $text names, or null: a movement's website, or the page of a source readers see unlinked (or a page
     * under it: "twitter.com/ipobusa/status/1" is under the account "twitter.com/ipobusa"). The text is read as written,
     * percent-decoded ("facebook.com%2Fipob%2Fposts%2F1") and in its canonical form (canonicalText(): defanged and
     * full-width dots read, backslashes as slashes, every host by its one name: x.com as twitter.com, fb.com and
     * m.facebook.com as facebook.com), and each address in it is looked up by every written form of its page (pageIn()),
     * the rule a linked source and a profile link use too. A page written as it is kept is named as written; one found by
     * another spelling is named by the first written form of its source's page.
     */
    public function named(string $text): ?string
    {
        if (($this->addresses === [] && $this->paths === []) || trim($text) === '') {
            return null;
        }
        $decoded = self::decoded($text);
        $forms = array_values(array_unique([$text, $decoded, self::canonicalText($text), self::canonicalText($decoded)]));
        foreach ($forms as $form) {
            // A page ends where an address would end, and also not before "_" ("watch?v=abc" is not "watch?v=abc_2").
            $named = MovementChecks::namedAddress($form, $this->addresses)
                ?? ($this->paths !== [] ? (MovementChecks::namedAddress($form, $this->paths, '_', true) ?? MovementChecks::namedAddress(self::pageForm($form), $this->paths, '_', true)) : null);
            if ($named !== null) {
                return $named;
            }
        }

        return $this->paths === [] ? null : self::pageIn($text, $this->pageSet());
    }

    /** @return array<string, string> */
    private function pageSet(): array
    {
        return $this->pageSet ??= $this->pageLabels + array_combine($this->paths, $this->paths);
    }

    /** A text percent-decoded (at most three times). */
    private static function decoded(string $text): string
    {
        for ($i = 0; $i < 3 && str_contains($text, '%'); $i++) {
            $text = rawurldecode($text);
        }

        return $text;
    }

    /**
     * A text as every check reads it (MovementChecks::readableText: entities, full-width letters, invisible characters,
     * defanged and spaced dots), with backslashes read as slashes, as a browser reads them in an address
     * ("facebook.com\ipob\posts\1").
     */
    public static function deobfuscate(string $text): string
    {
        return str_replace(['\\', "\u{2216}", "\u{29F9}"], '/', MovementChecks::readableText($text));
    }

    /**
     * deobfuscate(), with every host in the text written by its one name (hostForms(): without "www." or a mobile label,
     * under its main name: "x.com/ipobusa" as "twitter.com/ipobusa", "fb.com" and "mbasic.facebook.com" as
     * "facebook.com", "telegram.me" and "t.me/s/" as "t.me/"), so that an account's page is found under any of its names.
     */
    public static function canonicalText(string $text): string
    {
        $text = self::deobfuscate($text);
        $text = preg_replace_callback('~(?<![\p{L}\p{N}\-.@])(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+\p{L}{2,}(?![\p{L}\p{N}\-])~iu', function (array $m): string {
            return self::canonicalHost($m[0]) ?: $m[0];
        }, $text) ?? $text;

        return preg_replace('~(?<![\p{L}\p{N}\-.])t\.me/s/~iu', 't.me/', $text) ?? $text;
    }

    /**
     * Every written form (pagesOf()) of every address in a text, read as deobfuscate() reads it ("see x.com/i/status/1."
     * gives the forms of https://x.com/i/status/1): for comparing text with a set of pages kept unlinked (pageIn()).
     *
     * @return list<string>
     */
    public static function pagesNamedIn(string $text): array
    {
        $pages = [];
        foreach (self::addressesNamedIn(self::deobfuscate($text)) as $address) {
            foreach (self::addressesOf($address) as $carried) {
                array_push($pages, ...self::pagesOf($carried));
            }
        }

        return array_values(array_unique($pages));
    }

    /**
     * The addresses with a path or query written in a text ("see x.com/i/status/1." gives https://x.com/i/status/1).
     *
     * @return list<string>
     */
    private static function addressesNamedIn(string $text): array
    {
        // A host (labels and a top-level name, with an optional trailing dot and port) followed by a path or query.
        if (preg_match_all('~(?<![\p{L}\p{N}\-.])(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+\p{L}{2,}\.?(?::\d{1,5})?[/?][^\s<>"\'`]*~iu', $text, $matches) < 1) {
            return [];
        }
        $addresses = [];
        foreach (array_unique($matches[0]) as $address) {
            $addresses[] = 'https://'.preg_replace('/[.,;:!?)\]}"\'”’»*_~]+$/u', '', $address);
        }

        return $addresses;
    }

    /** addressesOf() answers already worked out in this process, by address (at most 1000). @var array<string, array{0: list<string>, 1: bool}> */
    private static array $closures = [];

    /**
     * Every address $url can lead to: itself and every address it carries, followed until nothing new turns up (eighth
     * review of PR 64, R7-1, R7-2, R7-4 and R7-5; at most MOST_ADDRESSES). The one reading of an address for both sides:
     * the pages kept unlinked (pageSetOf()) and the address checked against them (pageOfUrl(), pageIn()).
     *
     * - A redirect leads to the address in its query ("google.com/url?q=https://www.facebook.com/ipob/posts/2&sa=D",
     *   "l.facebook.com/l.php?u=https%3A%2F%2F...", nested any number of times), and so may any address in a query
     *   value, the path, the fragment or the user name, percent-decoded and read as deobfuscate() reads text.
     * - An archive or cache copy leads to the address in its path, with the query and fragment that follow it
     *   ("web.archive.org/web/2024/https://www.youtube.com/watch?v=ID", "archive.ph/https://...",
     *   "www-vanguardngr-com.cdn.ampproject.org/c/s/www.vanguardngr.com/?p=48211"; archiveTarget()): PHP reads the "?v=ID"
     *   as the outer address's query.
     * - Each address is read as a browser reads it (normalAddress()): the host percent-decoded, in lower case, with
     *   punycode read as the letters it stands for and look-alike letters folded, and a "#!/" address as its page.
     *
     * @return list<string>
     */
    public static function addressesOf(string $url): array
    {
        return self::closure($url)[0];
    }

    /** @return array{0: list<string>, 1: bool} the addresses, and whether there were more than MOST_ADDRESSES */
    private static function closure(string $url): array
    {
        if (isset(self::$closures[$url])) {
            return self::$closures[$url];
        }
        if (count(self::$closures) >= 1000) {
            self::$closures = [];
        }
        $seen = [];
        $queue = [self::normalAddress($url)];
        $more = false;
        while ($queue !== []) {
            $address = array_shift($queue);
            if (isset($seen[$address])) {
                continue;
            }
            if (count($seen) >= self::MOST_ADDRESSES) {
                $more = true;
                break;
            }
            $seen[$address] = true;
            foreach (self::carriedBy($address) as $carried) {
                $carried = self::normalAddress($carried);
                if (! isset($seen[$carried])) {
                    $queue[] = $carried;
                }
            }
        }

        return self::$closures[$url] = [array_keys($seen), $more];
    }

    /**
     * The addresses an address carries one step down (addressesOf() follows them on): the page an archive or cache copy
     * is of (archiveTarget()), and each address in its user name, path, fragment and each query value on its own, so an
     * address ends where its parameter does ("q=https://.../posts/2&sa=D").
     *
     * @return list<string>
     */
    private static function carriedBy(string $address): array
    {
        $parts = parse_url($address);
        if (! is_array($parts)) {
            return [];
        }
        $carried = [];
        if (($target = self::archiveTarget($address, $parts)) !== null) {
            $carried[] = $target;
        }
        $pieces = [($parts['user'] ?? '').' '.($parts['pass'] ?? ''), $parts['path'] ?? '', $parts['fragment'] ?? ''];
        foreach (explode('&', $parts['query'] ?? '') as $parameter) {
            $pieces[] = str_contains($parameter, '=') ? substr($parameter, (int) strpos($parameter, '=') + 1) : $parameter;
        }
        foreach ($pieces as $piece) {
            if (trim($piece) !== '') {
                array_push($carried, ...self::addressesNamedIn(self::deobfuscate(self::fullyDecoded(str_replace('+', ' ', $piece)))));
            }
        }

        return array_values(array_unique($carried));
    }

    /**
     * Whether an address is a wrapper that only leads to the addresses it carries: an archive or cache copy
     * (archiveTarget()), a host whose every address is a link wrapper (WRAPPER_HOSTS: "l.facebook.com/l.php?u=..."), or a
     * redirect endpoint (REDIRECT_ENDPOINTS: "google.com/url", "youtube.com/redirect") with a full address in its query.
     * An address that carries nothing (a short link, "bit.ly/abc") is a page of its own.
     */
    private static function isCarrier(string $address): bool
    {
        $parts = parse_url($address);
        if (! is_array($parts) || self::carriedBy($address) === []) {
            return false;
        }
        if (self::archiveTarget($address, $parts) !== null) {
            return true;
        }
        $host = RegistrableDomain::normalHost((string) ($parts['host'] ?? ''));
        foreach (self::WRAPPER_HOSTS as $wrapper) {
            if (RegistrableDomain::hostMatches($host, $wrapper)) {
                return true;
            }
        }
        $segments = array_values(array_filter(explode('/', strtolower((string) ($parts['path'] ?? ''))), fn (string $segment) => $segment !== ''));
        if ($segments === [] || count($segments) > 2 || ! in_array((string) preg_replace('/\.[a-z0-9]{1,5}$/', '', (string) end($segments)), self::REDIRECT_ENDPOINTS, true)) {
            return false;
        }
        foreach (explode('&', (string) ($parts['query'] ?? '')) as $parameter) {
            $value = self::fullyDecoded(str_contains($parameter, '=') ? substr($parameter, (int) strpos($parameter, '=') + 1) : '');
            if (preg_match('~^\s*(?:https?:)?//~i', $value) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page an archive or cache copy is of, rebuilt from the rest of its address (path, query and fragment), or null:
     * any address written in the path ("web.archive.org/web/2024id_/https://...", "archive.ph/2024.12.01/https://...",
     * "example.com/https%3A%2F%2F..."), a Wayback or archive.today copy written without the scheme
     * ("web.archive.org/web/2024/vanguardngr.com/?p=1"), and an AMP cache copy ("....cdn.ampproject.org/c/s/host/path").
     *
     * @param  array<string, int|string>  $parts  parse_url($address)
     */
    private static function archiveTarget(string $address, array $parts): ?string
    {
        $host = strtolower((string) ($parts['host'] ?? ''));
        // What follows the scheme and host: the path, query and fragment as written.
        if ($host === '' || preg_match('~^[a-z][a-z0-9+.\-]*://[^/?#]*(.*)$~is', $address, $m) !== 1) {
            return null;
        }
        $rest = $m[1];
        $pathLength = strcspn($rest, '?#');
        if (preg_match('~(?:https?|ftp)(?::|%3a)(?:/|%2f)~i', substr($rest, 0, $pathLength), $scheme, PREG_OFFSET_CAPTURE) === 1) {
            return self::fullyDecoded(substr($rest, (int) $scheme[0][1]));
        }
        $tail = null;
        if (RegistrableDomain::hostMatches($host, 'archive.org') && preg_match('~^/web/[^/]*/(.+)$~s', $rest, $w) === 1) {
            $tail = $w[1];
        } elseif (in_array(RegistrableDomain::of($host) ?? $host, self::ARCHIVE_HOSTS, true)
            && preg_match('~^/(?:(?:o/\w+|newest|oldest|timegate|\d[\d.\-]*)/)?(.+)$~s', $rest, $w) === 1) {
            $tail = $w[1];
        } elseif (str_ends_with($host, '.ampproject.org') && preg_match('~^/[cvi]/(?:s/)?(.+)$~s', $rest, $w) === 1) {
            $tail = $w[1];
        }
        // A host with a dot, then a path, query or the end ("vanguardngr.com/?p=1"), not an archive's own id ("AbCdE").
        if ($tail === null || preg_match('~^[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+\.?(?::\d+)?(?:[/?#]|$)~u', self::fullyDecoded($tail)) !== 1) {
            return null;
        }

        return 'https://'.self::fullyDecoded($tail);
    }

    /**
     * An address as a browser reads it, for addressesOf(): read as deobfuscate() reads text, with "https://" when it has
     * no scheme ("https:/host" and "https:host" mended), the host percent-decoded ("%66acebook.com"), punycode read as
     * the letters it stands for ("xn--bcher-kva.de" as "bücher.de", then folded as text is: one name for both spellings),
     * in lower case, and a hashbang address ("twitter.com/#!/ipobusa") read as the page after it ("twitter.com/ipobusa").
     */
    private static function normalAddress(string $url): string
    {
        $url = self::deobfuscate(trim($url));
        $url = (string) preg_replace('~^(https?|ftp):/*~i', '$1://', $url);
        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $url) !== 1) {
            $url = 'https://'.ltrim($url, '/');
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
            return $url;
        }
        $host = self::fullyDecoded((string) $parts['host']);
        if (str_contains(strtolower($host), 'xn--') && function_exists('idn_to_utf8')) {
            $unicode = idn_to_utf8(strtolower($host), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $host = is_string($unicode) && $unicode !== '' ? $unicode : $host;
        }
        $host = mb_strtolower(self::deobfuscate($host));
        $path = (string) ($parts['path'] ?? '');
        $query = isset($parts['query']) ? (string) $parts['query'] : null;
        $fragment = isset($parts['fragment']) ? (string) $parts['fragment'] : null;
        if ($fragment !== null && str_starts_with($fragment, '!') && in_array($path, ['', '/'], true)) {
            // "#!/ipobusa/status/1?s=20": the page after the hashbang, with its own query.
            $inner = substr($fragment, 1);
            $path = '/'.ltrim((string) preg_replace('/[?#].*$/s', '', $inner), '/');
            $innerQuery = parse_url('https://h/'.ltrim($inner, '/'), PHP_URL_QUERY);
            $query = is_string($innerQuery) ? $innerQuery : $query;
            $fragment = null;
        }
        $user = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return strtolower((string) ($parts['scheme'] ?? 'https')).'://'.$user.$host.$port.$path.($query !== null ? '?'.$query : '').($fragment !== null ? '#'.$fragment : '');
    }

    /** A text percent-decoded until nothing changes (at most MOST_ADDRESSES times): wrappers nest any number of times. */
    private static function fullyDecoded(string $text): string
    {
        for ($i = 0; $i < self::MOST_ADDRESSES && str_contains($text, '%'); $i++) {
            $decoded = rawurldecode($text);
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }

        return $text;
    }

    /**
     * The page kept unlinked a short link may be (SHORT_LINK_PLATFORMS: a shortener that only leads into one platform,
     * beside a page of that platform kept unlinked), named for staff, or null.
     *
     * @param  array<string, string>  $set
     */
    private static function shortLinkTo(string $url, array $set): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = RegistrableDomain::normalHost(rtrim(strtolower($host), '.'));
        // The host and each host it is under ("x.fb.watch", "fb.watch"), looked up directly.
        $platform = null;
        for ($name = $host; $platform === null && $name !== ''; $name = str_contains($name, '.') ? substr($name, (int) strpos($name, '.') + 1) : '') {
            $platform = self::SHORT_LINK_PLATFORMS[$name] ?? null;
        }
        if ($platform === null) {
            return null;
        }
        foreach ($set as $page => $label) {
            $pageHost = self::canonicalHost((string) preg_replace('~[/?#].*$~s', '', $page));
            if ((RegistrableDomain::of($pageHost) ?? $pageHost) === $platform) {
                return $host.' (a short link that may lead to '.$label.')';
            }
        }

        return null;
    }

    /**
     * Pages with every page they are under: the page, its path without the query, and each shorter path down to the
     * first segment ("twitter.com/ipobusa/status/1" is under "twitter.com/ipobusa"; never the website itself, which may
     * be named).
     *
     * @param  list<string>  $pages
     * @return list<string>
     */
    public static function withPrefixes(array $pages): array
    {
        $all = [];
        foreach ($pages as $page) {
            $all[] = $page;
            $path = rtrim((string) preg_replace('/[?#].*$/s', '', $page), '/');
            while (str_contains($path, '/')) {
                $all[] = $path;
                $path = substr($path, 0, (int) strrpos($path, '/'));
            }
        }

        return array_values(array_unique($all));
    }

    /**
     * The pages of addresses kept unlinked, for pageIn() and pageOfUrl(): every written form of every address each one
     * leads to (addressesOf(): a movement's statement given as a redirect or an archive copy keeps the page it leads to
     * unlinked; eighth review of PR 64, R7-2), each with the first written form of that address. A wrapper (a redirect,
     * an archive or cache copy: isCarrier()) gives only what it carries, never its own page: "google.com/url" kept
     * unlinked would unlink every other redirect of the story and the pages they lead to (final gate, G64-1).
     *
     * @param  iterable<string>  $urls
     * @return array<string, string>
     */
    public static function pageSetOf(iterable $urls): array
    {
        $set = [];
        foreach ($urls as $url) {
            foreach (self::addressesOf((string) $url) as $address) {
                if (self::isCarrier($address)) {
                    continue; // only what it carries (G64-1)
                }
                $forms = self::pagesOf($address);
                foreach ($forms as $form) {
                    $set[$form] ??= $forms[0];
                }
            }
        }

        return $set;
    }

    /**
     * The page kept unlinked (its first written form) that an address in $text is, or is under, in any written form
     * (pagesNamedIn(), withPrefixes()); also once percent-decoded. The one rule for text, a link, a linked source, a public
     * copy, a profile link and the newsroom's check.
     *
     * @param  array<string, string>  $set  pageSetOf() of the pages kept unlinked
     */
    public static function pageIn(string $text, array $set): ?string
    {
        if ($set === [] || trim($text) === '') {
            return null;
        }
        foreach (array_unique([$text, self::decoded($text)]) as $form) {
            foreach (self::addressesNamedIn(self::deobfuscate($form)) as $address) {
                if (($page = self::pageOfUrl($address, $set)) !== null) {
                    return $page;
                }
            }
        }

        return null;
    }

    /**
     * The page kept unlinked (its first written form) that the address $url is, or is under, in any written form, or
     * that an address it leads to is (addressesOf(): a redirect, an archive copy); a short link beside a page of its
     * platform kept unlinked (shortLinkTo()); an address that carries more addresses than are read; null when it is none.
     *
     * @param  array<string, string>  $set  pageSetOf() of the pages kept unlinked
     */
    public static function pageOfUrl(string $url, array $set): ?string
    {
        if ($set === [] || trim($url) === '') {
            return null;
        }
        [$chain, $more] = self::closure(trim($url));
        foreach ($chain as $address) {
            foreach (self::withPrefixes(self::pagesOf($address)) as $page) {
                if (isset($set[$page])) {
                    return $set[$page];
                }
            }
        }
        foreach ($chain as $address) {
            if (($short = self::shortLinkTo($address, $set)) !== null) {
                return $short;
            }
        }
        if ($more) {
            return (parse_url($chain[0] ?? '', PHP_URL_HOST) ?: 'an address').' (it carries more than '.self::MOST_ADDRESSES.' other addresses, too many to check)';
        }

        return null;
    }

    /** A short text as readers may see it (a title, a publisher): null when it is empty or names a term. */
    public function shown(?string $text): ?string
    {
        $text = (string) $text;

        return trim($text) === '' || $this->named($text) !== null ? null : $text;
    }

    /**
     * A text readers see in full (a correction note, a live update, a fact check's claim) as they may see it. It is part
     * of the record, so the rest of it stays: each word that names a term ("https://www.facebook.com/ipob/posts/1",
     * "biafra-voice.net.", "<https://ipob.org/x>") is replaced by WITHHELD_ADDRESS, keeping the punctuation after it.
     * When a term is still named after that (written across words, as in "biafra-voice dot net"), the whole text is
     * replaced by $withheld (WITHHELD_NOTE, or WITHHELD_UPDATE for a live update).
     */
    public function note(string $note, string $withheld = self::WITHHELD_NOTE): string
    {
        if ($this->named($note) === null) {
            return $note;
        }
        $parts = preg_split('/(\s+)/u', $note, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $withheld;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '' || $this->named($part) === null) {
                continue;
            }
            preg_match('/[.,;:!?)\]"\'”’»]*$/u', $part, $tail);
            $parts[$i] = self::WITHHELD_ADDRESS.($tail[0] ?? '');
        }
        $cut = implode('', $parts);

        return $this->named($cut) === null ? $cut : $withheld;
    }

    /**
     * Whether an address may be shown to readers as a link (a fact check's "where the claim was made"): it is not on a
     * movement's website and does not name one anywhere (path, query, inside the host: PublicCopy::namedInAddress), and
     * it is not the page of a source readers see unlinked.
     */
    public function mayLink(?string $url): bool
    {
        $url = trim((string) $url);

        return $url !== '' && $this->named($url) === null && PublicCopy::namedInAddress($url, $this->addresses) === null;
    }

    /**
     * The term a live update's text names, as written or as readers see it once the Markdown is drawn ("ipob`.`org",
     * "[ip**ob.org**](...)", "*ipob*.org" read "ipob.org"; follow-up review of PR 62, P3), or null.
     */
    public function namedInMarkdown(string $markdown): ?string
    {
        return $this->named($markdown) ?? $this->named(self::visibleText(app(ContentRenderer::class)->render($markdown)));
    }

    /**
     * A live update's Markdown as readers may see it, drawn as HTML: withheld in full (WITHHELD_UPDATE) when its text names
     * a term as written or as drawn, since cutting words out of Markdown can break its links (follow-up review of PR 62,
     * N2); otherwise drawn, with any link left to such an address shown as plain text (unlinkHtml()).
     */
    public function liveUpdateHtml(string $markdown): string
    {
        if ($this->named($markdown) !== null) {
            return '<p>'.e(self::WITHHELD_UPDATE).'</p>';
        }
        $html = $this->unlinkHtml(app(ContentRenderer::class)->render($markdown));

        return $this->named(self::visibleText($html)) === null ? $html : '<p>'.e(self::WITHHELD_UPDATE).'</p>';
    }

    /** The text of drawn HTML as readers read it: tags removed, entities decoded. */
    public static function visibleText(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Rendered HTML (a live update's Markdown) with every link whose address may not be shown (mayLink()) turned into its
     * plain text. The Markdown is cut first (note()); this catches an address written in a form only the renderer reads.
     */
    public function unlinkHtml(string $html): string
    {
        return (string) preg_replace_callback('#<a\s[^>]*?href="([^"]*)"[^>]*>(.*?)</a>#is', function (array $m): string {
            return $this->mayLink(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ? $m[0] : $m[2];
        }, $html);
    }
}
