<?php

namespace App\Mail;

use App\Models\Complaint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tells a complainant that the complaint arrived, was decided, or that the appeal was decided. */
class ComplaintUpdate extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** @param 'received'|'decided'|'appeal_decided' $kind */
    public function __construct(public Complaint $complaint, public string $kind) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: match ($this->kind) {
            'received' => 'We received your complaint '.$this->complaint->reference,
            'decided' => 'Our decision on your complaint '.$this->complaint->reference,
            default => 'The outcome of your appeal '.$this->complaint->reference,
        }.' | '.config('app.name'));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.complaint-update', with: [
            'complaint' => $this->complaint,
            'kind' => $this->kind,
            'appealUrl' => $this->kind === 'decided' && $this->complaint->canBeAppealed() ? $this->complaint->appealUrl() : null,
        ]);
    }
}
