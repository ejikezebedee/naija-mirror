<?php

namespace App\Mail;

use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

final class ShopReceipt extends Mailable
{
    use SpeaksTheirLanguage;

    public function __construct(public readonly ShopOrder $order) {}

    public function build(): self
    {
        $return = $this->order->replaces();

        return $return === null ? $this->say($this->order->language, 'Your order from '.config('app.name'), 'mail.shop-receipt')
            : $this->say($this->order->language, 'New pieces for your return '.$return->number, 'mail.shop-replacement', ['return' => $return]);
    }
}
