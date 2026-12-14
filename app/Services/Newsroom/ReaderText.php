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
     */
    public function __construct(public readonly array $addresses, public readonly array $paths) {}

    /** $paths as a set, made the first time named() needs it. @var array<string, true>|null */
    private ?array $pathSet = null;

    /** @param  iterable<ArticleSource>  $sources  one story's sources */
    public static function forSources(iterable $sources): self
    {
        // One collection for the whole list, which keeps the pages ArticleSource::isShownUnlinked works out (once per list).
        $original = $sources instanceof \Illuminate\Support\Collection ? $sources : collect(is_array($sources) ? $sources : iterator_to_array($sources, false));
        $sources = $original->all();
        $domains = ArticleSource::movementDomainsIn($sources);
        $paths = [];
        foreach ($sources as $source) {
            if (! $source->url || ! $source->isShownUnlinked($original, $domains)) {
                continue;
            }
            array_push($paths, ...self::pagesOf((string) $source->url));
        }

        return new self(ArticleSource::readerAddresses($domains), array_values(array_unique($paths)));
    }

    /**
     * Labels that make a mobile mirror of a website's pages (m.facebook.com, mobile.twitter.com, m.punchng.com,
     * en.m.wikipedia.org). Read as the website itself on every host but a blogging platform's (ArticleSource::PLATFORM_ROOTS),
     * where such a label is another person's blog (mobile.substack.com is a blog of its own).
     */
    private const MIRROR_LABELS = ['m', 'mobile', 'web', 'mbasic', 'touch', 'lite'];

    /** Other names of one website: a page on the first is the same page on the second (fb.com/ipob is facebook.com/ipob). */
    private const HOST_ALIASES = ['fb.com' => 'facebook.com', 'instagr.am' => 'instagram.com', 'telegram.me' => 't.me', 'x.com' => 'twitter.com'];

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
    private const PAGE_PARAMETERS = ['v', 'story_fbid', 'fbid', 'p', 'page_id', 'article', 'id', 't', 'topic', 'item', 'video_id'];

    /**
     * Path segments that name a kind of page, not an account: a path made only of them ("/watch", "/watch/live",
     * "/permalink.php") shows many pages, picked by the query (genericPath()).
     */
    private const GENERIC_SEGMENTS = [
        'watch', 'live', 'view', 'read', 'item', 'items', 'story', 'article', 'show', 'index', 'permalink', 'photo', 'photos',
        'video', 'videos', 'post', 'posts', 'page', 'p', 'viewtopic', 'showthread', 'node', 'default', 'home', 'media', 'reel',
        'reels', 'embed', 'v', 'profile',
    ];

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
        if ($path === '') {
            $tails = $picks === null ? [] : ['/?'.$picks, '?'.$picks];
        } elseif ($picks !== null && self::genericPath($path)) {
            $tails = [$path.'?'.$picks, $path.'/?'.$picks]; // "watch/live?v=1" and "watch/live/?v=1" are one page
        } elseif ($picks === null && self::genericWords($path)) {
            // A kind of page with nothing that picks one ("facebook.com/watch/?ref=saved") is no one's page: naming it, or
            // linking it, never names the source (third review of PR 64, F4).
            $tails = [];
        } else {
            $tails = [$path];
        }
        $hosts = self::hostForms((string) $parts['host']);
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
        if ($domain === 'twitter.com' && preg_match('#^/(?:(\w{1,30})/status(?:es)?|i/web/status)/(\d+)#', $path, $m) === 1) {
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
            $video = in_array($path, ['/watch', '/watch/live', '/video.php'], true) ? $parameter('v')
                : (preg_match('#^/[^/]+/videos/(?:[^/]+/)?(\d+)$#', $path, $m) === 1 ? $m[1] : null);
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
        if ($domain === 'tiktok.com' && preg_match('#^/(?:@[^/]+/video|v)/(\d+)(?:\.html)?$#', $path, $m) === 1) {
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
        $hosts = [$base, $normal, $raw];
        $baseDomain = RegistrableDomain::of($base);
        if ($baseDomain !== null && isset(self::HOST_ALIASES[$baseDomain])) {
            $hosts[] = substr($base, 0, -strlen($baseDomain)).self::HOST_ALIASES[$baseDomain];
        }

        return array_values(array_unique(array_filter($hosts, fn ($h) => $h !== '')));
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

    /** The first term $text names, also once percent-decoded ("facebook.com%2Fipob%2Fposts%2F1"), or null. */
    public function named(string $text): ?string
    {
        $terms = $this->terms();
        if ($terms === [] || trim($text) === '') {
            return null;
        }
        $decoded = $text;
        for ($i = 0; $i < 3 && str_contains($decoded, '%'); $i++) {
            $decoded = rawurldecode($decoded);
        }
        $forms = array_unique([$text, $decoded]);
        foreach ($forms as $form) {
            // A page ends where an address would end, and also not before "_" ("watch?v=abc" is not "watch?v=abc_2").
            $named = MovementChecks::namedAddress($form, $this->addresses)
                ?? ($this->paths !== [] ? (MovementChecks::namedAddress($form, $this->paths, '_') ?? MovementChecks::namedAddress(self::pageForm($form), $this->paths, '_')) : null);
            if ($named !== null) {
                return $named;
            }
        }
        if ($this->paths === []) {
            return null;
        }
        // Each address in the text read as the page it is, in every spelling (pagesOf(): x.com/anyone/status/ID,
        // fb.com/..., t.me/s/...), the same rule as a linked source (ArticleSource::onUnlinkedPage; third review of PR 64, B1).
        $unlinked = $this->pathSet ??= array_fill_keys($this->paths, true);
        foreach ($forms as $form) {
            foreach (self::pagesNamedIn($form) as $page) {
                if (isset($unlinked[$page])) {
                    return $page;
                }
            }
        }

        return null;
    }

    /**
     * Every written form (pagesOf()) of every address in a text ("see x.com/i/status/1." gives the forms of
     * https://x.com/i/status/1): for comparing text with a set of pages kept unlinked (named(), ProfileLinks).
     *
     * @return list<string>
     */
    public static function pagesNamedIn(string $text): array
    {
        // A host (labels and a top-level name, with an optional trailing dot and port) followed by a path or query.
        if (preg_match_all('~(?<![\p{L}\p{N}\-.])(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+\p{L}{2,}\.?(?::\d{1,5})?[/?][^\s<>"\'`]*~iu', $text, $matches) < 1) {
            return [];
        }
        $pages = [];
        foreach (array_unique($matches[0]) as $address) {
            $address = (string) preg_replace('/[.,;:!?)\]}"\'”’»*_~]+$/u', '', $address);
            array_push($pages, ...self::pagesOf('https://'.$address));
        }

        return array_values(array_unique($pages));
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
