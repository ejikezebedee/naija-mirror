<?php

namespace App\Services\Payments;

/**
 * The prepared payment providers and which one is active. Today none is: invoices are paid by bank transfer and
 * marked paid by finance staff with the bank reference.
 */
final class Payments
{
    /** @return list<PaymentProvider> */
    public static function all(): array
    {
        return array_values(array_map(fn (string $class) => app($class), (array) config('advertising.payments.providers', [])));
    }

    /** The provider that takes payments online, or null. Null unless the owner chose one AND it is switched on. */
    public static function active(): ?PaymentProvider
    {
        $key = config('advertising.payments.provider');
        foreach (self::all() as $provider) {
            if ($provider->key() === $key && $provider->isActive()) {
                return $provider;
            }
        }

        return null;
    }
}
