<?php

namespace App\Services\Membership;

use App\Enums\MembershipPlan;
use App\Mail\MembershipGiftReceived;
use App\Mail\MembershipReceipt;
use App\Models\Membership;
use App\Models\MembershipGift;
use App\Models\MembershipOrder;
use App\Services\Comments\CommentGuard;
use App\Support\Members;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** The one place memberships, orders and gifts are written. */
final class MembershipService
{
    public function __construct(private readonly CommentGuard $guard) {}

    /**
     * @param  array{to: list<string>, from: string, note: string}|null  $gift
     * @param  string|null  $currency  the one the reader chose; the order is in the one they are charged in
     */
    public function order(MembershipPlan $plan, string $email, ?array $gift = null, ?string $currency = null): MembershipOrder
    {
        $chosen = $currency ?? Members::currencies()[0] ?? null;
        $charged = $chosen === null ? null : Members::chargeCurrency($chosen);
        $price = $charged === null ? null : Members::price($plan, $charged);
        $gateway = Members::gateway();
        if ($price === null || $gateway === null) {
            throw new LogicException('Membership is not open.');
        }
        $quantity = $gift === null ? 1 : count($gift['to']);

        return MembershipOrder::query()->create([
            'uuid' => (string) Str::uuid(), 'kind' => $gift === null ? MembershipOrder::JOIN : MembershipOrder::GIFT,
            'plan' => $plan, 'quantity' => $quantity, 'amount_minor' => $price * $quantity, 'currency' => $charged,
            'email_hash' => $this->guard->emailHash($email), 'email' => trim($email), 'gift' => $gift, 'provider' => $gateway->key(),
        ]);
    }

    /**
     * The payment company confirmed this order. Safe to call twice: the order is locked and only a pending one counts, so
     * a repeated notification never gives a second month or a second gift.
     *
     * @return array<int, string> links of new gifts by gift number (for the emails; they are not stored)
     */
    public function markPaid(MembershipOrder $order, string $reference): array
    {
        $links = DB::transaction(function () use ($order, $reference): ?array {
            $locked = MembershipOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== MembershipOrder::PENDING) {
                return null;
            }
            $locked->update(['status' => MembershipOrder::PAID, 'provider_reference' => $reference, 'paid_at' => now()]);
            if (! $locked->isGift()) {
                // A renewal charged just before the member stopped it does not switch renewing on again.
                $renews = $locked->kind !== MembershipOrder::RENEWAL || Membership::query()->where('email_hash', $locked->email_hash)->where('renews', true)->exists();
                $member = $this->extend($locked->email, $locked->plan, Membership::PAID, $renews);
                if ($locked->kind === MembershipOrder::JOIN) {
                    $member->update(['renewal_stopped_at' => null]);
                }

                return [];
            }
            $links = [];
            foreach ($locked->gift['to'] ?? [] as $friend) {
                $token = Str::random(48);
                $gift = $locked->gifts()->create(['recipient_email' => $friend, 'plan' => $locked->plan, 'token_hash' => self::tokenHash($token),
                    'expires_at' => now()->addMonths((int) config('membership.gift_valid_months'))]);
                $links[$gift->id] = route('membership.gift.open', $token);
            }

            return $links;
        });
        $order->refresh();
        if ($links === null) {
            return [];
        }
        // After the payment is recorded: an email that fails never undoes it (the newsroom can send a gift again).
        $this->mail($order->email, new MembershipReceipt($order));
        foreach ($order->gifts()->whereKey(array_keys($links))->get() as $gift) {
            if (! $this->sendGift($gift, $links[$gift->id])) {
                break; // Email is down: resendUnsent() sends the rest.
            }
        }

