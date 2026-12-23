<?php

namespace App\Console\Commands;

use App\Models\Membership;
use App\Models\MembershipOrder;
use App\Services\Membership\MembershipService;
use App\Services\Membership\PaystackGateway;
use App\Support\Tables;
use Illuminate\Console\Command;
use Throwable;

/** Asks Paystack about payments whose notification never arrived, so nobody pays without becoming (or staying) a member. */
class ReconcileMemberships extends Command
{
    protected $signature = 'membership:reconcile {--all : also look at every member and two weeks of orders, and delete old data (daily)}';

    protected $description = 'Check unconfirmed membership payments, renewals and stops with the payment company';

    public function handle(PaystackGateway $paystack, MembershipService $service): int
    {
        if (! Tables::ready('memberships')) {
            return self::SUCCESS;
        }
        $service->resendUnsent();
        if ($this->option('all')) {
            $service->prune();
        }
        if (! $paystack->isActive()) {
            return self::SUCCESS;
        }
        $all = (bool) $this->option('all');
        $failed = 0;
        $try = function (callable $check) use (&$failed): void {
            try {
                $check();
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        };
        MembershipOrder::query()->where('provider', PaystackGateway::KEY)->where('status', MembershipOrder::PENDING)->whereNotNull('checkout_url')
            ->whereBetween('created_at', [now()->subDays($all ? 14 : 2), now()->subMinutes(5)])
            ->chunkById(100, fn ($orders) => $orders->each(fn (MembershipOrder $order) => $try(fn () => $paystack->confirm($order))));

        // Hourly: whose time is running out, who joined and who stopped lately. Daily: everyone, because a charge need not
        // fall near the end date (gifts and plan changes add time), and Paystack may charge whatever our record says.
        $lately = now()->subDays(3);
        Membership::query()->where('provider', PaystackGateway::KEY)->whereNotNull('provider_customer')
            ->when(! $all, fn ($members) => $members->where(fn ($some) => $some
                ->where(fn ($q) => $q->where('renews', true)->whereBetween('ends_at', [now()->subDays(7), now()->addDay()]))
                ->orWhere('renewal_stopped_at', '>', $lately)
                ->orWhereIn('email_hash', MembershipOrder::query()->select('email_hash')->where('kind', MembershipOrder::JOIN)->where('paid_at', '>', $lately))))
            ->chunkById(100, fn ($members) => $members->each(function (Membership $member) use ($try, $paystack): void {
                $try(fn () => $paystack->collectRenewals($member));
                $try(fn () => $paystack->syncRenewal($member));
            }));
        if ($failed > 0) {
            $this->error("{$failed} checks failed; they are tried again next time.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
