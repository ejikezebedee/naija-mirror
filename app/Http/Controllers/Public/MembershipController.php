<?php

namespace App\Http\Controllers\Public;

use App\Enums\MembershipPlan;
use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use App\Services\Comments\CommentGuard;
use App\Services\Membership\MembershipService;
use App\Services\Membership\PaystackGateway;
use App\Support\Members;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Joining, giving a membership to friends, and starting one that was given. */
final class MembershipController
{
    public function __construct(private readonly MembershipService $service) {}

    public function show(): Response
    {
        abort_unless(Members::enabled(), 404);

        return $this->page('membership.show');
    }

    public function join(Request $request): RedirectResponse
    {
        abort_unless(Members::open(), 404);
        $data = $request->validate($this->planRule() + ['email' => ['required', 'string', 'max:255', 'email:rfc']]);

        return redirect()->route('membership.order', $this->service->order(MembershipPlan::from($data['plan']), $data['email'], null, $data['currency'] ?? null)->uuid);
    }

    public function gift(): Response
    {
        abort_unless(Members::open(), 404);

        return $this->page('membership.gift', ['max' => (int) config('membership.max_gifts')]);
    }

    public function give(Request $request): RedirectResponse
    {
        abort_unless(Members::open(), 404);
        $data = $request->validate($this->planRule() + [
            'friends' => ['required', 'string', 'max:3000'],
            // One line: it is used in the subject of the friend's email.
            'from' => ['required', 'string', 'max:60', 'not_regex:/[\x00-\x1F\x7F]/'],
            'note' => ['nullable', 'string', 'max:500'],
            'email' => ['required', 'string', 'max:255', 'email:rfc'],
        ], [], ['friends' => 'friends’ email addresses', 'from' => 'your name', 'note' => 'message', 'email' => 'your email address']);

        $friends = collect(preg_split('/[\s,;]+/', $data['friends'], -1, PREG_SPLIT_NO_EMPTY) ?: [])->unique(fn (string $e) => mb_strtolower($e))->values();
        $max = (int) config('membership.max_gifts');
        if ($friends->isEmpty() || $friends->count() > $max) {
            throw ValidationException::withMessages(['friends' => "Enter between 1 and {$max} email addresses."]);
        }
        foreach ($friends as $friend) {
            if (validator(['e' => $friend], ['e' => ['max:255', 'email:rfc']])->fails()) {
                throw ValidationException::withMessages(['friends' => "“{$friend}” is not an email address. Put each address on its own line."]);
            }
        }
        $order = $this->service->order(MembershipPlan::from($data['plan']), $data['email'], [
            'to' => $friends->all(), 'from' => trim($data['from']), 'note' => trim((string) ($data['note'] ?? '')),
        ], $data['currency'] ?? null);

        return redirect()->route('membership.order', $order->uuid);
    }

    /** The order before and after payment. Payment is a link, never a form to another site (Content-Security-Policy). */
    public function order(MembershipOrder $order): Response
    {
        $gateway = Members::gateway();
        $payUrl = $order->canBePaid() && Members::enabled() && $gateway?->key() === $order->provider ? $gateway->payUrl($order) : null;

        return $this->page('membership.order', ['order' => $order, 'payUrl' => $payUrl]);
    }

    /** On to Paystack's own page. A redirect of a link, so no form of ours posts to another site. */
    public function pay(Request $request, MembershipOrder $order, PaystackGateway $paystack): RedirectResponse
    {
        abort_unless(Members::enabled() && $order->provider === PaystackGateway::KEY && $paystack->isActive(), 404);
        if (! $order->canBePaid()) {
            return redirect()->route('membership.order', $order->uuid);
        }
        // Someone who mistypes their address would pay every month and could never sign in or stop, and nobody may change
        // another member's plan by paying with that address. A private copy sends no email, so it does not ask.
        if (! $order->isGift() && $request->session()->get('reader_hash') !== $order->email_hash && ! app()->environment('local')) {
            $other = $request->session()->pull('reader_hash') !== null;
            $request->session()->put('reader_order', $order->uuid);

            return redirect()->route('reader', ['change' => 1])->withErrors($other ? ['address' => 'You were signed in with another address. Use the one you gave for this membership.'] : [], 'reader');
        }
        try {
            return redirect()->away($paystack->checkout($order))->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('membership.order', $order->uuid)->with('payment', 'The payment page did not open. Nothing was charged. Try again; if it still does not open, choose “Change the order” to start a new one.');
        }
    }

