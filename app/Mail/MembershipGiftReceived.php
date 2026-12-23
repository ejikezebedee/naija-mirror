<?php

namespace App\Mail;

use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use Illuminate\Mail\Mailable;

final class MembershipGiftReceived extends Mailable
{
    public function __construct(public readonly MembershipOrder $order, public readonly MembershipGift $gift, public readonly string $link) {}

    public function build(): self
    {
        return $this->subject('A gift for you from '.$this->order->gift['from'])->text('mail.membership-gift');
    }
}
