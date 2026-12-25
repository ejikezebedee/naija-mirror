<?php

namespace App\Http\Controllers\Public;

use App\Models\BasketReminder;
use App\Services\Comments\CommentGuard;
use App\Support\Tables;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The customer's own yes to a reminder of the cart, and every way to take it back. */
final class BasketReminderController
{
    public function agree(Request $request): RedirectResponse
    {
        abort_unless(BasketReminder::open(), 404);
        $reader = $request->session()->get('reader_hash');
        if (! is_string($reader)) {
            return redirect()->route('reader');
        }
        $data = $request->validateWithBag('account', ['email' => ['required', 'string', 'max:255', 'email:rfc,filter'], 'agree' => ['accepted']], ['agree.*' => 'Tick the box if you want the reminder.'], ['email' => 'email address']);
        // The code by email proved this address, so nobody can ask for emails to somebody else.
        if (app(CommentGuard::class)->emailHash($data['email']) !== $reader) {
            throw ValidationException::withMessages(['email' => 'Write the email address you signed in with.'])->errorBag('account');
        }
        BasketReminder::query()->createOrFirst(['email_hash' => $reader], ['uuid' => (string) Str::uuid(), 'email' => mb_strtolower(trim($data['email'])), 'consent' => BasketReminder::CONSENT, 'consented_at' => now()]);

        return redirect()->route('reader')->with('account', 'Saved. You get an email when you leave something in your cart.');
    }

    /** Works also when the owner closed the reminders. */
    public function stop(Request $request): RedirectResponse
    {
        $reader = $request->session()->get('reader_hash');
        if (is_string($reader)) {
            BasketReminder::of($reader)?->delete();
        }

        return redirect()->route('reader')->with('account', 'Done. You get no more reminders of your cart.');
    }

    public function page(Request $request): View
    {
        return view('shop.reminder-stop', ['done' => false, 'action' => $request->fullUrl()]);
    }

    /** Also what mail programs call for their own "unsubscribe" button (RFC 8058). */
    public function off(string $uuid): View
    {
        if (Tables::ready('basket_reminders')) {
            BasketReminder::query()->where('uuid', $uuid)->delete();
        }

        return view('shop.reminder-stop', ['done' => true, 'action' => '']);
    }
}
