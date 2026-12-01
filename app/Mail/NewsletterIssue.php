<?php

namespace App\Mail;

use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/**
 * A newsletter issue for one subscriber (or a test copy for a staff member, without an unsubscribe link).
 * Carries RFC 8058 one-click unsubscribe headers; no tracking pixels.
 */
class NewsletterIssue extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public NewsletterCampaign $campaign, public ?NewsletterSubscriber $subscriber = null) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->subscriber === null ? '[Test] ' : '').$this->campaign->subject);
    }

    public function headers(): Headers
    {
        if ($this->subscriber === null) {
            return new Headers;
        }

        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribeUrl().'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Precedence' => 'bulk',
        ]);
    }

    public function content(): Content
    {
        return new Content(html: 'mail.newsletter-issue', text: 'mail.newsletter-issue-text', with: [
            'campaign' => $this->campaign,
            'stories' => $this->campaign->stories(),
            'unsubscribeUrl' => $this->subscriber ? $this->unsubscribeUrl() : null,
            'address' => Setting::get('publisher.address'),
        ]);
    }

    private function unsubscribeUrl(): string
    {
        return URL::signedRoute('newsletter.unsubscribe', ['subscriber' => $this->subscriber]);
    }
}
