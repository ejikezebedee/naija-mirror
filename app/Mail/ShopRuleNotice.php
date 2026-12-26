<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** To the office, from a rule the owner made (App\Services\Shop\Rules\Rules). Never to a buyer. */
final class ShopRuleNotice extends Mailable
{
    public function __construct(public readonly string $rule, public readonly string $title, public readonly string $url, public readonly ?string $body = null) {}

    public function build(): self
    {
        return $this->subject(mb_substr('Shop: '.$this->title, 0, 150))->text('mail.shop-rule');
    }
}
