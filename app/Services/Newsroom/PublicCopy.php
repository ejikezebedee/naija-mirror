<?php

namespace App\Services\Newsroom;

use App\Services\Newsroom\Fetch\SafeFetcher;

/**
 * The public copy of a source readers see unlinked (owner, 2026-12-13: "add a dependable public primary link when one
 * is available and approved for linking"): another page carrying the same statement or record, such as an official
 * body's, a court's or a UN page, or an independent outlet's report quoting it. It is shown as a link beside the
 * unlinked source, so it must pass every rule a linked source passes (EditorialGates::urlProblem: https, a public host,
 * not on the blocklist, not an archive or proxy copy) and, because the link must never lead to a movement (MV-10):
 * its website name is plain ASCII (a full-width or look-alike name such as "ｉｐｏｂ.org", or an "xn--" name, could be
 * turned into a movement's address by the browser); it is not a website run by a movement (the known list and the
 * story's own movement websites) and does not name one anywhere in the address ("?ref=ipob.org"); it is not a link
 * shortener or redirector, whose destination nobody checked; and it is on another website than the unlinked source.
 */
final class PublicCopy
{
    /** Link shorteners and redirectors (and their subdomains): the page a reader lands on is not the address given. */
    public const REDIRECTORS = [
        'bit.ly', 'bitly.com', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'is.gd', 'rb.gy', 'buff.ly', 'lnkd.in', 'shorturl.at',
        'cutt.ly', 'rebrand.ly', 't.ly', 'tiny.cc', 'v.gd', 'bl.ink', 'short.io', 'shorte.st', 'adf.ly', 'trib.al', 'dlvr.it',
        'fb.me', 'fb.watch', 'fb.gg', 'l.facebook.com', 'lm.facebook.com', 'l.instagram.com', 'youtu.be', 'wp.me', 'amzn.to', 'href.li', 'linktr.ee', 'shorturl.com',
    ];

    /**
     * Why an address may not be shown as a public copy, or null when it may.
     *
     * @param  string|null  $sourceUrl  the address of the unlinked source it is a copy of
     * @param  list<string>  $movementDomains  more registrable domains run by a movement, besides the known list
     *                                         (DeskSections::movementDomainsOf for a package, ArticleSource::movementDomainsIn for a story)
     */
    public static function problem(string $url, ?string $sourceUrl, array $movementDomains = []): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || $parts['host'] === '') {
            return 'not a valid address';
        }
        $host = rtrim(strtolower($parts['host']), '.');
        if (preg_match(SafeFetcher::HOST_NAME, $host) !== 1 || preg_match('/(?:^|\.)xn--/', $host) === 1) {
            return 'the website name must be written in plain letters (a-z, 0-9 and hyphens); international or look-alike names are not linked';
        }
        $domains = array_values(array_unique(array_filter([
            ...array_map(fn ($d) => strtolower(trim((string) $d)), (array) config('autonomist_movements.movement_domains', [])),
            ...array_map(fn ($d) => strtolower(trim((string) $d)), $movementDomains),
        ])));
        $normal = RegistrableDomain::normalHost($host);
        foreach ($domains as $domain) {
            if (RegistrableDomain::hostMatches($host, $domain) || RegistrableDomain::hostMatches($normal, $domain)) {
                return 'the website '.$domain.' is run by a separatist or autonomist movement and is never linked';
            }
        }
        if (($named = self::namedInAddress($url, $domains)) !== null) {
            return 'the address names the website '.$named.', which is run by a separatist or autonomist movement';
        }
        foreach (self::REDIRECTORS as $redirector) {
            if (RegistrableDomain::hostMatches($host, $redirector)) {
                return 'the website '.$redirector.' is a link shortener or redirector; give the address of the page itself';
            }
        }
        $problem = EditorialGates::urlProblem($url);
        if ($problem !== null) {
            return $problem;
        }
        $domain = RegistrableDomain::ofUrl($url);
        if ($sourceUrl !== null && $sourceUrl !== '' && $domain !== null && RegistrableDomain::ofUrl($sourceUrl) === $domain) {
            return 'it is on the same website as the source it copies ('.$domain.'), which is not linked; give a page on another website';
        }

        return null;
    }

    /**
     * The movement website ($domains) an address names other than as its own website: anywhere in the host
     * ("ipob.org.example-mirror.com", "ipob.org.com", "ipob.org.com.ng"), except a host whose registrable domain is that
     * address plus one public suffix label ("www.cabinda.org.ao" is Angola's cabinda.org.ao, not cabinda.org; review of
     * 7639314), or anywhere after the host (path, query, fragment), also when percent-encoded. An address on the website
     * itself (news.ipob.org for ipob.org) is not counted here: callers check that first. The user name and password of an
     * address are checked as its path is, and an address PHP cannot read is checked as plain text. Used for public copies (problem())
     * and for a source's own address (round 8 of PR 62: https://punchng.com/live?via=ipob.org is never a link).
     *
     * @param  list<string>  $domains
     */
    public static function namedInAddress(string $url, array $domains): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            // An address PHP cannot read (a port above 65535, say) is read as plain text, so it never passes unchecked.
            $text = $url;
            for ($i = 0; $i < 3 && str_contains($text, '%'); $i++) {
                $text = rawurldecode($text);
            }

            return MovementChecks::namedAddress(str_replace(['/', '?', '&', '=', '#', '@', ':'], ' ', $text), $domains);
        }
        $host = isset($parts['host']) ? rtrim(strtolower((string) $parts['host']), '.') : '';
        if ($host !== '') {
            $registrable = RegistrableDomain::of($host);
            $normal = RegistrableDomain::normalHost($host);
            foreach ($domains as $domain) {
                $domain = strtolower(trim((string) $domain));
                if ($domain === '' || RegistrableDomain::hostMatches($host, $domain) || RegistrableDomain::hostMatches($normal, $domain)) {
                    continue;
                }
                if (MovementChecks::namedAddress($host, [$domain]) !== null && ! self::isCountryTwin($registrable, $domain)) {
                    return $domain;
                }
            }
        }
        // The user name and password before "@" (https://ipob.org@punchng.com/) are part of the link too.
        $carried = ($parts['user'] ?? '').' '.($parts['pass'] ?? '').' '.($parts['path'] ?? '').' '.($parts['query'] ?? '').' '.($parts['fragment'] ?? '');
        for ($i = 0; $i < 3 && str_contains($carried, '%'); $i++) {
            $carried = rawurldecode($carried);
        }

        return MovementChecks::namedAddress(str_replace(['/', '?', '&', '=', '#'], ' ', $carried), $domains);
    }

    /** Whether $registrable is $domain plus one more label ("cabinda.org.ao" for "cabinda.org"): another website. */
    private static function isCountryTwin(?string $registrable, string $domain): bool
    {
        if ($registrable === null || ! str_starts_with($registrable, $domain.'.')) {
            return false;
        }

        return preg_match('/^[a-z]{2}$/', substr($registrable, strlen($domain) + 1)) === 1;
    }
}
