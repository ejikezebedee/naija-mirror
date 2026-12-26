<?php

namespace App\Mail;

use App\Models\ShopReturn;
use Illuminate\Mail\Mailable;

/** Tells the owner to look. Who it is and what they wrote stays in the office. */
final class ReturnAlert extends Mailable
{
    public function __construct(public readonly ShopReturn $return, public readonly string $about) {}

    public function build(): self
    {
        return $this->subject('Return '.$this->return->number.' in the shop')->text('mail.shop-return-alert');
    }
}
