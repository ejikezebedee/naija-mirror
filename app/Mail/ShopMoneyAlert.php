<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

/** Tells the owner that a payment or a refund needs a look. Nothing about the buyer is in it. */
final class ShopMoneyAlert extends Mailable
{
    public function __construct(public readonly ShopOrder $order, public readonly string $what) {}

    public function build(): self
    {
        return $this->subject('Shop: a payment needs a look, order '.$this->order->number())->text('mail.shop-money');
    }
}
