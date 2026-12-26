<?php

namespace Tests\Feature;

use App\Models\AffiliateCommission;
use App\Models\AffiliatePayout;
use App\Models\ProductionJob;
use App\Models\ShopBookNote;
use App\Models\ShopBooking;
use App\Models\ShopPartner;
use App\Models\StockMovement;
use App\Services\Shop\Finance\Books;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Commerce milestone 15: everything that happens in the shop is booked, once, in its own currency. SIMULATION: no real money. */
class ShopBooksTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    public function test_a_sale_with_everything_in_it_is_booked_once(): void
    {
        $order = $this->sold(['M' => 2], ['items_minor' => 4000, 'discount_minor' => 300, 'points_minor' => 200, 'points_used' => 20, 'delivery_minor' => 500, 'wrap_minor' => 100, 'amount_minor' => 4100, 'tax_minor' => 655, 'tax_rate' => 1900, 'tax_country' => 'DE']);
        $this->pay($order, 90);
        $expected = ['delivery_income' => -500, 'discounts' => 300, 'fees' => 90, 'paystack' => 4010, 'points' => 200, 'sales' => -4000, 'tax' => -655, 'tax_in_sales' => 655, 'wrap_income' => -100];
        $this->assertSame($expected, $this->book());
        $this->assertSame($expected, $this->book());
        $this->assertSame(['fee:'.$order->attempts()->sole()->id, 'sale:'.$order->id], ShopBooking::query()->orderBy('source')->pluck('source')->all());
        $this->assertSame('2026-12-17', ShopBooking::query()->where('kind', 'sale')->sole()->booked_on->toDateString());
    }

    public function test_practice_orders_and_orders_nobody_paid_are_not_in_the_books(): void
    {
        $this->paidOrder();
        $this->sold(['M' => 1], ['status' => 'pending', 'paid_at' => null]);
        $this->sold(['M' => 1], ['items_minor' => 0, 'amount_minor' => 0, 'provider' => 'free', 'needs_delivery' => false])->items()->update(['unit_minor' => 0]);
        $this->assertSame([], $this->book());
    }

    public function test_money_that_goes_back_takes_its_part_of_the_tax_with_it(): void
    {
        $order = $this->sold(['M' => 2], ['tax_minor' => 639, 'tax_rate' => 1900, 'tax_country' => 'DE']);
        $attempt = $this->pay($order, null);
        $this->refund($order, $attempt, 1333);
        $this->assertSame(['paystack' => 2667, 'refunds' => 1333, 'sales' => -4000, 'tax' => -(639 - 213), 'tax_in_sales' => 426], $this->book());
        $this->refund($order, $attempt, 2667);
        $order->update(['status' => 'refunded', 'refunded_at' => now()]);
        $this->assertSame(['refunds' => 4000, 'sales' => -4000], $this->book(), 'nothing is left of the tax');
        // From before refunds had their own records.
        $old = $this->sold(['L' => 1], ['status' => 'refunded', 'refunded_at' => now()]);
        $this->assertSame(['refunds' => 6000, 'sales' => -6000], $this->book());
        $this->assertDatabaseHas('shop_bookings', ['source' => 'refund-order:'.$old->id]);
        // Asked for, or on its way: no money has moved.
        $this->refund($this->sold(['L' => 1]), $attempt, 500, ['state' => 'sent', 'done_at' => null]);
        $this->assertSame(6000, $this->book()['refunds']);
    }

    public function test_a_payment_that_came_twice_is_owed_to_the_buyer_until_it_went_back(): void
    {
        $order = $this->sold();
        $this->pay($order, 0);
        $second = $this->pay($order, 0, 'extra', 2);
        $this->assertSame(['buyers_due' => -4000, 'paystack' => 8000, 'sales' => -4000], $this->book());
        $this->refund($order, $second, 4000, ['extra' => true]);
        $this->assertSame(['paystack' => 4000, 'sales' => -4000], $this->book());
    }

    public function test_the_oldest_purchase_gives_a_sale_its_cost(): void
    {
        $this->bought(3, 500, ['delivery_minor' => 250]);
        $this->bought(5, 700);
        $order = $this->sold(['M' => 2]);
        $this->assertSame(['goods' => 1000, 'payable' => -(1500 + 3500 + 250), 'paystack' => 4000, 'sales' => -4000, 'stock' => 4000, 'supplier_delivery' => 250], $this->book());
        // One piece is left of the first purchase; then the second one counts.
        $this->sold(['M' => 3]);
        $this->assertSame(1000 + 500 + 1400, $this->book()['goods']);
        $this->assertSame([2, 3], DB::table('shop_book_lines')->where('account', 'goods')->selectRaw('SUM(quantity) AS n')->groupBy('item_id')->orderBy('item_id')->pluck('n')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(1000, (int) DB::table('shop_book_lines')->where('account', 'goods')->where('item_id', $order->items()->sole()->id)->sum('debit_minor'));
    }

    public function test_an_unknown_cost_stays_unknown_and_is_booked_when_it_is_known(): void
    {
        $order = $this->sold(['M' => 2]);
        $this->bought(9, null, [], 'L');
        $this->sold(['L' => 1]);
        $this->assertArrayNotHasKey('goods', $this->book());
        // The owner types what the pieces cost.
        ShopBookNote::query()->create(['form' => (string) Str::uuid(), 'kind' => 'pieces', 'day' => '2026-12-17', 'currency' => 'USD', 'amount_minor' => 900, 'order_id' => $order->id, 'item_id' => $order->items()->sole()->id, 'product_id' => $this->shirt->id, 'quantity' => 2]);
        $now = $this->book();
        $this->assertSame([900, -900], [$now['goods'], $now['own']]);
    }

    public function test_a_purchase_in_another_currency_keeps_its_currency(): void
    {
        $this->bought(5, 300000, ['currency' => 'NGN']);
        $this->sold(['M' => 1]);
        $this->assertSame(['paystack' => 2000, 'sales' => -2000], $this->book());
        $this->assertSame(['goods' => 300000, 'payable' => -1500000, 'stock' => 1200000], $this->book('NGN'));
    }

    public function test_pieces_that_come_back_or_get_lost_leave_the_costs_or_join_them(): void
    {
        $this->bought(5, 500);
        $order = $this->sold(['M' => 2]);
        $this->book();
        $about = fn (string $reason, int $before, int $after, ?int $of = null) => StockMovement::query()->forceCreate(['product_id' => $this->shirt->id, 'option' => 'M', 'reason' => $reason, 'before' => $before, 'after' => $after, 'order_id' => $of, 'created_at' => now()]);
        $about('refund', 53, 54, $order->id);
        $now = $this->book();
        $this->assertSame([500, 2000], [$now['goods'], $now['stock']]);
        $about('lost', 54, 53);
        $now = $this->book();
        $this->assertSame([500, 1500, 500], [$now['goods'], $now['stock'], $now['lost_stock']]);
        // A number the owner lowers on the page of the product is a loss too.
        $about('owner', 53, 50);
        $now = $this->book();
        $this->assertSame([500, 0, 2000], [$now['goods'], $now['stock'] ?? 0, $now['lost_stock']]);
        $this->assertSame($now, $this->book());
    }

    public function test_a_supplier_order_is_booked_when_it_is_sent_and_corrected_by_the_bill(): void
    {
        $this->signIn($this->staff(\App\Enums\Role::Owner));
        $made = $this->sent($this->supplier(), ['delivery' => '3'], $this->sold(['M' => 3]));
        $this->assertSame(['goods' => 1500, 'payable' => -1800, 'paystack' => 6000, 'sales' => -6000, 'supplier_delivery' => 300], $this->book());
        $made->update(['invoice_minor' => 2100, 'invoice_on' => '2026-12-19']);
        $now = $this->book();
        $this->assertSame([1750, -2100, 350], [$now['goods'], $now['payable'], $now['supplier_delivery']]);
        $this->assertSame(1, ShopBooking::query()->whereNotNull('reverses_id')->count());
        $made->update(['paid_on' => '2026-12-20']);
        $now = $this->book();
        $this->assertSame(-2100, $now['bank']);
        $this->assertArrayNotHasKey('payable', $now);
        // The supplier says no in the end, and nothing has to be paid.
        $made->update(['status' => 'cancelled', 'invoice_minor' => null, 'paid_on' => null]);
        $this->assertSame(['paystack' => 6000, 'sales' => -6000], $this->book());
    }

    public function test_workshop_carrier_and_partner_costs(): void
    {
        $order = $this->sold(['M' => 1]);
        ProductionJob::query()->create(['kind' => 'order', 'status' => 'checked', 'order_id' => $order->id, 'item_id' => $order->items()->sole()->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 1, 'cost_minor' => 350, 'currency' => 'USD', 'made_at' => now(), 'form' => (string) Str::uuid()]);
        $parcel = $order->shipments()->create(['number' => 1, 'status' => 'sent', 'carrier' => 'other', 'cost_minor' => 420, 'cost_currency' => 'USD', 'sent_at' => now(), 'form_id' => (string) Str::uuid()]);
        $partner = ShopPartner::query()->create(['kind' => 'affiliate', 'email_hash' => str_repeat('b', 64), 'code' => 'EXAMPLE', 'status' => 'active']);
        $commission = AffiliateCommission::query()->create(['partner_id' => $partner->id, 'order_id' => $order->id, 'currency' => 'USD', 'base_minor' => 2000, 'rate' => 1000, 'amount_minor' => 200, 'status' => 'waiting', 'due_at' => now()]);
        $this->assertSame(['bank' => -770, 'commission' => 200, 'commission_due' => -200, 'delivery_cost' => 420, 'making' => 350, 'paystack' => 2000, 'sales' => -2000], $this->book());
        AffiliatePayout::query()->create(['partner_id' => $partner->id, 'currency' => 'USD', 'amount_minor' => 200, 'paid_on' => '2026-12-20']);
        $commission->update(['status' => 'paid']);
        $parcel->update(['cost_minor' => 400]);
        $now = $this->book();
        $this->assertSame([-950, 400], [$now['bank'], $now['delivery_cost']]);
        $this->assertArrayNotHasKey('commission_due', $now);
        // Refunded after it was paid: the partner owes it, until it comes off the next payment.
        $commission->update(['status' => 'owed']);
        $now = $this->book();
        $this->assertSame(200, $now['commission_due']);
        $this->assertArrayNotHasKey('commission', $now);
    }

    public function test_what_the_owner_types_is_booked_and_can_be_taken_back(): void
    {
        $note = fn (string $kind, int $amount) => ShopBookNote::query()->create(['form' => (string) Str::uuid(), 'kind' => $kind, 'day' => '2026-12-18', 'currency' => 'USD', 'amount_minor' => $amount]);
        $all = [];
        foreach (array_keys(ShopBookNote::KINDS) as $i => $kind) {
            $all[] = $note($kind, 100 + $i);
        }
        $this->assertNotSame([], $this->book());
        foreach ($all as $n) {
            $n->update(['withdrawn_at' => now()]);
        }
        $this->assertSame([], $this->book());
        $note('advertising', 5000);
        $note('payout', 3000);
        $this->assertSame(['advertising' => 5000, 'bank' => -2000, 'paystack' => -3000], $this->book());
    }

    public function test_one_order_that_cannot_be_booked_does_not_stop_the_others(): void
    {
        $bad = $this->sold(['M' => 1], ['amount_minor' => 1234]);
        $good = $this->sold(['M' => 1]);
        $done = app(Books::class)->run(true);
        $this->assertSame(1, $done['failed']);
        $this->assertDatabaseHas('shop_bookings', ['source' => 'sale:'.$good->id]);
        $this->assertDatabaseMissing('shop_bookings', ['source' => 'sale:'.$bad->id]);
        $this->assertSame([$bad->id], app(\App\Services\Shop\Finance\Missing::class)->notBooked());
        $this->artisan('shop:books --all')->assertFailed();
        $bad->update(['amount_minor' => 2000]);
        $this->artisan('shop:books --all')->assertSuccessful();
        $this->assertSame([], app(\App\Services\Shop\Finance\Missing::class)->notBooked());
    }

    public function test_the_hourly_run_looks_only_at_what_changed_lately(): void
    {
        $old = $this->sold();
        DB::table('shop_orders')->update(['updated_at' => now()->subDays(20)]);
        $new = $this->sold();
        app(Books::class)->run(false);
        $this->assertSame(['sale:'.$new->id], ShopBooking::query()->pluck('source')->all());
        app(Books::class)->run(true);
        $this->assertDatabaseHas('shop_bookings', ['source' => 'sale:'.$old->id]);
    }

    public function test_the_switch_stops_the_books_and_nothing_else(): void
    {
        \App\Models\Setting::put('shop.switch.books', false);
        $this->sold();
        $this->artisan('shop:books --all')->assertSuccessful();
        $this->assertDatabaseCount('shop_bookings', 0);
    }

    public function test_a_corrected_size_that_came_later_costs_what_it_cost(): void
    {
        $this->bought(5, 500, [], 'M');
        $this->travel(1)->days();
        $order = $this->sold(['M' => 1]);
        $this->travel(9)->days();
        $this->bought(5, 700, [], 'L');
        $this->travel(1)->days();
        app(\App\Services\Shop\OrderDesk::class)->swapSize($order, $order->items()->sole()->id, 'L', null);
        $this->book();
        $parts = fn () => \Illuminate\Support\Facades\DB::table('shop_cost_parts')->selectRaw('unit_minor, SUM(quantity) AS n')->groupBy('unit_minor')->having('n', '!=', 0)->pluck('n', 'unit_minor')->map(fn (mixed $n) => (int) $n)->all();
        $this->assertSame([700 => 1], $parts());
        app(\App\Services\Shop\OrderDesk::class)->swapSize($order, $order->items()->sole()->id, 'M', null);
        $this->book();
        $this->assertSame([500 => 1], $parts());
    }
}
