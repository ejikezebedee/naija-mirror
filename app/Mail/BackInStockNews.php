<?php

namespace App\Mail;

use App\Models\Setting;
use App\Models\ShopRestockWish;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;

/** The one email that a size can be bought again. It promises no piece. No pictures, nothing that counts who opens it. */
final class BackInStockNews extends Mailable
{
    use SpeaksTheirLanguage;

    public function __construct(public readonly ShopRestockWish $wish) {}

    public static function stopHeaders(ShopRestockWish $wish): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$wish->stopUrl().'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
    }

    public function headers(): Headers
    {
        return self::stopHeaders($this->wish);
    }

    public function build(): self
    {
        return $this->say($this->wish->language, 'It is back in our shop', 'mail.back-in-stock', ['stop' => $this->wish->stopUrl(), 'address' => Setting::get('publisher.address')]);
    }
}
