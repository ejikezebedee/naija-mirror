<?php

namespace App\Services\Newsroom;

/**
 * Known independent news outlets (review of 23ca2da): a staff mark "on a movement's own website" is refused on their
 * websites, so a slip of the box never tells readers that the BBC or a registered local paper is run by a movement.
 * Two sources: a short list of major international and Nigerian outlets, and every confirmed outlet of the newsroom's
 * outlet registry (newsroom-plugin/skills/source-intelligence/references/outlet-registry.json, shipped with the site).
 */
final class IndependentOutlets
{
    /** Major outlets, by registrable domain. */
    public const MAJOR = [
        'bbc.com', 'bbc.co.uk', 'reuters.com', 'apnews.com', 'afp.com', 'aljazeera.com', 'cnn.com', 'nytimes.com', 'theguardian.com',
        'washingtonpost.com', 'bloomberg.com', 'ft.com', 'economist.com', 'france24.com', 'rfi.fr', 'dw.com', 'voanews.com',
        'premiumtimesng.com', 'punchng.com', 'vanguardngr.com', 'thecable.ng', 'channelstv.com', 'guardian.ng', 'dailytrust.com',
        'thisdaylive.com', 'businessday.ng', 'leadership.ng', 'tribuneonlineng.com', 'sunnewsonline.com', 'arise.tv',
    ];

    /** @var array<string, true>|null registrable domains as keys */
    private static ?array $registry = null;

    /** The registrable domain of $url when it is a known independent outlet's website, or null. */
    public static function of(string $url): ?string
    {
        $domain = RegistrableDomain::ofUrl($url);
        if ($domain === null) {
            return null;
        }
        $domain = strtolower($domain);

        return in_array($domain, self::MAJOR, true) || isset(self::registry()[$domain]) ? $domain : null;
    }

    /** @return array<string, true> */
    private static function registry(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }
        $domains = [];
        $path = base_path('newsroom-plugin/skills/source-intelligence/references/outlet-registry.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        foreach ((array) (is_array($data) ? ($data['places'] ?? []) : []) as $place) {
            foreach ((array) (is_array($place) ? ($place['outlets'] ?? []) : []) as $outlet) {
                if (is_array($outlet) && ($outlet['status'] ?? null) === 'confirmed' && is_string($outlet['url'] ?? null)
                    && ($domain = RegistrableDomain::ofUrl($outlet['url'])) !== null) {
                    $domains[strtolower($domain)] = true;
                }
            }
        }

        return self::$registry = $domains;
    }
}
