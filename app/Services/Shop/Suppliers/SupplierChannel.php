<?php

namespace App\Services\Shop\Suppliers;

use App\Models\SupplierOrder;

/** A way for an approved order to reach a supplier. */
interface SupplierChannel
{
    public function key(): string;

    public function label(): string;

    /** What is missing before it can be used, in the owner's words; null when it works now. */
    public function needs(): ?string;

    /** Called once, when a permitted person presses the button for an approved order. */
    public function send(SupplierOrder $order): void;
}
