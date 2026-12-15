<?php

namespace App\Services\Newsroom;

/**
 * The registrable domain ("eTLD+1") of a host, by a simple heuristic instead of the full Public Suffix List: the last
 * two labels, or the last three when the last two are a known two-level public suffix (.com.ng, .gov.ng, .co.uk,
 * .org.za ...). Used to count independent sources (gates G1 and G3): punchng.com and www.punchng.com are one source,
 * nbs.gov.ng and cbn.gov.ng are two.
 *
 * Limitation (documented): hosts under private suffixes of the full list (for example github.io or blogspot.com) are
 * treated as one domain; such hosts are blocklisted as sources anyway.
 */
final class RegistrableDomain
{
    /** Second-level labels used as public suffixes under country codes (com.ng, gov.uk, co.za ...). */
    private const SECOND_LEVEL = ['com', 'gov', 'org', 'edu', 'net', 'ac', 'co', 'mil', 'sch', 'name', 'mobi', 'info', 'law', 'nic', 'or', 'ne', 'go', 'nom', 'ltd', 'plc', 'int', 'i', 'web', 'gob', 'gouv'];

    public static function of(string $host): ?string
    {
        $host = rtrim(strtolower(trim($host)), '.');
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return null;
        }
        $labels = explode('.', $host);
        if (count($labels) < 2 || in_array('', $labels, true)) {
            return null;
        }
        $count = count($labels);
        $tld = $labels[$count - 1];
        $second = $labels[$count - 2];
        // A two-letter country code with a known second-level label (com.ng, gov.ng, co.uk): keep three labels.
        if (strlen($tld) === 2 && in_array($second, self::SECOND_LEVEL, true)) {
            return $count >= 3 ? implode('.', array_slice($labels, -3)) : null;
        }

        return implode('.', array_slice($labels, -2));
    }

    public static function ofUrl(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? self::of($host) : null;
    }

    /**
     * A host as compared for movement websites: lower case, without a trailing dot or a leading "www.", and with
     * Blogspot's country addresses read as blogspot.com (radiobiafra.blogspot.com.ng is radiobiafra.blogspot.com).
     */
    public static function normalHost(string $host): string
    {
        // A browser reads a percent-encoded host as its letters ("%69pob.org" is ipob.org; eighth review of PR 64, R7-5).
        for ($i = 0; $i < 3 && str_contains($host, '%'); $i++) {
            $host = rawurldecode($host);
        }
        $host = (string) preg_replace('/^www\./', '', rtrim(strtolower(trim($host)), '.'));

        return (string) preg_replace('/\.blogspot\.(?:com?\.)?[a-z]{2}$/', '.blogspot.com', $host);
    }

    /** True when $host is $domain or a subdomain of it. */
    public static function hostMatches(string $host, string $domain): bool
    {
        $host = rtrim(strtolower($host), '.');
        $domain = rtrim(strtolower($domain), '.');

        return $host === $domain || str_ends_with($host, '.'.$domain);
    }
}
