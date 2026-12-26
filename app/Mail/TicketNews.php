<?php

namespace App\Mail;

use App\Models\ShopTicket;
use Illuminate\Mail\Mailable;

/** To the buyer: we got it, we answered, or we think it is solved. What they wrote is never repeated. */
final class TicketNews extends Mailable
{
    use SpeaksTheirLanguage;

    /** @param  string|null  $answer  our words, only for "answer" */
    public function __construct(public readonly ShopTicket $ticket, public readonly string $what, public readonly ?string $answer = null) {}

    public function build(): self
    {
        $number = $this->ticket->number;

        return $this->say($this->ticket->order?->language, match ($this->what) {
            'got' => 'We got your message, '.$number, 'solved' => 'Was this solved? '.$number, default => 'Our answer, '.$number,
        }, 'mail.shop-ticket');
    }
}
