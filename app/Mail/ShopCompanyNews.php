<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

/** Our answer to a company that asked for an account or a price. */
final class ShopCompanyNews extends Mailable
{
    public function __construct(public readonly string $about, public readonly string $text, public readonly ?string $answer, public readonly string $url) {}

    public function build(): self
    {
        return $this->subject($this->about)->text('mail.shop-company');
    }
}
