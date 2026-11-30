<?php

namespace App\Mail;

use App\Models\NewsletterSubscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ConfirmSubscription extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public NewsletterSubscriber $subscriber, public string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your subscription to The Mirror briefing');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.confirm-subscription', with: [
            'confirmUrl' => route('newsletter.confirm', $this->token),
        ]);
    }
}
