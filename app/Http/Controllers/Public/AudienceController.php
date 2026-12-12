<?php

namespace App\Http\Controllers\Public;

use App\Mail\ConfirmSubscription;
use App\Models\NewsletterSubscriber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Reader-facing newsletter endpoints (comments: CommentController). Privacy defaults: double opt-in,
 * generic responses (no account enumeration), signed one-click unsubscribe.
 */
class AudienceController
{
    private const CONSENT = 'I agree to receive The Mirror briefing by email. I can unsubscribe at any time.';

    public function subscribe(Request $request): RedirectResponse
    {
        if (filled($request->input('website'))) {
            return $this->subscribed(); // honeypot: pretend success, store nothing
        }

        $data = $request->validateWithBag('newsletter', ['email' => ['required', 'email:rfc', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));

        $suppressed = DB::table('newsletter_suppressions')->where('email_hash', NewsletterSubscriber::hashEmail($email))->exists();
        $subscriber = NewsletterSubscriber::query()->where('email', $email)->first();

        if ($suppressed || $subscriber?->status === 'confirmed') {
            return $this->subscribed();
        }

        // Do not resend confirmation more than once every 10 minutes to the same address.
        if ($subscriber && $subscriber->confirm_sent_at?->gt(now()->subMinutes(10))) {
            return $this->subscribed();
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

        return $this->subscribed();
    }

    public function confirm(string $token): View
    {
        $subscriber = NewsletterSubscriber::query()->where('confirm_token_hash', hash('sha256', $token))->first();
        $valid = $subscriber && $subscriber->status === 'pending' && $subscriber->confirm_sent_at?->gt(now()->subDays(7));

        if ($valid) {
            $subscriber->update(['status' => 'confirmed', 'confirmed_at' => now(), 'confirm_token_hash' => null]);
        }

        return view('newsletter.result', [
            'title' => $valid ? 'Subscription confirmed' : 'Link expired',
            'message' => $valid
                ? 'Thank you. You will receive The Mirror briefing. Every email contains a one-click unsubscribe link.'
                : 'This confirmation link is invalid or has expired. Please subscribe again.',
        ]);
    }

    public function unsubscribeForm(NewsletterSubscriber $subscriber): View
    {
        return view('newsletter.unsubscribe', ['subscriber' => $subscriber, 'action' => request()->fullUrl()]);
    }

    /** Also the target of RFC 8058 List-Unsubscribe-Post one-click requests. */
    public function unsubscribe(NewsletterSubscriber $subscriber): View
    {
        $subscriber->update(['status' => 'unsubscribed', 'unsubscribed_at' => now(), 'confirm_token_hash' => null]);

        return view('newsletter.result', ['title' => 'You have unsubscribed', 'message' => 'You will not receive further newsletters at this address.']);
    }

    private function subscribed(): RedirectResponse
    {
        return back()->with('newsletter', 'Thanks. If this address can be subscribed, we have sent a confirmation link. Check your inbox.');
    }
}
