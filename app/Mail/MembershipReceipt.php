<?php

namespace App\Mail;

use App\Models\MembershipOrder;
use Illuminate\Mail\Mailable;

final class MembershipReceipt extends Mailable
{
    public function __construct(public readonly MembershipOrder $order) {}

    public function build(): self
    {
        return $this->subject(match ($this->order->kind) {
            MembershipOrder::GIFT => 'Your gift is on its way',
            MembershipOrder::RENEWAL => 'Your membership was renewed',
            default => 'You are a member of '.config('app.name'),
        })
            ->text('mail.membership-receipt');
    }
}
