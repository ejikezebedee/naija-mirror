<?php

namespace App\Console\Commands;

use App\Models\PaymentAttempt;
use App\Models\ShopOrder;
use App\Services\Membership\PaystackGateway;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Payments\Attempts;
use App\Services\Shop\ShopCheckout;
use App\Support\Money;
use App\Support\Tables;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Throwable;

/**
 * For the day an older copy of the site was put back (docs/commerce/RECOVERY.md): what happened after the copy was made is missing
 * here. It only looks and tells. Two things it changes, each only when asked: payments of orders that are here are recorded, and a
 * row of invoice numbers moves, only forward.
 */
class ShopAfterRestore extends Command
{
    private const DAYS = 14;

    protected $signature = 'shop:after-restore
        {--record : record the payments whose order is here; the buyers get their receipts}
        {--since= : look at payments from this day on, for example 2026-12-20; without it the last 14 days}
        {--last-given=* : the last number a buyer has, as printed on the paper, for example INV-2026-00057; the next paper gets the one after it}';

    protected $description = 'After a backup was put back: can the data be read, which payments have no order here, and which invoice number comes next';

    public function handle(PaystackGateway $paystack, ShopCheckout $shop, Documents $documents): int
    {
        $since = $this->since();
        if ($since === null) {
            $this->error('--since must be a day that has begun, written like '.now()->toDateString().'.');

            return self::FAILURE;
        }
        if (! Tables::ready('shop_orders')) {
            $this->error('This database has no shop in it.');

            return self::FAILURE;
        }
        // Each by itself: what one of them cannot say must not hide the others.
        $good = [$this->key(), $this->payments($paystack, $shop, $since), $this->numbers($documents)];

        return in_array(false, $good, true) ? self::FAILURE : self::SUCCESS;
    }

    private function since(): ?CarbonImmutable
    {
        $day = $this->option('since');
        if ($day === null) {
            return CarbonImmutable::now()->subDays(self::DAYS)->startOfDay();
        }
        $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', (string) $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        $since = $parts ? CarbonImmutable::parse((string) $day)->startOfDay() : null;

        return $since?->isFuture() === true ? null : $since;
    }

    /** The oldest and the newest order: with a new key, orders made since then can be read and the older ones cannot. */
    private function key(): bool
    {
        $this->line('');
        $this->line('1. The key');
        $orders = collect([ShopOrder::query()->oldest('id')->first(), ShopOrder::query()->latest('id')->first()])->filter();
        if ($orders->isEmpty()) {
            $this->line('There is no order here to try the key with.');

            return true;
        }
        try {
            $orders->each(fn (ShopOrder $order) => $order->email);
        } catch (DecryptException) {
            $this->error('The key of this site (APP_KEY) CANNOT read the stored data: it is not the key the data was written with.');
            $this->line('Keep the site off and put the old key back. A new key in its place makes nothing readable.');

            return false;
        }
        $this->info('The key of this site can read the stored data.');

        return true;
    }

    private function payments(PaystackGateway $paystack, ShopCheckout $shop, CarbonImmutable $since): bool
    {
        $this->line('');
        $this->line('2. Payments at Paystack since '.$since->toDateString());
        if (! $paystack->isActive()) {
            $this->error('Paystack is not connected here, so nothing was looked at.');

            return false;
        }
        try {
            $missing = $this->missing($paystack->received($since));
        } catch (Throwable $e) {
            report($e);
            $this->error('Paystack’s list could not be read to its end, so nothing is said about it. Try again, or look in the Paystack account.');

            return false;
        }
        $record = (bool) $this->option('record');
        $good = true;
        foreach ($record ? $missing : [] as $reference => $row) {
            if (! $this->here($reference)) {
                continue;
            }
            try {
                $shop->charged($reference);
                $this->info('Recorded: '.$row[0].', '.$row[1]);
                unset($missing[$reference]);
            } catch (Throwable $e) {
                report($e);
                $this->error('Not recorded: '.$row[0].', '.$row[1].'. Look at it in the Paystack account.');
                $good = false;
            }
        }
        if ($missing === []) {
            $this->info('Every payment for the shop has its order here.');

            return $good;
        }
        $this->table(['Payment', 'Paid', 'Day'], array_values($missing));
        $this->warn(count($missing).' payments are not known here.'.($record ? '' : ' Nothing was changed.'));
        if (! $record && array_filter(array_keys($missing), $this->here(...)) !== []) {
            $this->line('Those named "order ..." have their order here. Run this again with --record, and they are recorded as paid.');
        }
        $this->line('Look the others up in the Paystack account: the buyer is there. The order number the buyer has is the first eight characters after "'.Attempts::REFERENCE.'".');

        return $good;
    }

    private static function uuid(string $reference): string
    {
        return substr($reference, strlen(Attempts::REFERENCE), 36);
    }

    private function here(string $reference): bool
    {
        return ShopOrder::query()->where('uuid', self::uuid($reference))->exists();
    }

    /**
     * Only reads: Attempts::find() would write the payment down.
     *
     * @param  list<array{reference: string, amount: int, currency: string, day: string|null}>  $payments
     * @return array<string, array{0: string, 1: string, 2: string}> by reference
     */
    private function missing(array $payments): array
    {
        $missing = [];
        foreach ($payments as $payment) {
            $reference = $payment['reference'];
            if (! str_starts_with($reference, Attempts::REFERENCE)) {
                continue; // A membership or a gift.
            }
            $order = ShopOrder::query()->where('uuid', self::uuid($reference))->first();
            if ($order !== null && $this->isKnown($order, $reference)) {
                continue;
            }
            // With an order here, the reference holds the secret address of the buyer's page.
            $missing[$reference] = [$order === null ? $reference : PaystackGateway::named($reference), Money::label($payment['amount'], $payment['currency']), $payment['day'] ?? 'not said'];
        }

        return $missing;
    }

    /** Whether the regular check knows this payment or will ask about it. */
    private function isKnown(ShopOrder $order, string $reference): bool
    {
        if ($order->provider_reference === $reference) {
            return true;
        }
        // An unpaid order whose payment page had not opened when the copy was made: nothing ever asks about it.
        if ($order->status === ShopOrder::PENDING && $order->checkout_url === null) {
            return false;
        }

        return $reference === Attempts::REFERENCE.$order->uuid || (Attempts::ready() && PaymentAttempt::query()->where('reference', $reference)->exists());
    }

    private function numbers(Documents $documents): bool
    {
        $this->line('');
        $this->line('3. Numbers of invoices, credit notes and cancellations');
        $good = true;
        foreach ((array) $this->option('last-given') as $last) {
            try {
                $this->info('The next paper after '.$last.' gets '.$documents->moveForward((string) $last).'.');
            } catch (DomainException $no) {
                $this->error($no->getMessage());
                $good = false;
            }
        }
        $numbers = Documents::lastNumbers();
        $this->line($numbers === [] ? 'No invoice, credit note or cancellation was made here.' : 'The last ones given here: '.implode(', ', $numbers).'.');
        $this->line('If a buyer has a later one, run this again with --last-given=, once for each row (INV, CN, CAN), so that no number is given twice.');

        return $good;
    }
}
