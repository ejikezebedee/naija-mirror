<?php

namespace App\Mail;

use App\Models\Assignment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tells a staff member that work was assigned to them. Only the title, deadline and a link; the brief stays in the newsroom. */
class AssignmentNotice extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Assignment $assignment) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New assignment: '.mb_substr($this->assignment->title, 0, 80).' | The Naija Mirror');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.assignment-notice', with: [
            'assignment' => $this->assignment,
            'url' => route('admin.assignments', ['open' => $this->assignment->id]),
        ]);
    }
}
