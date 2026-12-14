<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;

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

    /** @param  iterable<ArticleSource>  $sources  one story's sources */
    public static function forSources(iterable $sources): self
    {
        $sources = is_array($sources) ? $sources : iterator_to_array($sources, false);
        $domains = ArticleSource::movementDomainsIn($sources);
        $paths = [];
        foreach ($sources as $source) {
            if (! $source->url || ! $source->isShownUnlinked($sources, $domains)) {
                continue;
            }
            array_push($paths, ...self::pagesOf((string) $source->url));
        }

        return new self(ArticleSource::readerAddresses($domains), array_values(array_unique($paths)));
    }

    /** Labels in front of a website's own name that show the same pages (www.facebook.com, m.facebook.com, web.facebook.com). */
    private const ALTERNATE_LABELS = ['www', 'm', 'mobile', 'web', 'mbasic', 'touch', 'amp', 'lite'];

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

    /** pagesOf() results already worked out in this process, by address (at most 1000). @var array<string, list<string>> */
    private static array $pages = [];

    /**
     * How the page at $url may be written in text, without the scheme or "www.". The host: as written, as compared for
     * marks (radiobiafra.blogspot.com.ng is radiobiafra.blogspot.com), without a mobile or alternate label in front
     * (m.facebook.com is facebook.com), so that "facebook.com/...", "www.facebook.com/...", "m.facebook.com/..." and
     * "web.facebook.com/..." are one page (MovementChecks::namedAddress also reads any subdomain in front of a term). The
     * registrable domain is reached only through such labels: other subdomains are other websites (two blogs on
     * livejournal.com are two websites). The path: percent-decoded, with repeated, "." and ".." segments resolved
     * (collapsePath()), in the form namedAddress() compares (NFKD, marks dropped). A page picked by its query, at the
     * website's root ("vanguardngr.com/?p=48211") or behind a script that shows many pages ("youtube.com/watch?v=X",
     * "facebook.com/permalink.php?story_fbid=1"; genericPath()), is written with the one parameter that picks it
     * (pageParameter(): "youtube.com/watch?v=x", not the playlist it is in), never the bare script, which would cut every
     * link to the website; parameters that only track a visit are left out. Nothing for the root itself, or for a script
     * with no parameter that picks a page: the website may be named.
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
        $picks = self::pageParameter((string) ($parts['query'] ?? ''));
        if ($path === '') {
            $tails = $picks === null ? [] : ['/?'.$picks, '?'.$picks];
        } elseif (self::genericPath($path)) {
            $tails = $picks === null ? [] : [$path.'?'.$picks];
        } else {
            $tails = [$path];
        }
        $pages = [];
        foreach (self::hostForms((string) $parts['host']) as $host) {
            foreach ($tails as $tail) {
                $pages[] = self::plain(strtolower($host.$tail));
            }
        }

        return array_values(array_unique($pages));
    }

    /** @return list<string> the forms of a host a page on it may be written with (pagesOf()) */
    private static function hostForms(string $host): array
    {
        $raw = (string) preg_replace('/^www\./', '', rtrim(strtolower($host), '.'));
        $base = RegistrableDomain::normalHost($raw);
        while (substr_count($base, '.') > 1 && in_array(strstr($base, '.', true), self::ALTERNATE_LABELS, true)) {
            $base = substr($base, (int) strpos($base, '.') + 1);
        }

        // The widest form first, so that staff are told "facebook.com/ipob/posts/2" whichever form they wrote.
        return array_values(array_unique(array_filter([$base, RegistrableDomain::normalHost($raw), $raw], fn ($h) => $h !== '')));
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

    /** Whether a path is a script that shows many pages, picked by its query ("/watch", "/permalink.php", "/index.php"). */
    private static function genericPath(string $path): bool
    {
        $last = strtolower((string) substr((string) strrchr('/'.$path, '/'), 1));

        return preg_match('/^(?:watch|view|read|item|items|story|article|show|index|permalink|photo|photos|video|videos|post|page|p|viewtopic|showthread|node|default|home|media|reel)(?:\.[a-z0-9]{1,5})?$/', $last) === 1
            || preg_match('/\.(?:php|asp|aspx|jsp|cgi|pl|cfm)$/', $last) === 1;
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
        foreach (array_unique([$text, $decoded]) as $form) {
            // A page ends where an address would end, and also not before "_" ("watch?v=abc" is not "watch?v=abc_2").
            $named = MovementChecks::namedAddress($form, $this->addresses)
                ?? ($this->paths !== [] ? (MovementChecks::namedAddress($form, $this->paths, '_') ?? MovementChecks::namedAddress(self::pageForm($form), $this->paths, '_')) : null);
            if ($named !== null) {
                return $named;
            }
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
