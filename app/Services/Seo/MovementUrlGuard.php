<?php

namespace App\Services\Seo;

use App\Models\ArticleSource;
use App\Services\Newsroom\DeskSections;
use App\Services\Newsroom\PublicCopy;
use App\Services\Newsroom\RegistrableDomain;

/**
 * MV-10 for structured data (SEO programme, Phase 3): a web address put into JSON-LD (sameAs, a claim's appearance, a
 * profile link) must never be a movement's website, and must never carry one in its path or query. "A movement's
 * website" is decided by the same rules readers' pages use: the known list (config/autonomist_movements.php,
 * DeskSections::isMovementHost) and every website a story's source marks as a movement's (by the newsroom or a staff
 * "Yes"; ArticleSource::movementDomainsIn, ArticleSource::readerAddresses), with every part of it.
 *
 * Anything that is not a plain http(s) address is refused too. The list of marked websites is read once per instance,
 * and only when there is an address to check.
 */
final class MovementUrlGuard
{
    /** @var list<string>|null */
    private ?array $domains = null;

    public function allows(?string $url): bool
    {
        if (! is_string($url) || $url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
            return false;
        }
        if (DeskSections::isMovementHost($host)) {
            return false;
        }
        $domains = $this->domains();
        $normal = RegistrableDomain::normalHost($host);
        foreach ($domains as $domain) {
            if (RegistrableDomain::hostMatches($host, $domain) || RegistrableDomain::hostMatches($normal, $domain)) {
                return false;
            }
        }

        return PublicCopy::namedInAddress($url, $domains) === null;
    }

    /**
     * @param  iterable<mixed>  $urls
     * @return list<string> the addresses that may appear, in order, without duplicates
     */
    public function filter(iterable $urls): array
    {
        $kept = [];
        foreach ($urls as $url) {
            if (is_string($url) && ! in_array(trim($url), $kept, true) && $this->allows(trim($url))) {
                $kept[] = trim($url);
            }
        }

        return $kept;
    }

    /** @return list<string> */
    private function domains(): array
    {
        return $this->domains ??= ArticleSource::readerAddresses(
            ArticleSource::movementDomainsIn(ArticleSource::query()->where('on_movement_site', true)->get())
        );
    }
}
