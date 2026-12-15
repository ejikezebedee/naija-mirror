<?php

namespace App\Services\Ads\Networks;

/** Google Ad Manager: prepared interface only. Not switched on; no account opened; no publisher ID stored. */
final class GoogleAdManagerNetwork implements AdNetwork
{
    public function key(): string
    {
        return 'google_ad_manager';
    }

    public function label(): string
    {
        return 'Google Ad Manager';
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
        return ['https://securepubads.g.doubleclick.net'];
    }
}
