<?php

namespace App\Mail;

use App\Models\BasketReminder;
use App\Models\Setting;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;

/** One plain email about what is still in the cart, for customers who asked for it. No pictures, nothing that counts who opens it. */
final class BasketLeft extends Mailable
{
    /** @param  list<string>  $names */
    public function __construct(public readonly BasketReminder $reminder, public readonly array $names) {}

    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->reminder->stopUrl().'>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click', 'Precedence' => 'bulk']);
    }

    public function build(): self
    {
        return $this->subject('Still in your cart')->text('mail.basket-left', ['stop' => $this->reminder->stopUrl(), 'address' => Setting::get('publisher.address')]);
    }
}
