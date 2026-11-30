<?php

namespace App\Mail;

use App\Models\Enquiry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the newsroom that a contact-form message is waiting. Deliberately contains only the
 * category, reference and a link to the inbox: the reader's name, address, subject and message
 * stay in the access-controlled newsroom and are never copied into email.
 */
class NewEnquiryAlert extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Enquiry $enquiry) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New '.strtolower($this->enquiry->categoryLabel()).' '.$this->enquiry->reference.' | The Naija Mirror');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.new-enquiry-alert', with: [
            'enquiry' => $this->enquiry,
            'inboxUrl' => route('admin.enquiries.show', $this->enquiry),
        ]);
    }
}
