<?php

namespace App\Mail;

use App\Models\Product;
use Illuminate\Mail\Mailable;

final class LowStockAlert extends Mailable
{
    /** @param  list<array{product: Product, option: string, left: int}>  $lines */
    public function __construct(public readonly array $lines) {}

    public function build(): self
    {
        return $this->subject('Running low in the shop')->text('mail.shop-low');
    }
}
