<?php

namespace App\Services\Shop\Shipping;

/** Every carrier the shop knows. Only "by hand" works; the others wait for the owner's contracts. */
final class Carriers
{
    public static function get(string $key): Carrier
    {
        return $key === ByHand::KEY ? new ByHand : (collect(self::closed())->first(fn (Carrier $c) => $c->key() === $key) ?? throw new \DomainException('This carrier is not known.'));
    }

    /** @return list<Carrier> */
    public static function closed(): array
    {
        return array_map(fn (string $key, string $name) => new ClosedCarrier($key, $name), array_keys($names = ['dhl' => 'DHL', 'deutsche_post' => 'Deutsche Post', 'dpd' => 'DPD', 'ups' => 'UPS', 'fedex' => 'FedEx', 'gls' => 'GLS', 'hermes' => 'Hermes']), $names);
    }
}
