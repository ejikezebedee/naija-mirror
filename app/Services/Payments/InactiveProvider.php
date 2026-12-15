<?php

namespace App\Services\Payments;

use App\Models\AdInvoice;

/**
 * Shared base of the prepared providers: switched off, no network calls, no keys. A real integration replaces these
 * methods once the owner authorises it (and adds tests against the provider's test mode first).
 */
abstract class InactiveProvider implements PaymentProvider
{
    public function isActive(): bool
    {
        return false;
    }

    public function checkoutUrl(AdInvoice $invoice): string
    {
        throw ProviderNotActive::named($this->label());
    }

    public function verifyNotification(array $payload, string $signature): ?string
    {
        throw ProviderNotActive::named($this->label());
    }
}
