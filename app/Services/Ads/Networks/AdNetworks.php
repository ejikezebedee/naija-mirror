<?php

namespace App\Services\Ads\Networks;

/** The prepared ad networks. None is active, so no third-party advertising code is ever put on a page. */
final class AdNetworks
{
    /** @return list<AdNetwork> */
    public static function all(): array
    {
        return array_values(array_map(fn (string $class) => app($class), (array) config('advertising.networks.available', [])));
    }

    /**
     * Networks allowed to load for this reader: only active ones, and only when the reader has consented to
     * advertising. The site has no advertising consent today, so this is always empty.
     *
     * @return list<AdNetwork>
     */
    public static function forReader(bool $advertisingConsent): array
    {
        if (! $advertisingConsent) {
            return [];
        }

        return array_values(array_filter(self::all(), fn (AdNetwork $n) => $n->isActive()
            && in_array($n->key(), (array) config('advertising.networks.enabled', []), true)));
    }
}
