<?php

namespace App\Services\Newsroom;

/**
 * The public copy of a source readers see unlinked (owner, 2026-12-13: "add a dependable public primary link when one
 * is available and approved for linking"): another page carrying the same statement or record, such as an official
 * body's, a court's or a UN page, or an independent outlet's report quoting it. It is shown as a link beside the
 * unlinked source, so it must pass every rule a linked source passes (EditorialGates::urlProblem: https, a public host,
 * not on the blocklist, not an archive or proxy copy and never a website run by a separatist or autonomist movement,
 * MV-10), must not be on a movement website named by the story's own sources, and must be on another website than the
 * unlinked source itself (that website is the one we do not link).
 */
final class PublicCopy
{
    /**
     * Why an address may not be shown as a public copy, or null when it may.
     *
     * @param  string|null  $sourceUrl  the address of the unlinked source it is a copy of
     * @param  list<string>  $movementDomains  more registrable domains run by a movement, besides the known list (DeskSections::movementDomainsOf)
     */
    public static function problem(string $url, ?string $sourceUrl, array $movementDomains = []): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host)) {
            $known = array_map(fn ($d) => strtolower((string) $d), (array) config('autonomist_movements.movement_domains', []));
            foreach (array_unique([...$known, ...$movementDomains]) as $domain) {
                if (RegistrableDomain::hostMatches(strtolower($host), $domain)) {
                    return 'the website '.$domain.' is run by a separatist or autonomist movement and is never linked';
                }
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
