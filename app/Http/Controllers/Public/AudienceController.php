<?php

namespace App\Http\Controllers\Public;

use App\Mail\ConfirmSubscription;
use App\Models\Article;
use App\Models\Comment;
use App\Models\NewsletterSubscriber;
use App\Models\Setting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Reader-facing newsletter and comment endpoints. Privacy defaults:
 *  - newsletter: double opt-in, generic responses (no account enumeration), signed one-click unsubscribe;
 *  - comments: pre-moderated, display name only, no email or IP stored, no links allowed.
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

    public function comment(Request $request, string $slug): RedirectResponse
    {
        $article = Article::query()->visible()->where('slug', $slug)->first()
            ?? Article::query()->visible()->whereKey(\App\Support\ArticleSlug::articleIdForOldSlug($slug))->firstOrFail();
        abort_unless($article->comments_enabled && Setting::get('features.comments', false), 404);

        if (filled($request->input('website'))) {
            return back()->with('comment', 'Thank you. Comments are reviewed before they appear.');
        }

        $data = $request->validateWithBag('comment', [
            'display_name' => ['required', 'string', 'min:2', 'max:60', 'not_regex:/https?:|www\.|@/i'],
            'body' => ['required', 'string', 'min:5', 'max:2000', 'not_regex:/https?:\/\/|www\./i'],
            'guidelines' => ['accepted'],
        ], [
            'body.not_regex' => 'Links are not allowed in comments.',
            'display_name.not_regex' => 'Please use a display name without links or email addresses.',
        ]);

        Comment::create([
            'article_id' => $article->id,
            'display_name' => trim($data['display_name']),
            'body' => trim($data['body']),
            'status' => 'pending',
            // Daily-rotating pseudonymous fingerprint for abuse handling; the IP itself is not stored.
            'fingerprint' => hash_hmac('sha256', $request->ip().'|'.now()->toDateString(), (string) config('app.key')),
        ]);

        return back()->with('comment', 'Thank you. Comments are reviewed by an editor before they appear.');
    }

    private function subscribed(): RedirectResponse
    {
        return back()->with('newsletter', 'Thanks. If this address can be subscribed, we have sent a confirmation link. Check your inbox.');
    }
}