        return $links;
    }

    /** The payment company charged a member again. The company's reference makes a repeated report count once. */
    public function renew(Membership $member, MembershipPlan $plan, int $amount, string $currency, string $provider, string $reference): void
    {
        $order = MembershipOrder::query()->createOrFirst(['provider' => $provider, 'provider_reference' => $reference], [
            'uuid' => (string) Str::uuid(), 'kind' => MembershipOrder::RENEWAL, 'plan' => $plan, 'amount_minor' => $amount,
            'currency' => $currency, 'email_hash' => $member->email_hash, 'email' => $member->email,
        ]);
        $this->markPaid($order, $reference);
    }

    /**
     * What the privacy page promises: orders nobody paid go after 30 days (a payment is looked for during 14), and what a
     * gift says about friends goes 13 months after it was paid, when its link has run out. The payment itself is kept.
     */
    public function prune(): void
    {
        MembershipOrder::query()->where('status', MembershipOrder::PENDING)->where('created_at', '<', now()->subDays(30))->delete();
        $months = (int) config('membership.gift_valid_months') + 1;
        MembershipOrder::query()->where('kind', MembershipOrder::GIFT)->where('paid_at', '<', now()->subMonthsNoOverflow($months))->whereNotNull('gift')
            ->chunkById(100, fn ($orders) => $orders->each(fn (MembershipOrder $order) => DB::transaction(function () use ($order): void {
                $order->gifts()->delete();
                $order->update(['gift' => null]);
            })));
    }

    /** Paid gifts whose email never left (mail was down, or the server stopped part-way). */
    public function resendUnsent(): void
    {
        $gifts = MembershipGift::query()->whereNull('sent_at')->whereNull('redeemed_at')->whereBetween('created_at', [now()->subDays(7), now()->subMinutes(10)])->limit(100)->get();
        foreach ($gifts as $gift) {
            if (! $this->resendGift($gift)) {
                break;
            }
        }
    }

    /** A new link for a gift that was not opened yet; the earlier link stops working. */
    public function resendGift(MembershipGift $gift): bool
    {
        if (! $gift->canBeOpened()) {
            return false;
        }
        $token = Str::random(48);
        $gift->update(['token_hash' => self::tokenHash($token)]);

        return $this->sendGift($gift, route('membership.gift.open', $token));
    }

    public function findGift(string $token): ?MembershipGift
    {
        return MembershipGift::query()->where('token_hash', self::tokenHash($token))->first();
    }

    /** Starts (or lengthens) the friend's membership; false when the gift was already opened or has run out. */
    public function openGift(MembershipGift $gift): bool
    {
        return DB::transaction(function () use ($gift): bool {
            $locked = MembershipGift::query()->whereKey($gift->id)->lockForUpdate()->firstOrFail();
            if (! $locked->canBeOpened()) {
                return false;
            }
            $locked->update(['redeemed_at' => now()]);
            $this->extend($locked->recipient_email, $locked->plan, Membership::GIFT, false);

            return true;
        });
    }

    public function grant(string $email, MembershipPlan $plan): Membership
    {
        return DB::transaction(fn () => $this->extend($email, $plan, Membership::GRANTED, false));
    }

    /** No more charges; the member keeps what is already paid for. */
    public function stopRenewal(Membership $membership): void
    {
        self::exclusively($membership, function () use ($membership): void {
            $membership->refresh();
            if (! $membership->renews && ! $membership->hasCustomer()) {
                return;
            }
            // The company is asked even when our record says it does not renew: only its answer is proof.
            (Members::gateway($membership->provider) ?? throw new LogicException('No payment company is connected.'))->stopRenewal($membership);
            $membership->update(['renews' => false, 'renewal_stopped_at' => now()]);
        });
    }

    public function end(Membership $membership): void
    {
        $this->stopRenewal($membership);
        $membership->update(['ends_at' => now()]);
    }

    /** One change at a time to what a member is charged: a stop and a check with the company must not cross. */
    public static function exclusively(Membership $membership, \Closure $change): void
    {
        Cache::lock('membership:renewal:'.$membership->id, 60)->block(20, $change);
    }

    /** Adds the paid time after any time that is left, so nobody loses days. Runs inside a transaction. */
    private function extend(string $email, MembershipPlan $plan, string $source, bool $renews): Membership
    {
        $hash = $this->guard->emailHash($email);
        $now = now();
        // Two payments at the same moment both find one row: created once, then locked.
        Membership::query()->createOrFirst(['email_hash' => $hash], ['email' => trim($email), 'plan' => $plan, 'source' => $source,
            'renews' => false, 'started_at' => $now, 'ends_at' => $now]);
        $membership = Membership::query()->where('email_hash', $hash)->lockForUpdate()->firstOrFail();
        $wasActive = $membership->ends_at->gt($now);
        $changes = ['ends_at' => $plan->extend($wasActive ? $membership->ends_at : $now)];
        if (! $wasActive) {
            $changes += ['started_at' => $now, 'plan' => $plan, 'source' => $source, 'renews' => $renews || $membership->renews];
        } elseif ($renews) {
            $changes += ['plan' => $plan, 'source' => $source, 'renews' => true];
        }
        $membership->update($changes);

        return $membership;
    }

    private function sendGift(MembershipGift $gift, string $link): bool
    {
        $sent = $this->mail($gift->recipient_email, new MembershipGiftReceived($gift->order, $gift, $link));
        if ($sent) {
            $gift->update(['sent_at' => now()]);
        }

        return $sent;
    }

    private function mail(string $to, \Illuminate\Mail\Mailable $message): bool
    {
        try {
            Mail::to($to)->send($message);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private static function tokenHash(string $token): string
    {
        return hash('sha256', 'gift|'.$token);
    }
}
