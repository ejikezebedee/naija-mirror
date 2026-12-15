<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\InactiveProvider;

/** Stripe: prepared interface only. Not switched on; no account opened; no key stored. */
final class StripeProvider extends InactiveProvider
{
    public function key(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return 'Stripe';
    }

    /** To be confirmed with Stripe for a Nigerian publisher if the owner chooses it (not checked here). */
    public function currencies(): array
    {
        return [];
    }
}
