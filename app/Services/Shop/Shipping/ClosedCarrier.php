<?php

namespace App\Services\Shop\Shipping;

use DomainException;

/** A carrier the site is not connected to. It is shown to the owner with what is missing, never to buyers, and books nothing. */
final readonly class ClosedCarrier implements Carrier
{
    public function __construct(private string $key, private string $name) {}

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function needs(): string
    {
        return 'Not connected. It needs your business contract with '.$this->name.', the access details of its connection for programs, and your yes. Until then send with it by hand: type its name and tracking number.';
    }

    public function book(array $typed): array
    {
        throw new DomainException($this->name.' is not connected.');
    }
}
