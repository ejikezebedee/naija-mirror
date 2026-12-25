<?php

namespace App\Services\Shop\Suppliers;

use App\Models\SupplierOrder;
use LogicException;

/** An automatic connection that nobody has built or allowed yet. It is shown with what it needs, and cannot be chosen. */
final class NotConnected implements SupplierChannel
{
    public function __construct(private readonly string $key, private readonly string $label, private readonly string $needs) {}

    public function key(): string
    {
        return $this->key;
    }

    public function label(): string
    {
        return $this->label;
    }

    public function needs(): string
    {
        return $this->needs;
    }

    public function send(SupplierOrder $order): void
    {
        throw new LogicException('This way of sending is not connected. Nothing was sent.');
    }
}
