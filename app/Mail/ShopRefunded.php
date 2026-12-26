<?php

namespace App\Mail;

use App\Models\ShopRefund;
use App\Models\ShopReturn;
use Illuminate\Mail\Mailable;

/** Tells the buyer that money went back. Our own reason for it is not in it. */
final class ShopRefunded extends Mailable
{
    public function __construct(public readonly ShopRefund $refund) {}

    public function build(): self
    {
        return $this->subject('We gave you '.$this->refund->amount().' back')->text('mail.shop-refunded', ['order' => $this->refund->order, 'words' => ShopReturn::ofRefund($this->refund)?->answer]);
    }
}
