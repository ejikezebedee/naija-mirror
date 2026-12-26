<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ProductionJob;
use App\Models\Shipment;
use App\Models\ShopBooking;
use App\Models\ShopBookNote;
use App\Models\ShopOrder;
use App\Models\StockMovement;
use App\Models\SupplierOrder;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\Figures;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Finance\Missing;
use App\Services\Shop\Finance\Profit;
use App\Services\Shop\Finance\Seller;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\ShopCheckout;
use App\Services\Shop\Stock;
use App\Services\Shop\StockBook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\KeepsBooks;
use Tests\TestCase;

/** Commerce milestone 15: the books say the same in whatever order things happen, and an unknown cost is never a profit. SIMULATION: no real money. */
class ShopBooksEventsTest extends TestCase
{
    use KeepsBooks, RefreshDatabase;

    /** Paid through the shop itself, so the stock and what is owed are written down as they really are. */
    private function real(int $pieces = 2): ShopOrder
    {
        $order = $this->sold(['M' => $pieces], ['status' => 'pending', 'paid_at' => null]);
        app(ShopCheckout::class)->markPaid($order, (string) Str::uuid());
        $order->refresh()->attempts()->update(['fee_minor' => 90]);

        return $order;
    }

    private function send(ShopOrder $order, int $pieces = 2): Shipment
    {
        [$parcel] = app(Parcels::class)->pack($order->refresh(), [$order->items()->sole()->id => $pieces], ['cost_minor' => 100, 'cost_currency' => 'USD'], $this->staff(Role::Owner), true, (string) Str::uuid());

        return $parcel->refresh();
    }

    private function supply(ShopOrder $order, int $pieces, int $unit): SupplierOrder
    {
        $made = SupplierOrder::query()->create(['order_id' => $order->id, 'supplier_id' => $this->supplier('Maker '.Str::random(5))->id, 'currency' => 'USD', 'status' => 'sent', 'approved_at' => now(), 'sent_at' => now(), 'delivery_minor' => 0]);
        $item = $order->items()->sole();
        $made->lines()->create(['item_id' => $item->id, 'product_id' => $item->product_id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => $pieces, 'unit_minor' => $unit]);

        return $made;
    }

    /** @return array<string, mixed> */
    private function figures(string $month = '2026-12'): array
    {
        app(Books::class)->run(true);
        $from = Carbon::parse($month.'-01', 'UTC');

        return app(Figures::class)->between($from, $from->copy()->endOfMonth())['USD'] ?? [];
    }

    private function goodsOf(ShopOrder $order): int
    {
        return (int) DB::table('shop_book_lines as l')->join('shop_bookings as b', 'b.id', '=', 'l.booking_id')->where('b.order_id', $order->id)->where('l.account', 'goods')->selectRaw('SUM(l.debit_minor) - SUM(l.credit_minor) AS n')->value('n');
    }

    /** @return list<array{id: int, product_id: int|null, label: string, quantity: int, owed: int}> */
    private function unknown(ShopOrder $order): array
    {
        return app(Missing::class)->of(ShopOrder::query()->whereKey($order->id)->get())[$order->id]['pieces'] ?? [];
    }

    private function stock(string $kind, int $pieces): void
    {
        app(StockBook::class)->change($this->shirt->refresh(), ['option' => 'M', 'kind' => $kind, 'quantity' => $pieces, 'place' => null, 'to_place' => null, 'note' => null, 'form' => (string) Str::uuid()], $this->staff(Role::Owner));
    }

    /** The number typed on the page of the product. */
    private function byHand(int $left): void
    {
        DB::transaction(function () use ($left): void {
            $shirt = $this->shirt->refresh();
            $shirt->update(['options' => ['M' => $left] + $shirt->options]);
            app(Stock::class)->record($shirt, 'owner', null, $this->staff(Role::Owner));
        });
    }

