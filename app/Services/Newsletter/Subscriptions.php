<?php

namespace App\Services\Newsletter;

use App\Mail\ConfirmSubscription;
use App\Models\NewsletterSubscriber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Asking for the newsletter. Nobody is on the list before they press the link in the email this sends. */
final class Subscriptions
{
    private const CONSENT = 'I agree to receive The Mirror briefing by email. I can unsubscribe at any time.';

    public function ask(string $email): void
    {
        $email = mb_strtolower(trim($email));

        $suppressed = DB::table('newsletter_suppressions')->where('email_hash', NewsletterSubscriber::hashEmail($email))->exists();
        $subscriber = NewsletterSubscriber::query()->where('email', $email)->first();

        if ($suppressed || $subscriber?->status === 'confirmed') {
            return;
        }

        // Do not resend confirmation more than once every 10 minutes to the same address.
        if ($subscriber && $subscriber->confirm_sent_at?->gt(now()->subMinutes(10))) {
            return;
        }

        $token = Str::random(64);
        $subscriber = NewsletterSubscriber::query()->updateOrCreate(['email' => $email], [
            'status' => 'pending',
            'confirm_token_hash' => hash('sha256', $token),
            'confirm_sent_at' => now(),
            'consent_text' => self::CONSENT,
            'unsubscribed_at' => null,
        ]);

        Mail::to($email)->send(new ConfirmSubscription($subscriber, $token));
    }
}
