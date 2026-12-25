<?php

namespace App\Services\Shop\Suppliers;

use App\Models\SupplierOrder;

/** The owner downloads the order and gives it to the supplier in person, by email or by phone. */
final class ByHand implements SupplierChannel
{
    public function key(): string
    {
        return 'hand';
    }

    public function label(): string
    {
        return 'By hand: I send the order myself';
    }

    public function needs(): ?string
    {
        return null;
    }

    /** Nothing leaves the site: the person who presses the button has sent it. */
    public function send(SupplierOrder $order): void {}
}