    public function test_a_supplier_order_counts_the_same_before_and_after_the_hourly_run(): void
    {
        $this->bought(10, 500);
        $this->book();
        $order = $this->real();
        $this->assertSame(1000, $this->book(all: false)['goods']);
        $made = $this->supply($order, 2, 700);
        foreach ([false, true, false] as $all) {
            $now = $this->book(all: $all);
            $this->assertSame([1400, 5000], [$now['goods'], $now['stock']], 'the supplier makes both, so none came from the shelf');
        }
        // The other way round, for the next order.
        $next = $this->real();
        $this->supply($next, 2, 700);
        $now = $this->book(all: false);
        $this->assertSame([2800, 5000, 1400], [$now['goods'], $now['stock'], $this->goodsOf($next)]);
        // One of the two pieces only.
        $half = $this->real();
        $this->book(all: false);
        $this->supply($half, 1, 700);
        $stock = $this->book(all: false)['stock'];
        $this->assertSame([1200, 4500], [$this->goodsOf($half), $stock]);
        // The supplier says no in the end: they come from the shelf again.
        $made->update(['status' => 'cancelled']);
        $this->book(all: false);
        $this->assertSame(1000, $this->goodsOf($order));
    }

    public function test_what_the_owner_typed_gives_way_to_the_real_cost(): void
    {
        $order = $this->real();
        app(Books::class)->run(true);
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.books.pieces', $order->items()->sole()), ['amount' => '30', 'currency' => 'USD'])->assertSessionHasNoErrors();
        $this->assertSame(3000, $this->goodsOf($order));
        $this->supply($order, 2, 700);
        $this->book(all: false);
        $this->book(all: false);
        $this->assertSame(1400, $this->goodsOf($order), 'not 44 dollars');
    }

    public function test_pieces_that_are_sent_again_cost_again(): void
    {
        $this->bought(10, 500);
        $this->book();
        $order = $this->real();
        $parcel = $this->send($order);
        $this->assertNotNull(app(Parcels::class)->move($parcel, Shipment::LOST, null, false, [], $this->staff(Role::Owner)));
        $this->assertSame(1000, $this->book(all: false)['goods']);
        $this->send($order);
        $now = $this->book(all: false);
        $this->assertSame([2000, 3000], [$now['goods'], $now['stock']], 'four pieces are gone');
        $this->assertSame(2000, $this->goodsOf($order));
        $this->assertSame([], $this->unknown($order));
        $this->assertSame($now, $this->book());
    }

    public function test_pieces_that_came_back_and_were_sent_again_cost_once(): void
    {
        $this->bought(10, 500);
        $order = $this->real();
        $parcel = $this->send($order);
        $this->assertNotNull(app(Parcels::class)->move($parcel, Shipment::RETURNED, null, true, [], $this->staff(Role::Owner)));
        $now = $this->book();
        $this->assertSame([0, 5000], [$now['goods'] ?? 0, $now['stock']]);
        $this->send($order);
        $now = $this->book();
        $this->assertSame([1000, 4000], [$now['goods'], $now['stock']]);
        $item = $order->items()->sole()->id;
        $this->assertSame(1000, (int) DB::table('shop_book_lines')->where('account', 'goods')->where('item_id', $item)->selectRaw('SUM(debit_minor) - SUM(credit_minor) AS n')->value('n'), 'on the line of the order');
    }

    public function test_a_piece_that_was_put_on_sale_after_a_refund_and_then_came_back_spoilt_costs_after_all(): void
    {
        $this->bought(10, 500);
        $order = $this->real();
        $parcel = $this->send($order);
        $owner = $this->staff(Role::Owner);
        $this->assertNotNull(app(Parcels::class)->move($parcel, Shipment::DELIVERED, null, false, [], $owner));
        $this->assertTrue(app(ShopCheckout::class)->markRefunded($order, $owner, true));
        $now = $this->book();
        $this->assertSame([0, 5000], [$now['goods'] ?? 0, $now['stock']]);
        $item = $order->items()->sole()->id;
        DB::transaction(fn () => app(Parcels::class)->comeBack($order, [$item => ['here' => 2, 'back' => 1, 'bad' => 1]], $owner));
        $now = $this->book();
        $this->assertSame([500, 4500], [$now['goods'], $now['stock']]);
        $this->assertSame([], $this->unknown($order));
    }

    public function test_an_unknown_cost_of_pieces_that_were_sent_again_is_asked_for(): void
    {
        $order = $this->real();
        $parcel = $this->send($order);
        $this->book();
        $this->assertSame(2, $this->unknown($order)[0]['quantity']);
        $type = fn (string $amount) => $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.books.pieces', $order->items()->sole()), ['amount' => $amount, 'currency' => 'USD']);
        $type('10')->assertSessionHasNoErrors();
        $this->assertSame([], $this->unknown($order));
        $this->assertNotNull(app(Parcels::class)->move($parcel, Shipment::LOST, null, false, [], $this->staff(Role::Owner)));
        $this->send($order);
        $this->book();
        $this->assertSame(2, $this->unknown($order)[0]['quantity'], 'the second two');
        $this->assertFalse($this->figures()['profitKnown']);
        $type('12')->assertSessionHasNoErrors();
        $type('12')->assertSessionHasErrors('amount');
        $this->assertSame([], $this->unknown($order));
        $this->assertSame(2200, $this->goodsOf($order));
    }

