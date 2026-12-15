<?php

namespace App\Services\Payments\Providers;

use App\Services\Payments\InactiveProvider;

/** Flutterwave: prepared interface only. Not switched on; no account opened; no key stored. */
final class FlutterwaveProvider extends InactiveProvider
{
    public function key(): string
    {
        return 'flutterwave';
    }

    public function label(): string
    {
        return 'Flutterwave';
    }

    public function currencies(): array
    {
        return ['NGN'];
    }
}
