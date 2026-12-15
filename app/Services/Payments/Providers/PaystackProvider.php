<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\InactiveProvider;

/** Paystack: prepared interface only. Not switched on; no account opened; no key stored. */
final class PaystackProvider extends InactiveProvider
{
    public function key(): string
    {
        return 'paystack';
    }

    public function label(): string
    {
        return 'Paystack';
    }

    public function currencies(): array
    {
        return ['NGN'];
    }
}
