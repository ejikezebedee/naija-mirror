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
        'fb.me', 'l.facebook.com', 'lm.facebook.com', 'youtu.be', 'wp.me', 'amzn.to', 'href.li', 'linktr.ee', 'shorturl.com',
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
        foreach ($domains as $domain) {
            if (RegistrableDomain::hostMatches($host, $domain)) {
                return 'the website '.$domain.' is run by a separatist or autonomist movement and is never linked';
            }
        }
        // A movement's address in the subdomain part of the host ("ipob.org.example-mirror.com", read as ipob.org) or
        // anywhere after the host (path, query, fragment), also when percent-encoded. The registrable domain itself was
        // checked above by domain, so "www.cabinda.org.ao" is not read as naming "cabinda.org".
        $registrable = RegistrableDomain::of($host);
        $subdomains = $registrable !== null && str_ends_with($host, '.'.$registrable) ? substr($host, 0, -strlen('.'.$registrable)) : '';
        $carried = $subdomains.' '.($parts['path'] ?? '').' '.($parts['query'] ?? '').' '.($parts['fragment'] ?? '');
        for ($i = 0; $i < 3 && str_contains($carried, '%'); $i++) {
            $carried = rawurldecode($carried);
        }
        if (($named = MovementChecks::namedAddress(str_replace(['/', '?', '&', '=', '#'], ' ', $carried), $domains)) !== null) {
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
}
