<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

final class ShopReceipt extends Mailable
{
    public function __construct(public readonly ShopOrder $order) {}

    public function build(): self
    {
        return $this->subject('Your order from '.config('app.name'))->text('mail.shop-receipt');
    }
}
