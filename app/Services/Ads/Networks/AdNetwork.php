<?php

namespace App\Services\Ads\Networks;

/**
 * A third-party ad network that could fill places no direct campaign has sold. Prepared only: none is active.
 *
 * Rules any future implementation must keep: nothing from the network loads before the reader has said yes to
 * advertising in a certified consent tool (the current cookie banner covers analytics only); no network code on
 * pages for signed-in staff or on the advertiser portal; the script origins are added to the Content-Security-Policy
 * only when switched on; ads stay labelled "Advertisement"; a reader's "no" means house or direct adverts only.
 */
interface AdNetwork
{
    public function key(): string;

    public function label(): string;

    /** Always true: a network's code may run only after the reader consents to advertising. */
    public function requiresConsent(): bool;

    /** True only when the owner has switched it on (never, today). */
    public function isActive(): bool;

    /** Origins the CSP would need (script-src, frame-src) if it were switched on. @return list<string> */
    public function origins(): array;
}
