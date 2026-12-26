<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShopDocument;
use App\Models\ShopOrder;
use App\Models\ShopRefund;
use App\Models\ShopReturn;
use App\Models\Supplier;
use App\Services\Shop\Finance\Books;
use App\Services\Shop\Finance\Documents;
use App\Services\Shop\Finance\Ledger;
use App\Services\Shop\Finance\Missing;
use App\Services\Shop\Finance\Seller;
use App\Services\Shop\Payments\Refunds;
use App\Services\Shop\Returns\Returns;
use App\Services\Shop\Shipping\Parcels;
use App\Services\Shop\StockBook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TakesReturns;
use Tests\TestCase;

/** Milestones 14 and 15 together: what a return does to the papers and the books. SIMULATION: example seller, no real money. */
class ShopReturnPapersTest extends TestCase
{
    use RefreshDatabase, TakesReturns;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        app(Seller::class)->save(['name' => 'Example Seller Ltd', 'street' => '1 Example Road', 'city' => 'Exampletown 12345', 'country' => 'Exampleland', 'tax_number' => 'EX-TAX-1', 'no_tax_note' => 'Example wording of an adviser.', 'confirmed' => '1'], $this->staff(Role::Owner));
        $this->travel(1)->minutes();
        $this->rules();
    }

    /** @return list<array{0: string, 1: int}> kind and amount, after looking twice and after the hourly run */
    private function papers(ShopOrder $order): array
    {
        app(Documents::class)->of($order->refresh());
        $this->artisan('shop:papers')->assertSuccessful();

        return app(Documents::class)->of($order->refresh())->map(fn (ShopDocument $d) => [$d->kind, $d->amount_minor])->all();
    }

    /** @return array<string, int> what the accounts say, without the empty ones; they must add up */
    private function book(): array
    {
        $done = app(Books::class)->run(true);
        $this->assertSame([0, []], [$done['failed'], app(Ledger::class)->problems()]);

        return array_filter(app(Ledger::class)->sums(null, null)['USD'] ?? []);
    }

    /** A shirt whose every piece came from a purchase and cost 4.00. */
    private function purchased(): Product
    {
        $shirt = $this->shirt(['options' => ['M' => 0, 'L' => 0]]);
        $this->travelTo(now()->subDays(8));
        $purchase = Purchase::query()->create(['supplier_id' => Supplier::query()->create(['name' => 'Example Supplier'])->id, 'status' => 'ordered', 'currency' => 'USD', 'delivery_minor' => 0, 'ordered_at' => now()]);
        $lines = collect(['M', 'L'])->mapWithKeys(fn (string $size) => [$purchase->lines()->create(['product_id' => $shirt->id, 'option' => $size, 'name' => $shirt->name, 'quantity' => 10, 'unit_minor' => 400])->id => 10])->all();
        app(StockBook::class)->receive($purchase, $lines, [], ['place' => null, 'lot' => null, 'note' => null, 'form' => (string) Str::uuid()], $this->staff(Role::Owner));
        $this->travelTo(now()->addDays(8));

        return $shirt->refresh();
    }

    public function test_every_refund_of_a_return_makes_one_credit_note(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 2]));
        $this->assertSame([['invoice', 2500]], $this->papers($order));
        $m = $order->items->first()->id;
        foreach ([1, 2] as $piece) {
            $return = $this->inspected($this->returned($order, [$m => 1]));
            $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        }
        $this->assertSame([['invoice', 2500], ['credit_note', 1000], ['credit_note', 1500]], $this->papers($order));
        $this->assertSame([ShopOrder::REFUNDED, 2], [$order->refresh()->status, ShopDocument::query()->whereNotNull('refund_id')->distinct()->count('refund_id')]);
    }

    public function test_a_refund_gets_its_credit_note_only_when_the_money_is_back(): void
    {
        Setting::put('shop.switch.refunds', true);
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1, 'L' => 1]));
        $return = $this->inspected($this->returned($order, [$order->items->first()->id => 1]));
        $this->step($return, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $refund = ShopRefund::query()->sole();
        $only = [['invoice', 2500]];
        $this->assertSame([ShopRefund::ASKED, $only], [$refund->state, $this->papers($order)]);
        app(Refunds::class)->decline($refund, $this->staff(Role::Owner));
        $this->assertSame($only, $this->papers($order));
        // The owner decides again; this one goes to the payment company, which says no at first and then yes.
        $this->step($return->refresh(), 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $second = ShopRefund::query()->latest('id')->firstOrFail();
        foreach ([ShopRefund::SENDING, ShopRefund::SENT, ShopRefund::FAILED] as $state) {
            $second->update(['state' => $state]);
            $this->assertSame($only, $this->papers($order), $state);
        }
        $second->update(['state' => ShopRefund::DONE, 'done_at' => now()]);
        $this->assertSame([...$only, ['credit_note', 1000]], $this->papers($order));
        $this->assertSame([...$only, ['credit_note', 1000]], $this->papers($order), 'once');
    }

    public function test_a_withdrawal_before_anything_left_cancels_the_invoice(): void
    {
        $order = $this->bought($this->shirt(), ['M' => 2]);
        $this->papers($order);
        $return = app(Returns::class)->withdraw($order->number(), 'ada@example.com', (string) Str::uuid());
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('stopped', $order->refresh()->shipping_state);
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([['invoice', 2500], ['cancellation', 2500]], $this->papers($order));
    }

    public function test_an_order_without_a_written_payment_gets_one_paper_too(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        PaymentAttempt::query()->where('order_id', $order->id)->delete();
        $return = $this->inspected($this->returned($order));
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([['invoice', 1500], ['credit_note', 1500]], $this->papers($order));
    }

    public function test_new_pieces_make_no_paper_and_money_for_them_belongs_to_the_first_order(): void
    {
        $order = $this->delivered($this->bought($this->shirt(), ['M' => 1]));
        $return = $this->inspected($this->returned($order, [], ['reason' => 'faulty', 'wish' => 'replace']));
        $this->step($return, 'replace')->assertSessionHasNoErrors();
        $new = $return->refresh()->newOrder;
        $this->assertSame([[['invoice', 1500]], []], [$this->papers($order), $this->papers($new)]);
        $second = $this->inspected($this->returned($this->delivered($new), [], ['reason' => 'faulty']));
        $this->step($second, 'money', ['extras' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([[['invoice', 1500], ['credit_note', 1000]], []], [$this->papers($order), $this->papers($new)]);
    }

    public function test_the_books_follow_the_pieces_and_the_money_of_a_return(): void
    {
        $shirt = $this->purchased();
        // Sent, back in good order, money back: the shirt costs nothing any more.
        $order = $this->delivered($this->bought($shirt, ['M' => 1]));
        $sold = $this->book();
        $this->assertSame(400, $sold['goods'] ?? 0);
        $return = $this->inspected($this->returned($order));
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $after = $this->book();
        $this->assertSame([0, 10], [$after['goods'] ?? 0, $this->left($shirt)]);
        // Lost on the way: it stays a cost.
        $lost = $this->bought($shirt, ['M' => 1]);
        app(Parcels::class)->sendRest($lost, null);
        app(Parcels::class)->move($lost->shipments()->firstOrFail(), Shipment::LOST, null, false, [], null);
        $gone = $this->returned($lost->refresh(), [], ['reason' => 'missing']);
        $this->step($gone, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($gone, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([400, 9], [$this->book()['goods'] ?? 0, $this->left($shirt)]);
        // Withdrawn before it left: no cost, and no question about one.
        $never = $this->bought($shirt, ['L' => 2]);
        $return = app(Returns::class)->withdraw($never->number(), 'ada@example.com', (string) Str::uuid());
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($return, 'money', ['extras' => 'back'])->assertSessionHasNoErrors();
        $this->assertSame([400, 10], [$this->book()['goods'] ?? 0, $this->left($shirt, 'L')]);
        $gap = app(Missing::class)->of(ShopOrder::query()->whereKey($never->id)->get())[$never->id] ?? [];
        $this->assertSame([[], false], [$gap['pieces'] ?? [], $gap['delivery'] ?? false]);
    }

    public function test_new_pieces_cost_what_they_cost(): void
    {
        $shirt = $this->purchased();
        $order = $this->delivered($this->bought($shirt, ['M' => 1]));
        $return = $this->returned($order, [], ['reason' => 'faulty', 'wish' => 'replace']);
        $this->step($return, 'approve', ['send_back' => '0'])->assertSessionHasNoErrors();
        $this->step($return, 'replace')->assertSessionHasNoErrors();
        $this->delivered($return->refresh()->newOrder);
        // The first one stays with the buyer, so two are paid for.
        $this->assertSame([800, 8], [$this->book()['goods'] ?? 0, $this->left($shirt)]);
        $this->assertSame(1500, (int) ShopOrder::query()->sum('amount_minor'));
        $this->assertSame(1, ShopReturn::query()->count());
    }
}
