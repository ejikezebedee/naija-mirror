<?php

namespace App\Mail;

use App\Models\ProductRecall;
use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

/** Tells a buyer that something they bought is not safe. In English, and below it in German when the owner wrote that. */
final class RecallNews extends Mailable
{
    public function __construct(public readonly ProductRecall $recall, public readonly ShopOrder $order) {}

    public function build(): self
    {
        return $this->subject(ProductRecall::KINDS[$this->recall->kind].': '.$this->recall->product_name)->text('mail.shop-recall');
    }
}
