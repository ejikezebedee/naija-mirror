<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

final class ShopOrderSent extends Mailable
{
    public function __construct(public readonly ShopOrder $order) {}

    public function build(): self
    {
        return $this->subject('Your order is on its way')->text('mail.shop-sent');
    }
}
