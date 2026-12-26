<?php

namespace App\Mail;

use App\Models\ProductVersion;
use App\Models\ShopOrder;
use Illuminate\Mail\Mailable;

/** A new version of a file, only for a buyer who asked to hear of it. */
final class ShopFileNews extends Mailable
{
    public function __construct(public readonly ShopOrder $order, public readonly ProductVersion $version) {}

    public function build(): self
    {
        return $this->subject('New version: '.$this->version->product->name)->text('mail.shop-file-news');
    }
}
