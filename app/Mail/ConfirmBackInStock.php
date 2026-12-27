<?php

namespace App\Mail;

use App\Models\ShopRestockWish;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;

/** The link that proves the address: without it nothing else is sent. */
final class ConfirmBackInStock extends Mailable
{
    use SpeaksTheirLanguage;

    public function __construct(public readonly ShopRestockWish $wish, public readonly string $token) {}

    public function headers(): Headers
    {
        return BackInStockNews::stopHeaders($this->wish);
    }

    public function build(): self
    {
        return $this->say($this->wish->language, 'Please confirm: tell me when it is back', 'mail.confirm-back-in-stock', ['confirm' => route('shop.back.confirm', $this->token), 'stop' => $this->wish->stopUrl()]);
    }
}
