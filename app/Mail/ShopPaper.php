<?php

namespace App\Mail;

use App\Models\ShopDocument;
use Illuminate\Mail\Mailable;

/** Only the link to the order: the paper has an address on it. */
final class ShopPaper extends Mailable
{
    public function __construct(public readonly ShopDocument $paper) {}

    public function build(): self
    {
        return $this->subject($this->paper->label().' from '.config('app.name'))->text('mail.shop-paper');
    }
}
