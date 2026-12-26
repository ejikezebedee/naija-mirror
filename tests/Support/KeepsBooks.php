<?php

namespace Tests\Support;

use App\Models\PaymentAttempt;
use App\Models\Purchase;
use App\Models\ShopBookNote;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Ledger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** Example sales, purchases and refunds for the shop's books, on 20 December 2026. SIMULATION: no real money. */
trait KeepsBooks
{
    use SuppliesOrders {
        SuppliesOrders::setUp as private suppliesOrders;
    }

    protected function setUp(): void
    {
        $this->suppliesOrders();
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'UTC'));
    }

    /** @param  array<string, int>  $sizes */
    protected function sold(array $sizes = ['M' => 2], array $with = []): ShopOrder
    {
        return $this->paidOrder($sizes, $with + ['provider' => 'paystack', 'provider_reference' => (string) Str::uuid(), 'paid_at' => now()->subDays(3)]);
    }

    protected function pay(ShopOrder $order, ?int $fee = 90, string $state = 'paid', int $number = 1): PaymentAttempt
    {
        return $order->attempts()->create(['number' => $number, 'provider' => 'paystack', 'reference' => (string) Str::uuid(), 'state' => $state, 'amount_minor' => $order->amount_minor, 'currency' => $order->currency, 'fee_minor' => $fee, 'paid_at' => $order->paid_at]);
    }

    protected function refund(ShopOrder $order, PaymentAttempt $attempt, int $amount, array $with = []): ShopRefund
    {
        return $order->refunds()->create($with + ['uuid' => (string) Str::uuid(), 'attempt_id' => $attempt->id, 'amount_minor' => $amount, 'currency' => $order->currency, 'reason' => 'Example', 'state' => 'done', 'extra' => false, 'done_at' => now()]);
    }

    protected function bought(int $pieces, ?int $unit, array $with = [], string $size = 'M'): Purchase
    {
        $purchase = Purchase::query()->create($with + ['supplier_id' => $this->supplier('Supplier '.Str::random(5))->id, 'status' => 'ordered', 'currency' => 'USD', 'delivery_minor' => 0, 'ordered_at' => now()->subDays(9)]);
        $line = $purchase->lines()->create(['product_id' => $this->shirt->id, 'option' => $size, 'name' => 'Example shirt', 'quantity' => $pieces, 'unit_minor' => $unit]);
        $this->travelTo(now()->subDays(8));
        app(\App\Services\Shop\StockBook::class)->receive($purchase, [$line->id => $pieces], [], ['place' => null, 'lot' => null, 'note' => null, 'form' => (string) Str::uuid()], $this->staff(\App\Enums\Role::Owner));
        $this->travelTo(now()->addDays(8));

        return $purchase;
    }

    /** @return array<string, int> what the accounts say, without the empty ones */
    protected function book(string $currency = 'USD', bool $all = true): array
    {
        $done = app(Books::class)->run($all);
        $this->assertSame(0, $done['failed']);
        $this->assertSame([], app(Ledger::class)->problems());

        return array_filter(app(Ledger::class)->sums(null, null)[$currency] ?? []);
    }

    protected function note(string $kind, int $amount, array $with = []): ShopBookNote
    {
        return ShopBookNote::query()->create($with + ['form' => (string) Str::uuid(), 'kind' => $kind, 'day' => '2026-12-18', 'currency' => 'USD', 'amount_minor' => $amount]);
    }
}
