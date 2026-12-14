<?php

namespace App\Services\Newsroom;

use App\Models\ArticleSource;

/**
 * What text readers see about a story may never contain (MV-10: a movement's website is never linked or named, nor the
 * address of a source we do not link), with one check for every reader-visible string: source titles, publishers,
 * "carried by" names, correction notes and the newsroom's list of uncovered stories (round 8 of PR 62).
 *
 * Two kinds of term:
 * - addresses: the known movement list (config autonomist_movements.movement_domains) and the story's movement websites
 *   (ArticleSource::movementDomainsIn), each with its subdomains (ArticleSource::readerAddresses);
 * - paths: the host and path of each source readers see unlinked ("facebook.com/ipob/posts/1"), with or without the
 *   scheme, "www.", a port or a trailing dot, and with "//" or "/./" read as "/" (pagesOf()). A shared host or an independent outlet may be named (vanguardngr.com, facebook.com), but never
 *   the page we keep unlinked.
 *
 * Each is checked when text is saved (the staff and newsroom correction forms, the source form), and again whenever it is
 * shown, because a website can be marked as a movement's, or added to the known list, after the text was saved, and a
 * correction is permanent.
 */
final class ReaderText
{
    /** What readers see in place of a correction note that names a term in a way the page cannot cut out cleanly. */
    public const WITHHELD_NOTE = 'Part of this note is not shown: it named the address of a website or page we do not link.';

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

    /**
     * How the page at $url may be written in text, without the scheme or "www.": its host (also as compared for marks,
     * so radiobiafra.blogspot.com.ng is also radiobiafra.blogspot.com) and its path, with repeated or "." segments
     * collapsed and in the form namedAddress() compares (NFKD, marks dropped); for a page at the website's root, its query
     * ("vanguardngr.com/?p=48211"). Nothing for the root itself: the website may be named.
     *
     * @return list<string>
     */
    private static function pagesOf(string $url): array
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
        $tails = $path !== '' ? [$path] : ($query !== '' ? ['/?'.$query, '?'.$query] : []);
        $raw = (string) preg_replace('/^www\./', '', rtrim(strtolower((string) $parts['host']), '.'));
        $pages = [];
        foreach (array_unique([$raw, RegistrableDomain::normalHost($raw)]) as $host) {
            foreach ($tails as $tail) {
                $pages[] = self::plain(strtolower($host.$tail));
            }
        }

        return $pages;
    }

    /** "//" and "/./" read as "/", as a browser reads them. */
    private static function collapsePath(string $path): string
    {
        $path = (string) preg_replace('#/{2,}#', '/', $path);

        return (string) preg_replace('#/(?:\./)+#', '/', $path);
    }

    /** A term in the form namedAddress() reads text in: NFKD, with combining marks dropped. */
    private static function plain(string $term): string
    {
        $decomposed = \Normalizer::normalize($term, \Normalizer::FORM_KD);

        return (string) preg_replace('/\p{Mn}/u', '', is_string($decomposed) ? $decomposed : $term);
    }

    /**
     * Text as compared with the page terms: a host's trailing dot or port before the path dropped
     * ("facebook.com.:443/ipob" is "facebook.com/ipob") and the path collapsed (collapsePath()).
     */
    private static function pageForm(string $text): string
    {
        $text = (string) preg_replace('#(?<=[\p{L}\p{N}])\.?(?::\d{1,5})?(?=/)#u', '', $text);

        return self::collapsePath($text);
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
            $named = MovementChecks::namedAddress($form, $terms)
                ?? ($this->paths !== [] ? MovementChecks::namedAddress(self::pageForm($form), $this->paths) : null);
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
     * A correction note as readers may see it. A correction is part of the record, so the rest of it stays: each word
     * that names a term ("https://www.facebook.com/ipob/posts/1", "biafra-voice.net.") is replaced by WITHHELD_ADDRESS,
     * keeping the punctuation after it. When a term is still named after that (written across words, as in
     * "biafra-voice dot net"), the note is replaced by WITHHELD_NOTE.
     */
    public function note(string $note): string
    {
        if ($this->named($note) === null) {
            return $note;
        }
        $parts = preg_split('/(\s+)/u', $note, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return self::WITHHELD_NOTE;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '' || $this->named($part) === null) {
                continue;
            }
            preg_match('/[.,;:!?)\]"\'”’»]*$/u', $part, $tail);
            $parts[$i] = self::WITHHELD_ADDRESS.($tail[0] ?? '');
        }
        $cut = implode('', $parts);

        return $this->named($cut) === null ? $cut : self::WITHHELD_NOTE;
    }
}