    public function test_pieces_that_were_not_there_get_their_cost_when_they_leave(): void
    {
        $this->shirt->update(['options' => ['M' => 0, 'L' => 50]]);
        $order = $this->real();
        $this->assertSame(2, $order->items()->sole()->owed);
        $this->travel(9)->days();
        $this->bought(2, 500);
        $this->book();
        $this->assertSame([[2, 2], 0], [array_values(array_intersect_key($this->unknown($order)[0], ['quantity' => 1, 'owed' => 1])), $this->goodsOf($order)]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.books.missing'))->assertSee('were not there when the buyer paid')->assertDontSee('What did Example shirt, M cost you');
        $this->post(route('admin.shop.books.pieces', $order->items()->sole()), ['amount' => '10', 'currency' => 'USD'])->assertSessionHasErrors('amount');
        $this->send($order);
        $now = $this->book(all: false);
        $this->assertSame([1000, 0], [$now['goods'], $now['stock'] ?? 0]);
        $this->assertSame([], $this->unknown($order));
        $this->assertSame(now()->toDateString(), ShopBooking::query()->where('order_id', $order->id)->where('kind', 'goods')->sole()->happened_on->toDateString(), 'the day they left');
        // The next order takes what came after that.
        $this->travel(9)->days();
        $this->bought(2, 900);
        $next = $this->real();
        $this->book(all: false);
        $this->assertSame([1000, 1800], [$this->goodsOf($order), $this->goodsOf($next)]);
    }

    public function test_only_one_of_two_pieces_was_there(): void
    {
        $this->shirt->update(['options' => ['M' => 0, 'L' => 50]]);
        $this->bought(1, 500);
        $order = $this->real();
        $this->assertSame(1, $order->items()->sole()->owed);
        $this->assertSame(500, $this->book()['goods']);
        $this->travel(9)->days();
        $this->bought(3, 800);
        $this->send($order);
        $now = $this->book();
        $this->assertSame([1300, 1600], [$now['goods'], $now['stock']]);
    }

    public function test_a_cost_typed_after_the_month_was_closed_never_makes_that_month_look_complete(): void
    {
        $order = $this->sold(['M' => 2], ['paid_at' => Carbon::parse('2026-11-20', 'UTC')]);
        $this->pay($order, 90);
        $this->assertSame([false, 2], [($now = $this->figures('2026-11'))['profitKnown'], $now['unknown']['pieces']]);
        app(Ledger::class)->close('2026-11', $this->staff(Role::Owner));
        $this->signIn($this->staff(Role::Owner))->post(route('admin.shop.books.pieces', $order->items()->sole()), ['amount' => '30', 'currency' => 'USD'])->assertSessionHasNoErrors();
        $now = $this->figures('2026-11');
        $this->assertSame([0, 3000], [$now['goods'], $now['later']['goods']]);
        $this->assertSame([false, false, true, false, false], [$now['goodsKnown'], $now['grossKnown'], $now['sellingKnown'], $now['contributionKnown'], $now['profitKnown']]);
        $this->assertSame(3000, $this->figures('2026-12')['goods'], 'booked in the open month');
        $this->get(route('admin.shop.books', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()->assertSee('Not complete')->assertSee('booked later')->assertSee('What the products cost you: $30');
        $csv = $this->get(route('admin.shop.books.csv', ['from' => '2026-11-01', 'to' => '2026-11-30']))->streamedContent();
        $this->assertStringContainsString('"Left in the end",USD,"not complete"', $csv);
        $this->assertStringContainsString('"Booked later for these days: What the products cost you",USD,30.00', $csv);
        // Both months together hold everything.
        $both = app(Figures::class)->between(Carbon::parse('2026-11-01', 'UTC'), Carbon::parse('2026-12-31', 'UTC'))['USD'];
        $this->assertSame([[], true, 910], [$both['later'], $both['profitKnown'], $both['profit']]);
    }

    public function test_money_that_went_back_after_the_month_was_closed_is_named_there_too(): void
    {
        $order = $this->sold(['M' => 1], ['paid_at' => Carbon::parse('2026-11-20', 'UTC'), 'needs_delivery' => false, 'delivery' => null]);
        $this->pay($order, 90);
        $this->note('pieces', 500, ['order_id' => $order->id, 'item_id' => $order->items()->sole()->id, 'product_id' => $this->shirt->id, 'quantity' => 1, 'day' => '2026-11-20']);
        $this->assertTrue($this->figures('2026-11')['profitKnown']);
        app(Ledger::class)->close('2026-11', $this->staff(Role::Owner));
        $this->refund($order, $order->attempts()->sole(), 700, ['done_at' => Carbon::parse('2026-11-28', 'UTC')]);
        $now = $this->figures('2026-11');
        $this->assertSame([700, false, false], [$now['later']['refunds'], $now['netKnown'], $now['profitKnown']]);
        $csv = $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.books.csv', ['from' => '2026-11-01', 'to' => '2026-11-30']))->streamedContent();
        $this->assertStringContainsString('"Money given back",USD,"not complete","Without what was booked later: 0.00"', $csv, 'no line looks complete that is not');
        $this->get(route('admin.shop.books', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertSeeInOrder(['Money given back', 'Not complete', 'Tax inside the sales']);
    }

    public function test_a_purchase_without_its_delivery_cost_leaves_the_profit_unknown(): void
    {
        $purchase = $this->bought(10, 500, ['delivery_minor' => null]);
        $this->pay($this->sold(['M' => 1], ['paid_at' => now()]), 90);
        $now = $this->figures();
        $this->assertSame([1, false, false], [$now['unknown']['purchase'], $now['goodsKnown'], $now['profitKnown']]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.books', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertSee('the delivery cost of 1 purchase');
        $this->get(route('admin.shop.books.missing'))->assertSee('What did the delivery of P-'.$purchase->id.' cost you');
        $send = fn (string $amount) => $this->post(route('admin.shop.books.missing.delivery', $purchase), ['amount' => $amount]);
        $send('')->assertSessionHasErrors('amount');
        $send('2.50')->assertSessionHasNoErrors();
        $send('2.50')->assertSessionHasErrors('amount');
        $now = $this->figures();
        $this->assertSame([0, 750, true, true], [$now['unknown']['purchase'], $now['goods'], $now['goodsKnown'], $now['profitKnown']]);
        $this->assertSame(-5250, $this->book()['payable']);
        $this->get(route('admin.shop.books.missing'))->assertDontSee('What did the delivery of');
    }

    public function test_lost_and_damaged_pieces_of_unknown_cost_leave_the_profit_unknown(): void
    {
        $purchase = $this->bought(10, null);
        $line = $purchase->lines()->sole();
        $purchase->update(['status' => 'part']);
        $line->update(['quantity' => 12]);
        app(StockBook::class)->receive($purchase->refresh(), [], [$line->id => 2], ['place' => null, 'lot' => null, 'note' => null, 'form' => (string) Str::uuid()], $this->staff(Role::Owner));
        $this->stock('lost', 3);
        $this->bought(2, 500, [], 'L');
        $this->pay($this->sold(['L' => 1], ['paid_at' => now()]), 90);
        $now = $this->figures();
        $this->assertSame([5, true, false, false], [$now['unknown']['lost'], $now['contributionKnown'], $now['runningKnown'], $now['profitKnown']]);
        $this->signIn($this->staff(Role::Owner))->get(route('admin.shop.books.missing'))->assertSee('Lost, damaged or used pieces');
        foreach (StockMovement::query()->whereIn('reason', ['lost', 'arrived_damaged'])->orderBy('id')->get() as $move) {
            $this->post(route('admin.shop.books.missing.lost', $move), ['amount' => '4', 'currency' => 'USD'])->assertSessionHasNoErrors();
            $this->post(route('admin.shop.books.missing.lost', $move), ['amount' => '4', 'currency' => 'USD'])->assertSessionHasErrors('amount');
        }
        $now = $this->figures();
        $this->assertSame([0, 800, true, true], [$now['unknown']['lost'], $now['running'], $now['runningKnown'], $now['profitKnown']]);
        $sale = StockMovement::query()->where('reason', 'received')->firstOrFail();
        $this->post(route('admin.shop.books.missing.lost', $sale), ['amount' => '4', 'currency' => 'USD'])->assertNotFound();
    }

    public function test_pieces_without_any_purchase_that_get_lost_leave_every_currency_unknown(): void
    {
        $this->bought(2, 500, [], 'L');
        $this->byHand(50);
        $this->stock('lost', 1);
        $this->pay($this->sold(['L' => 1], ['paid_at' => now()]), 90);
        $now = $this->figures();
        $this->assertSame([1, false], [$now['unknown']['lost'], $now['profitKnown']]);
    }

    public function test_a_number_lowered_by_hand_is_a_loss_and_a_raised_one_takes_it_back(): void
    {
        $this->bought(10, 500);
        $this->book();
        $left = $this->shirt->refresh()->options['M'];
        $this->byHand($left - 4);
        $now = $this->book(all: false);
        $this->assertSame([2000, 3000], [$now['lost_stock'], $now['stock']]);
        // Typed wrongly: three of them are there after all.
        $this->byHand($left - 1);
        $now = $this->book(all: false);
        $this->assertSame([500, 4500], [$now['lost_stock'], $now['stock']]);
        $this->assertSame($now, $this->book());
        // More than the purchases ever brought: the rest has no known cost.
        $this->byHand($left - 21);
        $now = $this->book();
        $this->assertSame([5000, 0], [$now['lost_stock'], $now['stock'] ?? 0]);
        $this->pay($this->sold(['L' => 1], ['paid_at' => now(), 'needs_delivery' => false]), 90);
        $this->assertSame([11, false], [($f = $this->figures())['unknown']['lost'], $f['profitKnown']]);
        // Found again: nothing is asked any more.
        $this->byHand($left - 1);
        $this->assertSame(0, $this->figures()['unknown']['lost']);
        $this->assertSame(4500, $this->book()['stock']);
    }

    public function test_an_open_question_of_a_bank_makes_the_profit_not_final_and_can_be_closed_without_money(): void
    {
        $this->bought(10, 500);
        $order = $this->sold(['M' => 1], ['paid_at' => now()]);
        $try = $this->pay($order, 90);
        $this->assertTrue($this->figures()['profitKnown']);
        $try->update(['dispute' => 'open']);
        $now = $this->figures();
        $this->assertSame([1, false, false], [$now['unknown']['dispute'], $now['sellingKnown'], $now['profitKnown']]);
        $this->assertNull(app(Profit::class)->orders(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'))[0]['margin']);
        $this->signIn($this->staff(Role::Owner));
        $this->get(route('admin.shop.books.missing'))->assertSee('still open')->assertDontSee('The bank took nothing');
        $this->post(route('admin.shop.books.missing.dispute', $try))->assertSessionHasErrors('amount');
        $try->update(['dispute' => 'closed']);
        $this->assertFalse($this->figures()['profitKnown'], 'nobody said how it ended');
        $this->get(route('admin.shop.books.missing'))->assertSee('The bank took nothing');
        $this->post(route('admin.shop.books.missing.dispute', $try))->assertSessionHasNoErrors();
        $this->post(route('admin.shop.books.missing.dispute', $try))->assertSessionHasNoErrors();
        $this->assertSame(1, ShopBookNote::query()->where('kind', 'dispute_over')->count());
        $now = $this->figures();
        $this->assertSame([0, true], [$now['unknown']['dispute'], $now['profitKnown']]);
        $this->assertArrayNotHasKey('chargebacks', $this->book());
        // The bank asks once more.
        $try->update(['dispute' => 'open']);
        $this->assertFalse($this->figures()['profitKnown']);
        $try->update(['dispute' => 'closed']);
        $this->signIn($this->staff(Role::Auditor))->post(route('admin.shop.books.missing.dispute', $try))->assertForbidden();
    }

    public function test_a_job_in_the_workshop_is_booked_when_it_is_finished(): void
    {
        $order = $this->real(1);
        $job = ProductionJob::query()->create(['kind' => 'order', 'status' => 'waiting', 'order_id' => $order->id, 'item_id' => $order->items()->sole()->id, 'product_id' => $this->shirt->id, 'option' => 'M', 'name' => 'Example shirt', 'quantity' => 1, 'cost_minor' => 350, 'currency' => 'USD', 'form' => (string) Str::uuid()]);
        foreach (['waiting', 'making'] as $status) {
            $job->update(['status' => $status]);
            $this->assertArrayNotHasKey('making', $this->book());
            $this->assertSame(1, $this->unknown($order)[0]['quantity']);
        }
        $job->update(['status' => 'made', 'made_at' => now()]);
        $this->assertSame(350, $this->book()['making']);
        $this->assertSame([], $this->unknown($order));
        // Went wrong: the money is gone, and the piece is not there.
        $job->update(['status' => 'failed']);
        $this->assertSame(350, $this->book()['making']);
        $this->assertSame(1, $this->unknown($order)[0]['quantity']);
    }

    public function test_an_order_that_was_stopped_was_never_sent(): void
    {
        app(Seller::class)->save(['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording.', 'confirmed' => '1'], $this->staff(Role::Owner));
        $stopped = ['paid_at' => now()->addMinute(), 'sent_at' => now()->addHour(), 'shipping_state' => 'stopped'];
        $order = $this->sold(['M' => 1], $stopped + ['status' => 'refunded']);
        $this->refund($order, $this->pay($order), 2000);
        $this->assertSame(['invoice', 'cancellation'], app(Documents::class)->of($order)->pluck('kind')->all());
        $this->assertArrayNotHasKey($order->id, app(Missing::class)->of(ShopOrder::query()->whereKey($order->id)->get()));
        // Stopped, and the money not back yet.
        $waits = $this->sold(['M' => 1], $stopped);
        $this->pay($waits);
        $this->assertArrayNotHasKey($waits->id, app(Missing::class)->of(ShopOrder::query()->whereKey($waits->id)->get()));
        // A part of it left before the rest was stopped: a credit note, and the carrier is asked for.
        $part = $this->sold(['M' => 2], ['paid_at' => now()->addMinute(), 'sent_at' => now()->addHour(), 'shipping_state' => 'sent']);
        $part->shipments()->create(['number' => 1, 'status' => 'sent', 'carrier' => 'other', 'sent_at' => now(), 'form_id' => (string) Str::uuid()]);
        $this->refund($part, $this->pay($part), 4000);
        $this->assertSame(['invoice', 'credit_note'], app(Documents::class)->of($part)->pluck('kind')->all());
        $this->assertTrue(app(Missing::class)->of(ShopOrder::query()->whereKey($part->id)->get())[$part->id]['delivery']);
    }

    public function test_pieces_that_were_stopped_are_not_asked_for(): void
    {
        // The column belongs to returns (milestone 14). Without them it is added here for this one test.
        if (! Schema::hasColumn('shop_order_items', 'stopped')) {
            if (DB::getDriverName() !== 'sqlite') {
                $this->markTestSkipped('Returns are not in this branch, and MariaDB cannot take a column back at the end of a test.');
            }
            Schema::table('shop_order_items', fn ($table) => $table->unsignedInteger('stopped')->default(0));
        }
        // Three were bought, none was there. One comes and leaves, two are stopped.
        $this->shirt->update(['options' => ['M' => 0, 'L' => 50]]);
        $order = $this->real(3);
        $this->assertSame(3, $order->items()->sole()->owed);
        $this->travel(9)->days();
        $this->bought(5, 500);
        $this->send($order, 1);
        DB::table('shop_order_items')->where('order_id', $order->id)->update(['stopped' => 2, 'owed' => 0]);
        $order->update(['sent_at' => now(), 'shipping_state' => 'sent']);
        $now = $this->book();
        $this->assertSame([500, 2000], [$now['goods'], $now['stock']]);
        $this->assertSame([], $this->unknown($order));
        // Two were there and one of them is stopped: it went back to the shelf.
        $next = $this->real(2);
        $this->send($next, 1);
        app(Stock::class)->change($next, $next->items()->get(), 'returned', fn () => 1, null);
        DB::table('shop_order_items')->where('order_id', $next->id)->update(['stopped' => 1]);
        $now = $this->book();
        $this->assertSame([500, 1500, []], [$this->goodsOf($next), $now['stock'], $this->unknown($next)]);
    }

    public function test_a_product_that_is_gone_keeps_the_costs_of_its_orders(): void
    {
        $this->bought(10, 500);
        $order = $this->sold(['M' => 1], ['paid_at' => now()]);
        $this->assertSame(500, $this->book()['goods']);
        DB::table('shop_order_items')->update(['product_id' => null]);
        $this->assertSame([500, 4500], [($now = $this->book())['goods'], $now['stock']]);
        $this->assertSame(500, $this->goodsOf($order));
    }
}