    /** Back from Paystack. The address proves nothing: Paystack is asked. */
    public function paid(MembershipOrder $order, PaystackGateway $paystack): RedirectResponse
    {
        abort_unless($order->provider === PaystackGateway::KEY && $paystack->isActive(), 404);
        try {
            $paid = $order->isPaid() || $paystack->confirm($order);
        } catch (Throwable $e) {
            report($e);
            $paid = false;
        }
        $to = redirect()->route('membership.order', $order->uuid);

        return $paid ? $to : $to->with('payment', 'Your payment is not confirmed yet. If you paid, do not pay again: we keep checking, and email you as soon as it is confirmed.');
    }

    /** The pretend checkout: local and testing only. */
    public function practice(MembershipOrder $order): Response
    {
        abort_unless(Members::isPractice(), 404);

        return $this->page('membership.practice', ['order' => $order]);
    }

    public function practicePay(Request $request, MembershipOrder $order, CommentGuard $guard): RedirectResponse
    {
        abort_unless(Members::isPractice() && $order->provider === 'practice', 404);
        $links = $this->service->markPaid($order, 'practice-'.$order->uuid);
        if (! $order->isGift()) {
            // Practice only, where no email is sent: on the live site a member signs in with the emailed code.
            $this->signIn($request, $guard->emailHash($order->email));
        }

        return redirect()->route('membership.order', $order->uuid)->with('practice_links', array_values($links));
    }

    public function openGift(string $token): Response
    {
        return $this->page('membership.start', ['gift' => $this->giftOr404($token), 'token' => $token]);
    }

    /** A button, not the link itself, starts the gift: mail programs open links on their own to check them. */
    public function startGift(Request $request, string $token, CommentGuard $guard): RedirectResponse
    {
        $gift = $this->giftOr404($token);
        if (! $this->service->openGift($gift)) {
            return redirect()->route('membership.gift.open', $token);
        }
        // The link reached the friend's own mailbox and works once: the same proof as the emailed sign-in code.
        $this->signIn($request, $guard->emailHash($gift->recipient_email));

        return redirect()->route('reader')->with('membership', 'Welcome. Your membership has started.');
    }

    public function stop(): RedirectResponse
    {
        $membership = Members::renewing() ?? Members::current();
        abort_if($membership === null, 403);
        try {
            $this->service->stopRenewal($membership);
        } catch (Throwable $e) {
            Log::error('Membership renewal could not be stopped', ['membership' => $membership->id, 'error' => $e::class]);

            return redirect()->route('reader')->withErrors(['membership' => 'The renewal could not be stopped just now. Try again, or contact us and we will stop it for you.'], 'membership');
        }

        return redirect()->route('reader')->with('membership', 'Your membership will not renew.'.($membership->isActive() ? ' You keep it until '.$membership->ends_at->format('j F Y').'.' : ''));
    }

    /** @return array<string, mixed> */
    private function planRule(): array
    {
        return ['plan' => ['required', Rule::in(array_keys(Members::plans()))], 'currency' => ['nullable', 'string', Rule::in(Members::currencies())]];
    }

    private function giftOr404(string $token): MembershipGift
    {
        abort_unless(Members::enabled(), 404);

        return $this->service->findGift($token) ?? abort(404);
    }

    private function signIn(Request $request, string $hash): void
    {
        DB::table('reader_profiles')->insertOrIgnore(['email_hash' => $hash, 'created_at' => now()]);
        $request->session()->regenerate(true);
        $request->session()->put(['reader_hash' => $hash, 'reader_name' => DB::table('reader_profiles')->where('email_hash', $hash)->value('display_name')]);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data = []): Response
    {
        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'same-origin');
    }
}
