<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One newsroom notification: a short line and a link into the newsroom. Always shown in the notification centre;
 * also emailed when the person chose "email me newsroom notifications". Never carries reader personal data.
 */
class NewsroomNotice extends Notification implements ShouldQueue
{
    use Queueable;


    public const KINDS = [
        'assignment' => 'Assignment', 'review_requested' => 'Review requested', 'review_decided' => 'Review decision',
        'complaint' => 'Complaint', 'community_report' => 'Community report', 'newsroom_ai' => 'Automated newsroom',
        'reader_story' => 'Reader story',
        'supply' => 'Suppliers and production',
        'shop' => 'Shop',
    ];

    public function __construct(public string $kind, public string $title, public string $url)
    {
        // Sent by the queue worker, and only once the change that caused it has been saved.
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        // Security notices always go by email as well: that is where someone else's sign-in changes get noticed.
        return ($notifiable->notify_by_email || $this->kind === 'security') && filled($notifiable->email) ? ['database', 'mail'] : ['database'];
    }

    /** @return array{kind: string, title: string, url: string} */
    public function toArray(User $notifiable): array
    {
        return ['kind' => $this->kind, 'title' => $this->title, 'url' => $this->url];
    }

    public function toMail(User $notifiable): MailMessage
    {
        if ($this->kind === 'security') {
            // Sent to staff and advertisers alike, and always sent (see via), so no newsroom wording and no opt-out line.
            return (new MailMessage)->subject('Sign-in security: '.mb_substr($this->title, 0, 90))
                ->line($this->title)->action('Review your sign-in settings', $this->url)
                ->line('We email you about every change to how you sign in. If you did not make this change, change your password and contact us straight away.');
        }

        return (new MailMessage)->subject((self::KINDS[$this->kind] ?? 'Newsroom').': '.mb_substr($this->title, 0, 90))
            ->line($this->title)->action('Open in the newsroom', $this->url)
            ->line('You can switch these emails off on your account page.');
    }
}
