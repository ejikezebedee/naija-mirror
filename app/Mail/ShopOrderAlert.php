<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

/** Tells the owner to look: the buyer's name and address stay in the newsroom and are never copied into this email. */
final class ShopOrderAlert extends Mailable
{
    public function __construct(public readonly ShopOrder $order) {}

    public function build(): self
    {
        return $this->subject('New order in the shop: '.$this->order->total())->text('mail.shop-alert');
    }
}
