<?php

namespace App\Services\Payments;

use App\Models\AdInvoice;

/**
 * What an online payment provider for advertising invoices must offer, so one can be added later without changing
 * the invoices. Prepared only: no provider is active (config/advertising.php), and every implementation refuses to
 * do anything until the owner has chosen one, opened its account and authorised switching it on.
 *
 * Rules any future implementation must keep: the amount always comes from the stored invoice (never from the
 * browser); a payment counts only after the provider's signed notification is verified on the server; the invoice
 * is marked paid with the provider's reference, through the same record as a bank transfer; card details never
 * touch this site.
 */
interface PaymentProvider
{
    /** Short machine name, e.g. "paystack". */
    public function key(): string;

    /** Name shown to staff. */
    public function label(): string;

    /** Currencies the integration would accept for invoices (ISO 4217). */
    public function currencies(): array;

    /** True only when the owner has switched this provider on and its keys are present on the server. */
    public function isActive(): bool;

    /**
     * Start paying an issued invoice: the provider's hosted payment page the advertiser is sent to.
     *
     * @throws ProviderNotActive while the provider is not switched on (always, today)
     */
    public function checkoutUrl(AdInvoice $invoice): string;

    /**
     * Check a payment notification from the provider (signature, amount, currency, invoice) and return the
     * provider's payment reference when it is genuine and complete.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws ProviderNotActive while the provider is not switched on (always, today)
     */
    public function verifyNotification(array $payload, string $signature): ?string;
}
