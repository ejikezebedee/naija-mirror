<?php

namespace App\Mail;

use App\Models\ShopTicket;
use Illuminate\Mail\Mailable;

/** To the office: only the number and what happened. */
final class TicketAlert extends Mailable
{
    public function __construct(public readonly ShopTicket $ticket, public readonly string $about) {}

    public function build(): self
    {
        return $this->subject('Message '.$this->ticket->number.' in the shop')->text('mail.shop-ticket-alert');
    }
}
