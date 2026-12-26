<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

final class ShopReceipt extends Mailable
{
    public function __construct(public readonly ShopOrder $order) {}

    public function build(): self
    {
        $return = $this->order->replaces();

        return $return === null ? $this->subject('Your order from '.config('app.name'))->text('mail.shop-receipt')
            : $this->subject('New pieces for your return '.$return->number)->text('mail.shop-replacement', ['return' => $return]);
    }
}
