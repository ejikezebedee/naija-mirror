<?php

namespace App\Services\Shop\Suppliers;

/** Every way to reach a supplier. A real connection replaces its NotConnected line, and still sends only what a person approved. */
final class Channels
{
    /** @return array<string, SupplierChannel> */
    public static function all(): array
    {
        $all = [
            new ByHand,
            new NotConnected('print_company', 'Automatic: a company that prints on demand', 'You need an account with such a company and its access key. Then its connection must be built and tried, and you say yes to real orders.'),
            new NotConnected('dropship', 'Automatic: a wholesaler that sends to your buyers', 'You need a contract with the wholesaler and access to its ordering system. Then its connection must be built and tried, and you say yes to real orders.'),
            new NotConnected('email', 'Automatic: an email to the supplier', 'You need to say yes to emails to this supplier, and what they say. Until then download the order and send it yourself.'),
        ];

        return array_combine(array_map(fn (SupplierChannel $c) => $c->key(), $all), $all);
    }

    /** An unknown one, after going back to an older release, means by hand. */
    public static function of(?string $key): SupplierChannel
    {
        return self::all()[$key] ?? new ByHand;
    }

    /** @return list<string> */
    public static function usable(): array
    {
        return array_keys(array_filter(self::all(), fn (SupplierChannel $c) => $c->needs() === null));
    }
}
