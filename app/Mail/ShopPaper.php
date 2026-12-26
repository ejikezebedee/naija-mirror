<?php

namespace App\Mail;

use App\Models\ShopDocument;
use Illuminate\Mail\Mailable;

/** Only the link to the order: the paper has an address on it. */
final class ShopPaper extends Mailable
{
    use SpeaksTheirLanguage;

    public function __construct(public readonly ShopDocument $paper) {}

    public function build(): self
    {
        return $this->say($this->paper->order->language, $this->paper->label().' from '.config('app.name'), 'mail.shop-paper');
    }
}
