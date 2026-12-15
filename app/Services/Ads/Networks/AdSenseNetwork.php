<?php

namespace App\Services\Ads\Networks;

/** Google AdSense: prepared interface only. Not switched on; no account opened; no publisher ID stored. */
final class AdSenseNetwork implements AdNetwork
{
    public function key(): string
    {
        return 'adsense';
    }

    public function label(): string
    {
        return 'Google AdSense';
    }

    public function requiresConsent(): bool
    {
        return true;
    }

    public function isActive(): bool
    {
        return false;
    }

    /** Indicative; check the network's current documentation before any CSP change. */
    public function origins(): array
    {
        return ['https://pagead2.googlesyndication.com'];
    }
}
